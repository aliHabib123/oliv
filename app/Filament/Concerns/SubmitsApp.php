<?php

namespace App\Filament\Concerns;

use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\AppSubmission;
use App\Services\AppSubmitter;
use App\Services\Setup\SetupChecklist;
use App\Services\SubmitRefused;
use App\Support\ClientTime;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * "Submit my app" (card 10.3) on the Setup page and the Overview's Setup widget: the button, shown
 * disabled with the steps left until every Setup step is done, and a confirmation that says what
 * happens next. AppSubmitter checks everything again on the server. Rendered by
 * resources/views/filament/partials/submit-app.blade.php.
 */
trait SubmitsApp
{
    public function submitAppAction(): Action
    {
        return Action::make('submitApp')
            ->label('Submit my app')
            ->icon('heroicon-m-paper-airplane')
            ->size('lg')
            // The note above the button says why it is disabled ("N steps left: …").
            ->extraAttributes(['aria-describedby' => 'yc-submit-app-note'])
            ->visible(fn (): bool => $this->submitAppState()['button'])
            ->disabled(fn (): bool => ! $this->submitAppState()['ready'])
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-paper-airplane')
            ->modalHeading('Submit your app to YottoCode?')
            // Card 10.12: Setup closes once submitted (SetupEditing); content stays editable.
            ->modalDescription('We check your setup, build your app for the App Store and Google Play, and email you at each step. Your Setup steps are then closed, so your app is built exactly as you sent it; if something needs to change, ask us in Messages. You can keep editing your Home screen and content.')
            ->modalSubmitActionLabel('Submit my app')
            ->action(function (): void {
                try {
                    app(AppSubmitter::class)->submit(OverviewAccess::tenant()->fresh(), auth()->user());
                } catch (SubmitRefused $e) {
                    Notification::make()->warning()->title('Your app wasn\'t submitted')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Your app is submitted')
                    ->body('Thanks. We check your setup and start building your app. We email you at each step.')
                    ->send();
            });
    }

    /**
     * What the Submit panel shows: the button (owner and admins, while the app is Setting up), the
     * steps left, or when the app was submitted.
     *
     * @return array{shown: bool, button: bool, ready: bool, note: ?string}
     */
    public function submitAppState(): array
    {
        if (! OverviewAccess::canSeeLiveContent()) {
            return ['shown' => false, 'button' => false, 'ready' => false, 'note' => null];
        }

        $tenant = OverviewAccess::tenant();

        // Card 10.4: submittable while a platform is at Setting up and no submission is open (AppSubmitter).
        if ($tenant->platformsSettingUp() === [] || AppSubmission::openFor($tenant->id) !== null) {
            $submittedAt = AppSubmission::openFor($tenant->id)?->submitted_at;

            return [
                'shown' => true,
                'button' => false,
                'ready' => false,
                'note' => $submittedAt
                    ? 'You submitted your app on '.ClientTime::format($submittedAt, $tenant->timezoneName(), 'j M Y').'. We email you as it moves on.'
                    : null,
            ];
        }

        // The same rule the server checks on submit (SetupChecklist::readyToPublish()).
        $ready = app(SetupChecklist::class)->readyToPublish($tenant);
        $button = AppSubmitter::maySubmit(auth()->user(), $tenant);

        return [
            'shown' => true,
            'button' => $button,
            'ready' => $ready,
            'note' => match (true) {
                ! $ready => AppSubmitter::stepsLeftMessage(app(AppSubmitter::class)->stepsLeft($tenant)),
                ! $button => 'Everything is in place. Your account owner or an admin submits the app.',
                default => 'Everything is in place. Submit your app and we start building it.',
            },
        ];
    }
}
