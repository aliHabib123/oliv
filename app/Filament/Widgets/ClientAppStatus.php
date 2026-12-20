<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\AnswersTestVersion;
use App\Filament\Pages\Messages;
use App\Filament\Pages\YourApp;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\ClientRequest;
use App\Services\AppTracking;
use App\Services\TestVersionFeedback;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;

/**
 * Client Overview "Your app" (card 5.3; per platform since card 10.4; a short summary since card
 * 10.11): per platform, or one row while both stand together, the status, a nine-step bar, what
 * comes next and whose turn it is, the client's action (a test version to approve or report, our
 * reason with a reply), and "Track your app" to the full page (YourApp). Staff move the platforms on
 * the Client form (AppStatusSettings). Shown first, above the sales tiles, to every client role.
 */
class ClientAppStatus extends Widget implements HasActions, HasSchemas
{
    use AnswersTestVersion;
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

    protected function getViewData(): array
    {
        $tenant = OverviewAccess::tenant();
        $mayAnswer = TestVersionFeedback::mayAnswer(auth()->user(), $tenant);

        return [
            'app' => app(AppTracking::class)->forClient($tenant, $mayAnswer),
            'mayAnswer' => $mayAnswer,
            // Card 10.6: what staff asked for and the client hasn't answered yet.
            'requests' => ClientRequest::open()->where('tenant_id', $tenant->id)->orderBy('id')->get(),
            'trackUrl' => YourApp::getUrl(),
            'messagesUrl' => Messages::getUrl(),
        ];
    }
}
