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
 * {{ ($this->approveTestVersionAction)(['platform' => 'ios']) }}.
 */
trait AnswersTestVersion
{
    public function approveTestVersionAction(): Action
    {
        return Action::make('approveTestVersion')
            ->label('Approve test version')
            ->icon('heroicon-m-check')
            ->color('success')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => 'Approve the '.$this->testPlatform($arguments)->label().' test version'])
            ->visible(fn (array $arguments): bool => $this->mayAnswerTest($arguments))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Approve the '.$this->testPlatform($arguments)->label().' test version?')
            ->modalDescription('We submit this version of your app to the store next. Only approve it once you have checked it.')
            ->modalSubmitActionLabel('Approve')
            ->action(function (array $arguments): void {
                $this->answerTest(fn (TestVersionFeedback $feedback) => $feedback->approve(OverviewAccess::tenant()->fresh(), $this->testPlatform($arguments), auth()->user()),
                    'Test version approved', 'Thanks. We submit your app to the store next and email you as it moves on.');
            });
    }

    public function reportTestProblemAction(): Action
    {
        return Action::make('reportTestProblem')
            ->label('Report a problem')
            ->icon('heroicon-m-exclamation-triangle')
            ->color('gray')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => 'Report a problem with the '.$this->testPlatform($arguments)->label().' test version'])
            ->visible(fn (array $arguments): bool => $this->mayAnswerTest($arguments))
            ->modalHeading(fn (array $arguments): string => 'Report a problem with the '.$this->testPlatform($arguments)->label().' test version')
            ->modalDescription('Tell us what is wrong. We fix it and send you a new test version.')
            ->modalSubmitActionLabel('Send to YottoCode')
            ->schema([
                Textarea::make('problem')
                    ->label('What is wrong?')
                    ->required()
                    ->rows(4)
                    ->maxLength(2000),
            ])
            ->action(function (array $arguments, array $data): void {
                $this->answerTest(fn (TestVersionFeedback $feedback) => $feedback->reportProblem(OverviewAccess::tenant()->fresh(), $this->testPlatform($arguments), auth()->user(), (string) $data['problem']),
                    'Problem sent', 'Thanks. We look at it and send you a new test version.');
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
            Notification::make()->warning()->title('Not sent')->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($title)->body($body)->send();
    }
}
