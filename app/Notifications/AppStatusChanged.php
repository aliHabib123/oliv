<?php

namespace App\Notifications;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Pages\YourApp;
use App\Services\ClientLanguages;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Card 5.3: tells a client's owner their app has a new status (card 10.4: on one platform or both, with
 * staff's note and, for a test version, its link). Queued, sent in the client's default
 * language (set with ->locale() by AppStatusChanger). Holds the status as it was at the change, so
 * a later change can't rewrite an email still in the queue.
 */
class AppStatusChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public AppStatus $status,
        public ?string $reason,
        public string $clientName,
        /** Card 10.4: the platform that moved; null when both did. */
        public ?AppPlatform $platform = null,
        public ?string $note = null,
        public ?string $testLink = null,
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
        $locale = $this->locale ?? app()->getLocale();
        $status = $this->status->label($locale, $this->platform);
        $supportEmail = (string) config('yottocode.support_email');

        return (new MailMessage)
            ->replyTo($supportEmail)
            ->subject($this->platform
                ? __('app_status.email.subject_platform', ['platform' => $this->platform->label($locale), 'status' => $status], $locale)
                : __('app_status.email.subject', ['status' => $status], $locale))
            ->markdown('mail.app-status-changed', [
                'locale' => $locale,
                'direction' => ClientLanguages::direction($locale),
                'name' => $notifiable->name ?? '',
                'clientName' => $this->clientName,
                'status' => $this->status,
                'statusLabel' => $status,
                'platform' => $this->platform,
                'reason' => $this->reason,
                'note' => $this->note,
                'testLink' => $this->testLink,
                // Card 10.11: the client's "Your app" page, with the timeline and the test version buttons.
                'url' => YourApp::getUrl(panel: 'admin'),
                'supportEmail' => $supportEmail,
            ]);
    }
}
