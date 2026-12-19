<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Cards 10.3 and 10.4: an email to a staff user next to a bell notification (StaffAlerts): a client
 * submitted their app, approved a test version or reported a problem with it. Queued; holds what it
 * says, so later changes can't rewrite it. English, as the rest of the staff panel.
 */
class StaffEmail extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $subject,
        public array $lines,
        public string $url,
        public string $actionLabel = 'Open client',
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->subject);

        foreach ($this->lines as $line) {
            $message->line($line);
        }

        return $message->action($this->actionLabel, $this->url);
    }
}
