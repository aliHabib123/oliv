<?php

namespace App\Console\Commands;

use App\Services\Apps\AppsBoard;
use App\Services\Apps\StuckApps;
use Illuminate\Console\Command;

/** Card 10.5: tell staff about apps stuck in the same state (StuckApps); scheduled daily in routes/console.php. */
class CheckStuckAppsCommand extends Command
{
    protected $signature = 'apps:check-stuck';

    protected $description = 'Tell staff about apps stuck in the same state for more than '.AppsBoard::STUCK_AFTER_DAYS.' days (card 10.5; daily)';

    public function handle(StuckApps $stuck): int
    {
        $told = $stuck->check();

        $this->info($told === 0 ? 'No newly stuck apps.' : "Told staff about {$told} client(s).");

        return self::SUCCESS;
    }
}
