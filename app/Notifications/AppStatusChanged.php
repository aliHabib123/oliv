<?php

namespace App\Notifications;

use App\Enums\AppStatus;
use App\Filament\Pages\Dashboard;
use App\Services\ClientLanguages;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Card 5.3: tells a client's owner their app has a new status. Queued, sent in the client's default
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
        $status = $this->status->label($locale);
        $supportEmail = (string) config('yottocode.support_email');

        return (new MailMessage)
            ->replyTo($supportEmail)
            ->subject(__('app_status.email.subject', ['status' => $status], $locale))
            ->markdown('mail.app-status-changed', [
                'locale' => $locale,
                'direction' => ClientLanguages::direction($locale),
                'name' => $notifiable->name ?? '',
                'clientName' => $this->clientName,
                'status' => $this->status,
                'reason' => $this->reason,
                'url' => Dashboard::getUrl(panel: 'admin'),
                'supportEmail' => $supportEmail,
            ]);
    }
}
