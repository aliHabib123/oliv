<?php

namespace App\Filament\Pages;

use App\Enums\PlanLayout;
use App\Filament\Navigation\NavigationGroups;
use App\Models\PlatformSetting;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * How the public sign-up page (/subscriptions) looks, for the whole platform: for now, whether the
 * plans sit side by side or one per row (PlanLayout), so staff can try both. Staff only.
 */
class SignUpPageSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-group';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::BILLING;

    protected static ?string $navigationLabel = 'Sign-up page';

    protected static ?string $title = 'Sign-up page';

    protected static ?string $slug = 'sign-up-page';

    // Last in Billing, after the plans, add-ons and their prices (1-4).
    protected static ?int $navigationSort = 5;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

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
        return 'How the plans page new clients sign up on looks. Changes show straight away.';
    }

    public function mount(): void
    {
        $this->form->fill(['plan_layout' => PlanLayout::current()->value]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Plans')
                    ->description(fn (): string => $this->lastChangeText())
                    ->schema([
                        Radio::make('plan_layout')
                            ->label('Layout')
                            ->options(collect(PlanLayout::cases())->mapWithKeys(fn (PlanLayout $layout): array => [$layout->value => $layout->label()])->all())
                            ->descriptions(collect(PlanLayout::cases())->mapWithKeys(fn (PlanLayout $layout): array => [$layout->value => $layout->description()])->all())
                            ->required(),
                    ]),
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
                    Action::make('save')->label('Save')->submit('save')->keyBindings(['mod+s']),
                    Action::make('view')->label('Open the sign-up page')->color('gray')
                        ->url(route('subscriptions.index'), shouldOpenInNewTab: true),
                ])->key('form-actions'),
            ]);
    }

    public function save(): void
    {
        abort_unless(NavigationGroups::isStaff(), 403);

        $layout = PlanLayout::from($this->form->getState()['plan_layout']);
        /** @var User $user */
        $user = auth()->user();

        PlatformSetting::put(PlanLayout::SETTING, $layout->value, $user);

        Notification::make()->title('Saved')->body('The sign-up page shows its plans '.lcfirst($layout->label()).' now.')->success()->send();
    }

    private function lastChangeText(): string
    {
        $setting = PlatformSetting::query()->where('key', PlanLayout::SETTING)->with('updater')->first();

        return $setting === null
            ? 'Side by side, the default. Nobody has changed it yet.'
            : 'Last changed by '.($setting->updater?->name ?? 'a former staff member').' on '.$setting->updated_at->format('j M Y, H:i').'.';
    }
}
