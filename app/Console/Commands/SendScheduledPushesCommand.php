<?php

namespace App\Console\Commands;

use App\Models\PushSend;
use App\Services\Push\PushSender;
use Illuminate\Console\Command;
use Throwable;

/**
 * Card 8.10: sends portal pushes whose scheduled time has come. Runs every minute
 * (routes/console.php); each push is claimed before it is sent, so it goes out once.
 */
class SendScheduledPushesCommand extends Command
{
    protected $signature = 'push:send-scheduled {--chunk=200 : Due pushes read at a time}';

    protected $description = 'Send scheduled push notifications that are due';

    public function handle(PushSender $sender): int
    {
        $sent = 0;

        // Paged by id, not by offset: each push leaves the filter once it is sent, which would make
        // offset pages skip the ones that move up. The due time is fixed for the run.
        PushSend::where('status', PushSend::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->lazyById(max(1, (int) $this->option('chunk')))
            ->each(function (PushSend $send) use ($sender, &$sent): void {
                try {
                    if ($sender->sendScheduled($send)) {
                        $sent++;
                    }
                } catch (Throwable $e) {
                    report($e);
                    // Never left "sending": the status from what reached devices so far (run again by any batch still going).
                    PushSend::whereKey($send->id)->where('status', PushSend::STATUS_SENDING)
                        ->update(['error' => 'Sending stopped on an unexpected error.', 'sent_at' => now()]);
                    PushSender::finish($send->id);
                }
            });

        $this->info("Sent {$sent} scheduled push notification(s).");

        return self::SUCCESS;
    }
}
