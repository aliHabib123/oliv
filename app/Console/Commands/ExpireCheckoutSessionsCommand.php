<?php

namespace App\Console\Commands;

use App\Services\Checkout\CheckoutReconciler;
use Illuminate\Console\Command;

class ExpireCheckoutSessionsCommand extends Command
{
    protected $signature = 'checkout:expire-sessions';

    protected $description = 'Reconcile stale checkout sessions with the payment provider: place the order if paid, expire if not, flag for staff if unclear';

    public function handle(CheckoutReconciler $reconciler): int
    {
        $counts = $reconciler->run();

        $this->info($counts === [] ? 'No stale checkout sessions.' : collect($counts)->map(fn (int $count, string $outcome) => "{$outcome}: {$count}")->implode(', '));

        return self::SUCCESS;
    }
}
