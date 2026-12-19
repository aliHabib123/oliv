<?php

namespace App\Filament\Widgets;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Guides\Guide;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\ClientRequest;
use App\Services\AppTimeline;
use App\Services\TestFeedbackRefused;
use App\Services\TestVersionFeedback;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;

/**
 * Client Overview "Your app" (card 5.3; per platform since card 10.4): where each platform of the
 * client's app is on its way to the stores, with its timeline, and for a test version "Approve test
 * version" / "Report a problem" (owner and admins, TestVersionFeedback). Staff move the platforms on
 * the Client form (AppStatusSettings). Shown first, above the sales tiles, to every client role.
 */
class ClientAppStatus extends Widget implements HasActions, HasSchemas
{
    use ChecksWidgetAccess;
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected static ?int $sort = 0;

    /** A few small queries and the first thing on the page: rendered with it, not after. */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.client-app-status';

    public static function canView(): bool
    {
        return OverviewAccess::canSeeLiveContent();
    }

    public function approveTestVersionAction(): Action
    {
        return Action::make('approveTestVersion')
            ->label('Approve test version')
            ->icon('heroicon-m-check')
            ->color('success')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => 'Approve the '.$this->platform($arguments)->label().' test version'])
            ->visible(fn (array $arguments): bool => $this->mayAnswer($arguments))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Approve the '.$this->platform($arguments)->label().' test version?')
            ->modalDescription('We submit this version of your app to the store next. Only approve it once you have checked it.')
            ->modalSubmitActionLabel('Approve')
            ->action(function (array $arguments): void {
                $this->answer(fn (TestVersionFeedback $feedback) => $feedback->approve(OverviewAccess::tenant()->fresh(), $this->platform($arguments), auth()->user()),
                    'Test version approved', 'Thanks. We submit your app to the store next and email you as it moves on.');
            });
    }

    public function reportTestProblemAction(): Action
    {
        return Action::make('reportTestProblem')
            ->label('Report a problem')
            ->icon('heroicon-m-exclamation-triangle')
            ->color('gray')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => 'Report a problem with the '.$this->platform($arguments)->label().' test version'])
            ->visible(fn (array $arguments): bool => $this->mayAnswer($arguments))
            ->modalHeading(fn (array $arguments): string => 'Report a problem with the '.$this->platform($arguments)->label().' test version')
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
                $this->answer(fn (TestVersionFeedback $feedback) => $feedback->reportProblem(OverviewAccess::tenant()->fresh(), $this->platform($arguments), auth()->user(), (string) $data['problem']),
                    'Problem sent', 'Thanks. We look at it and send you a new test version.');
            });
    }

    /** Owner and admins, for a platform whose test version is ready. */
    private function mayAnswer(array $arguments): bool
    {
        $platform = AppPlatform::tryFrom((string) ($arguments['platform'] ?? ''));
        $tenant = OverviewAccess::tenant();

        return $platform !== null
            && TestVersionFeedback::mayAnswer(auth()->user(), $tenant)
            && $tenant->platforms()[$platform->value]->status === AppStatus::TestReady;
    }

    private function platform(array $arguments): AppPlatform
    {
        return AppPlatform::tryFrom((string) ($arguments['platform'] ?? '')) ?? abort(404);
    }

    private function answer(\Closure $do, string $title, string $body): void
    {
        try {
            $do(app(TestVersionFeedback::class));
        } catch (TestFeedbackRefused $e) {
            Notification::make()->warning()->title('Not sent')->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($title)->body($body)->send();
    }

    protected function getViewData(): array
    {
        $tenant = OverviewAccess::tenant();

        return [
            'platforms' => app(AppTimeline::class)->forClient($tenant),
            // Card 10.6: what staff asked for and the client hasn't answered yet.
            'requests' => ClientRequest::open()->where('tenant_id', $tenant->id)->orderBy('id')->get(),
            'interactive' => true,
            // Card 5.5: what the client sets up outside YottoCode before we can publish, until the app is live.
            'guides' => $tenant->appStatus() === AppStatus::Live ? [] : array_values(array_filter(
                [Guide::DeveloperAccounts, Guide::Firebase],
                fn (Guide $guide): bool => $guide->canRead(),
            )),
        ];
    }
}
