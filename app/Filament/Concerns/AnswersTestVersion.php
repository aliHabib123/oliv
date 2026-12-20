<?php

namespace App\Filament\Concerns;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\TestFeedbackRefused;
use App\Services\TestVersionFeedback;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;

/**
 * Card 10.4 (shared since card 10.11): "Approve test version" and "Report a problem" for a platform
 * at Test version ready, on the Overview's "Your app" summary (ClientAppStatus) and the "Your app"
 * page (YourApp). Owner and admins of the signed-in user's own client only; TestVersionFeedback
 * checks everything again under a lock. Rendered with the platform as the argument:
 * {{ ($this->approveTestVersionAction)(['platform' => 'ios']) }}. Words in lang/{en,ar}/app_status.php (tracking.test).
 */
trait AnswersTestVersion
{
    public function approveTestVersionAction(): Action
    {
        return Action::make('approveTestVersion')
            ->label(__('app_status.tracking.test.approve'))
            ->icon('heroicon-m-check')
            ->color('success')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => __('app_status.tracking.test.approve_aria', ['platform' => $this->testPlatform($arguments)->label()])])
            ->visible(fn (array $arguments): bool => $this->mayAnswerTest($arguments))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('app_status.tracking.test.approve_heading', ['platform' => $this->testPlatform($arguments)->label()]))
            ->modalDescription(__('app_status.tracking.test.approve_description'))
            ->modalSubmitActionLabel(__('app_status.tracking.test.approve_submit'))
            ->action(function (array $arguments): void {
                $this->answerTest(fn (TestVersionFeedback $feedback) => $feedback->approve(OverviewAccess::tenant()->fresh(), $this->testPlatform($arguments), auth()->user()),
                    __('app_status.tracking.test.approved_title'), __('app_status.tracking.test.approved_body'));
            });
    }

    public function reportTestProblemAction(): Action
    {
        return Action::make('reportTestProblem')
            ->label(__('app_status.tracking.test.report'))
            ->icon('heroicon-m-exclamation-triangle')
            ->color('gray')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => __('app_status.tracking.test.report_aria', ['platform' => $this->testPlatform($arguments)->label()])])
            ->visible(fn (array $arguments): bool => $this->mayAnswerTest($arguments))
            ->modalHeading(fn (array $arguments): string => __('app_status.tracking.test.report_heading', ['platform' => $this->testPlatform($arguments)->label()]))
            ->modalDescription(__('app_status.tracking.test.report_description'))
            ->modalSubmitActionLabel(__('app_status.tracking.test.report_submit'))
            ->schema([
                Textarea::make('problem')
                    ->label(__('app_status.tracking.test.report_field'))
                    ->required()
                    ->rows(4)
                    ->maxLength(2000),
            ])
            ->action(function (array $arguments, array $data): void {
                $this->answerTest(fn (TestVersionFeedback $feedback) => $feedback->reportProblem(OverviewAccess::tenant()->fresh(), $this->testPlatform($arguments), auth()->user(), (string) $data['problem']),
                    __('app_status.tracking.test.reported_title'), __('app_status.tracking.test.reported_body'));
            });
    }

    /** Owner and admins of a client (never staff), for a platform whose test version is ready. */
    protected function mayAnswerTest(array $arguments): bool
    {
        $platform = AppPlatform::tryFrom((string) ($arguments['platform'] ?? ''));

        if ($platform === null || ! OverviewAccess::canSeeLiveContent()) {
            return false;
        }

        $tenant = OverviewAccess::tenant();

        return TestVersionFeedback::mayAnswer(auth()->user(), $tenant)
            && $tenant->platforms()[$platform->value]->status === AppStatus::TestReady;
    }

    private function testPlatform(array $arguments): AppPlatform
    {
        return AppPlatform::tryFrom((string) ($arguments['platform'] ?? '')) ?? abort(404);
    }

    private function answerTest(Closure $do, string $title, string $body): void
    {
        try {
            $do(app(TestVersionFeedback::class));
        } catch (TestFeedbackRefused $e) {
            Notification::make()->warning()->title(__('app_status.tracking.test.not_sent'))->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($title)->body($body)->send();
    }
}
