<?php

namespace App\Filament\Schemas;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Pages\Setup;
use App\Filament\Resources\TenantResource;
use App\Models\AppPlatformStatus;
use App\Models\Tenant;
use App\Services\AppStatusChanger;
use App\Services\AppTimeline;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupEditing;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use InvalidArgumentException;

/**
 * App status on the Client form (cards 5.3 and 10.4), staff only, next to Firebase and the app
 * icon: where each platform of the client's app is on its way to the stores, with its timeline.
 * Staff move a platform (or both) with "Change status", or the submitted ones with "Start build";
 * every change goes through AppStatusChanger (timeline entry, owner's email). Above it, the
 * client's Setup list (card 8.2, read-only): when every step is done the client presses "Submit
 * my app", which moves Setting up to Submitted to YottoCode (card 10.3).
 */
class AppStatusSettings
{
    /** The statuses "Start build" moves to Building. */
    public const BUILDABLE = [AppStatus::Submitted, AppStatus::Reviewing];

    public static function make(): Section
    {
        return Section::make('App status')
            ->key('app-status')
            ->description('Each platform has its own status. The client sees both, with their timelines, on their "Your app" page (a summary on their Overview), and their owner gets an email in the client\'s language on every change. Submitted to YottoCode comes only from the client\'s "Submit my app", and the client approves a test version themselves. Only YottoCode staff can change it.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                // Card 8.2: the client's Setup list as they see it, without their buttons; all done
                // lets the client submit their app (card 10.3).
                View::make('filament.partials.setup-checklist')
                    ->key('setup-checklist')
                    ->viewData(fn (Tenant $record): array => ['interactive' => false, 'steps' => array_map(
                        fn (array $step): array => [
                            ...$step,
                            // Card 10.12: "Sent to YottoCode" or "Reopened by YottoCode", as the client sees it.
                            'access' => app(SetupEditing::class)->access($record, $step['key']),
                            'guide' => GuideLink::forChecklistLine($step['key']),
                            // Card 10.2: each store account's own status (accepted on App store accounts above).
                            ...($step['key'] === 'app_stores' ? ['stores' => Setup::stores($record, buttons: false)] : []),
                        ],
                        app(SetupChecklist::class)->steps($record),
                    )]),

                // Card 5.5: what the client follows to open their store accounts and invite us.
                GuideLink::inForm(Guide::DeveloperAccounts, 'guide-developer-accounts', label: 'Guide for the client'),

                // Card 10.4: both platforms with their timelines, as the client sees them (no buttons).
                View::make('filament.partials.app-platforms')
                    ->key('app-platforms')
                    ->viewData(fn (Tenant $record): array => ['platforms' => app(AppTimeline::class)->forStaff($record)]),

                // Card 10.12: the steps reopened for the client after submitting, and how they closed.
                SetupReopenSteps::view(),

                Actions::make([
                    self::changeStatusAction(),
                    self::startBuildAction(),
                    self::runBuildWorkflowAction(),
                    SetupReopenSteps::closeAction(),
                ])->key('app-status-actions'),
            ])
            ->columns(1)
            ->columnSpanFull();
    }

    private static function changeStatusAction(): Action
    {
        return self::staffAction('changeAppStatus')
            ->label('Change status')
            ->icon('heroicon-o-arrow-path')
            ->modalHeading('Change the app status')
            ->modalDescription('The client sees the new status and your note on their Overview, and their owner gets an email.')
            ->modalSubmitActionLabel('Save and email the owner')
            ->schema([
                Select::make('platform')
                    ->label('Platform')
                    ->options(['both' => 'Both platforms', ...AppPlatform::options()])
                    ->default('both')
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),
                Select::make('status')
                    ->label('New status')
                    ->options(fn (Get $get, Tenant $record): array => AppStatus::staffOptions(self::sharedStatus($record, $get('platform'))))
                    ->required()
                    ->live(),
                Textarea::make('reason')
                    ->label(fn (Get $get): string => $get('status') === AppStatus::Rejected->value ? 'What the store said, in plain words' : 'What the client needs to do')
                    ->helperText('Shown to the client and in the email, word for word. Write it for them.')
                    ->rows(3)
                    ->maxLength(1000)
                    ->visible(fn (Get $get): bool => AppStatus::tryFrom((string) $get('status'))?->needsReason() ?? false)
                    ->required(fn (Get $get): bool => AppStatus::tryFrom((string) $get('status'))?->needsReason() ?? false),
                TextInput::make('test_link')
                    ->label('Test version link (TestFlight or Play internal test)')
                    ->url()
                    ->startsWith(['https://'])
                    ->maxLength(2048)
                    ->visible(fn (Get $get): bool => $get('status') === AppStatus::TestReady->value)
                    ->required(fn (Get $get): bool => $get('status') === AppStatus::TestReady->value),
                Textarea::make('note')
                    ->label(fn (Get $get): string => $get('status') === AppStatus::Rejected->value ? 'What we do next' : 'Note for the client (optional)')
                    ->helperText('On the client\'s timeline and in the email.')
                    ->rows(3)
                    ->maxLength(1000)
                    ->required(fn (Get $get): bool => $get('status') === AppStatus::Rejected->value),
                // Card 10.12: Needs your action can reopen Setup steps, with the reason as the client's line.
                SetupReopenSteps::field()
                    ->visible(fn (Get $get): bool => $get('status') === AppStatus::NeedsAction->value),
            ])
            ->action(function (Tenant $record, array $data, Action $action): void {
                $platforms = self::platforms($data['platform'] ?? 'both');
                $status = AppStatus::from((string) $data['status']);

                // Submitted to YottoCode comes only from the client's submit; keeping it is fine.
                if (! array_key_exists($status->value, AppStatus::staffOptions(self::sharedStatus($record, $data['platform'] ?? 'both')))) {
                    Notification::make()->danger()->title('Not saved')->body('Submitted to YottoCode and Approved by you are set by the client: "Submit my app" and their approval of a test version.')->send();
                    $action->halt();
                }

                self::move($record, $status, $platforms, $data, $action);

                // Card 10.12: the ticked steps open for the client until they send their changes.
                $steps = array_values((array) ($data['reopen_steps'] ?? []));

                if ($status === AppStatus::NeedsAction && $steps !== []) {
                    try {
                        app(SetupEditing::class)->reopen($record, $steps, (string) ($data['reason'] ?? ''), auth()->user());
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Steps not reopened')->body($e->getMessage())->send();
                    }
                }
            });
    }

    /** "Start build" (manual for now, card 10.4): the submitted platforms move to Building. */
    private static function startBuildAction(): Action
    {
        return self::staffAction('startBuild')
            ->label('Start build')
            ->icon('heroicon-o-wrench-screwdriver')
            ->color('success')
            ->visible(fn (Tenant $record): bool => TenantResource::isStaff() && self::buildable($record) !== [])
            ->requiresConfirmation()
            ->modalHeading('Start the build')
            ->modalDescription(fn (Tenant $record): string => 'Moves '.implode(' and ', array_map(fn (AppPlatform $platform): string => $platform->label('en'), self::buildable($record))).' to Building and emails the owner. Build the app by hand for now.')
            ->schema([
                Textarea::make('note')->label('Note for the client (optional)')->rows(2)->maxLength(1000),
            ])
            ->action(function (Tenant $record, array $data, Action $action): void {
                $platforms = self::buildable($record);

                if ($platforms === []) {
                    Notification::make()->warning()->title('Nothing to build')->body('No platform is submitted any more. Reload the page.')->send();

                    return;
                }

                self::move($record, AppStatus::Building, $platforms, $data, $action);
            });
    }

    /** B27: runs the build workflow once build automation exists; shown disabled until then. */
    private static function runBuildWorkflowAction(): Action
    {
        return Action::make('runBuildWorkflow')
            ->label('Run build workflow')
            ->icon('heroicon-o-play')
            ->color('gray')
            ->visible(fn (): bool => TenantResource::isStaff())
            ->disabled()
            ->tooltip('Available when build automation is set up');
    }

    /**
     * @param  list<AppPlatform>  $platforms
     * @param  array<string, mixed>  $data
     */
    private static function move(Tenant $record, AppStatus $status, array $platforms, array $data, Action $action): void
    {
        try {
            $changed = app(AppStatusChanger::class)->change(
                $record,
                $status,
                reason: $data['reason'] ?? null,
                platforms: $platforms,
                note: $data['note'] ?? null,
                testLink: $data['test_link'] ?? null,
                by: auth()->user(),
            );
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Not saved')->body($e->getMessage())->send();
            $action->halt();

            return;
        }

        $changed
            ? Notification::make()->success()->title('Status saved')->body('The owner gets an email.')->send()
            : Notification::make()->info()->title('Nothing changed')->body('The platform already has this status.')->send();
    }

    /** @return list<AppPlatform> */
    private static function platforms(string $choice): array
    {
        return $choice === 'both' ? AppPlatform::cases() : [AppPlatform::from($choice)];
    }

    /** The status every chosen platform has now, or null when they differ. */
    private static function sharedStatus(Tenant $tenant, ?string $choice): ?AppStatus
    {
        $statuses = array_unique(array_map(
            fn (AppPlatform $platform): string => $tenant->platforms()[$platform->value]->status->value,
            self::platforms($choice ?: 'both'),
        ));

        return count($statuses) === 1 ? AppStatus::from($statuses[array_key_first($statuses)]) : null;
    }

    /** @return list<AppPlatform> the platforms "Start build" moves */
    public static function buildable(Tenant $tenant): array
    {
        return array_values(array_map(
            fn (AppPlatformStatus $row): AppPlatform => $row->platform,
            array_filter($tenant->platforms(), fn (AppPlatformStatus $row): bool => in_array($row->status, self::BUILDABLE, true)),
        ));
    }

    private static function staffAction(string $name): Action
    {
        return Action::make($name)
            ->visible(fn (): bool => TenantResource::isStaff())
            ->authorize(fn (): bool => TenantResource::isStaff());
    }
}
