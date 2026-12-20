<?php

namespace App\Filament\Pages;

use App\Filament\Navigation\NavigationGroups;
use App\Models\SetupStepRuleChange;
use App\Models\User;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupRules;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * Card 10.10: staff choose which before-publish Setup steps every client must do before "Submit my
 * app" (SetupRules), e.g. to try the whole submit flow before a payment provider is ready. The
 * critical steps are listed as always required. Saving records who changed what and when; every
 * client's Setup, Overview, Apps board and readiness read the new rules straight away. Staff only.
 */
class SetupRulesPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'Setup rules';

    protected static ?string $title = 'Setup rules';

    protected static ?string $slug = 'setup-rules';

    // Right after Apps (0).
    protected static ?int $navigationSort = 1;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** What a client's app goes without while a step is optional and not done, in plain words. */
    public const IF_SKIPPED = [
        'payments' => 'Shoppers can\'t pay in the app until a provider is added, and store review may reject an app whose checkout doesn\'t work.',
        'firebase' => 'The app is built with no push notifications and no analytics for this client (the build uses YottoCode\'s default Firebase files).',
        'app_stores' => 'We can\'t upload to the client\'s own Apple and Google accounts; test builds go out only through YottoCode\'s accounts.',
        'analytics' => 'The client gets no Google Analytics.',
        'sign_in' => 'Shoppers can\'t sign in with Google or Apple, only with the store\'s own sign-in or as guests.',
        'home_screen' => 'The app opens on an unpublished or empty Home screen.',
    ];

    /** Why each critical step can't be skipped. */
    public const ALWAYS_REQUIRED = [
        'shopify' => 'The app shows the store\'s products, prices and stock; nothing works without it.',
        'template' => 'It sets the app\'s fonts and fills the Home screen the build starts from.',
        'branding' => 'The app name, icon and splash screen go into the build.',
        'categories' => 'Shoppers browse from them and the Home layout depends on them.',
        'store_details' => 'Apple and Google require contact details and a privacy policy.',
    ];

    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    public function getSubheading(): ?string
    {
        return 'Choose which steps every client must finish before they can press "Submit my app". An optional step still shows on the client\'s Setup list, so they can do it, but it doesn\'t hold their app back.';
    }

    public function mount(): void
    {
        $optional = app(SetupRules::class)->optional();

        $this->form->fill(['steps' => array_combine(
            SetupRules::CAN_BE_OPTIONAL,
            array_map(fn (string $step): string => in_array($step, $optional, true) ? 'optional' : 'required', SetupRules::CAN_BE_OPTIONAL),
        )]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                View::make('filament.pages.setup-rules.summary')
                    ->key('setup-rules-summary')
                    ->viewData(fn (): array => ['lastChange' => $this->lastChangeText(), 'critical' => self::criticalRows()]),

                Section::make('Before we publish')
                    ->key('before-publish')
                    ->description('Required steps count towards the client\'s progress and must be done before they can submit. Optional ones don\'t.')
                    ->schema(array_map(fn (string $step): ToggleButtons => ToggleButtons::make("steps.{$step}")
                        ->label(SetupChecklist::title($step))
                        ->options(['required' => 'Required', 'optional' => 'Optional'])
                        ->icons(['required' => 'heroicon-m-lock-closed', 'optional' => 'heroicon-m-forward'])
                        ->colors(['required' => 'primary', 'optional' => 'gray'])
                        ->inline()
                        ->grouped()
                        ->required()
                        ->helperText('If optional and skipped: '.lcfirst(self::IF_SKIPPED[$step]))
                        ->extraFieldWrapperAttributes(['class' => 'yc-setup-rule', 'data-step' => $step]), SetupRules::CAN_BE_OPTIONAL)),

                View::make('filament.pages.setup-rules.history')
                    ->key('setup-rules-history')
                    ->viewData(fn (): array => ['changes' => $this->historyRows()]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save rules')
                        ->submit('save')
                        ->keyBindings(['mod+s']),
                ])->key('form-actions'),
            ]);
    }

    public function save(): void
    {
        abort_unless(NavigationGroups::isStaff(), 403);

        $steps = $this->form->getState()['steps'] ?? [];
        /** @var User $user */
        $user = auth()->user();

        // Only the steps on the form: a critical step never reaches the rules (SetupRules refuses it too).
        app(SetupRules::class)->save(array_map(
            fn (string $choice): bool => $choice === 'required',
            array_intersect_key($steps, array_flip(SetupRules::CAN_BE_OPTIONAL)),
        ), $user);

        Notification::make()
            ->title('Setup rules saved')
            ->body('Every client\'s Setup list follows them now.')
            ->success()
            ->send();
    }

    /** How many changes the history under the switches shows. */
    public const HISTORY = 5;

    /** "Last changed by Sara on 3 Jan 2027, 14:05", or that nothing was changed yet. */
    private function lastChangeText(): string
    {
        $change = app(SetupRules::class)->recentChanges(1)->first();

        if ($change === null) {
            return 'Every step is required. Nobody has changed these rules yet.';
        }

        return 'Last changed by '.self::changerName($change).' on '.$change->created_at->format('j M Y, H:i').'.';
    }

    /** @return list<array{who: string, step: string, from: string, to: string, when: string}> newest first */
    private function historyRows(): array
    {
        return app(SetupRules::class)->recentChanges(self::HISTORY)->map(fn (SetupStepRuleChange $change): array => [
            'who' => self::changerName($change),
            'step' => SetupChecklist::title($change->step),
            'from' => $change->required ? 'Optional' : 'Required',
            'to' => $change->required ? 'Required' : 'Optional',
            'when' => $change->created_at->format('j M Y, H:i'),
        ])->all();
    }

    private static function changerName(SetupStepRuleChange $change): string
    {
        return $change->changer?->name ?? 'A former staff member';
    }

    /** @return list<array{key: string, title: string, why: string}> */
    private static function criticalRows(): array
    {
        return array_map(fn (string $step): array => [
            'key' => $step,
            'title' => SetupChecklist::title($step),
            'why' => self::ALWAYS_REQUIRED[$step],
        ], SetupChecklist::CRITICAL);
    }
}
