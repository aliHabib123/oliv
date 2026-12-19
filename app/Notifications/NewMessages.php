<?php

namespace App\Notifications;

use App\Filament\Pages\Messages;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Card 10.6: tells a client's owner or admin that YottoCode wrote to them (SendMessageDigest), with
 * the start of each unread message. In the client's language (lang/{en,ar}/messages.php).
 */
class NewMessages extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $excerpts
     */
    public function __construct(public string $clientName, public array $excerpts)
    {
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
        $count = count($this->excerpts);

        $message = (new MailMessage)
            ->replyTo((string) config('yottocode.support_email'))
            ->subject(__($count === 1 ? 'messages.email.subject_one' : 'messages.email.subject_many', ['count' => $count], $locale))
            ->greeting(__('messages.email.greeting', ['name' => $notifiable->name ?? ''], $locale))
            ->line(__($count === 1 ? 'messages.email.intro_one' : 'messages.email.intro_many', ['count' => $count, 'client' => $this->clientName], $locale));

        foreach ($this->excerpts as $excerpt) {
            $message->line('“'.$excerpt.'”');
        }

        return $message
            ->action(__('messages.email.button', [], $locale), Messages::getUrl(panel: 'admin'))
            ->salutation(__('messages.email.signoff', [], $locale));
    }
}
