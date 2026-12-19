<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Card 10.3: emails a staff user that a client pressed "Submit my app" (StaffAlerts::clientSubmittedApp,
 * next to the bell notification). Queued; holds what it says, so later changes can't rewrite it.
 */
class AppSubmittedToStaff extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $platforms
     */
    public function __construct(
        public string $clientName,
        public ?string $submittedBy,
        public array $platforms,
        public string $clientUrl,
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
        $platforms = implode(' and ', array_map(fn (string $platform): string => match ($platform) {
            'ios' => 'iOS',
            'android' => 'Android',
            default => $platform,
        }, $this->platforms));

        return (new MailMessage)
            ->subject("App submitted: {$this->clientName}")
            ->line("Client \"{$this->clientName}\" submitted their app for {$platforms}".($this->submittedBy ? " ({$this->submittedBy})." : '.'))
            ->line('Review their setup and start the build, then move the app status on the client.')
            ->action('Open client', $this->clientUrl);
    }
}
