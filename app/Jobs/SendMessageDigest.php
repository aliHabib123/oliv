<?php

namespace App\Jobs;

use App\Filament\Resources\TenantResource;
use App\Models\ClientMessage;
use App\Models\ClientThread;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\NewMessages;
use App\Notifications\StaffEmail;
use App\Services\AppStatusChanger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Card 10.6: one email to one side of a client's thread about the messages it hasn't read yet
 * (MessageThread schedules it a few minutes after a message; later messages join the same email).
 * Nothing is sent when that side has read them meanwhile, or was already emailed about them.
 * The client's owners and admins get it in the client's language; staff (super_admin) in English.
 */
class SendMessageDigest implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public int $tenantId, public string $to) {}

    public static function pendingKey(int $tenantId, string $to): string
    {
        return "message-digest:{$tenantId}:{$to}";
    }

    public function handle(): void
    {
        // A message from now on schedules the next email.
        Cache::forget(self::pendingKey($this->tenantId, $this->to));

        $tenant = Tenant::find($this->tenantId);

        if ($tenant === null) {
            return;
        }

        $messages = DB::transaction(function (): array {
            $thread = ClientThread::where('tenant_id', $this->tenantId)->lockForUpdate()->first();

            if ($thread === null) {
                return [];
            }

            $from = max((int) $thread->getAttribute("{$this->to}_read_up_to"), (int) $thread->getAttribute("{$this->to}_emailed_up_to"));
            $messages = ClientMessage::with('attachments')
                ->where('tenant_id', $this->tenantId)
                ->where('from_staff', $this->to === ClientThread::CLIENT)
                ->where('id', '>', $from)
                ->orderBy('id')
                ->get()
                ->all();

            if ($messages !== []) {
                $thread->forceFill(["{$this->to}_emailed_up_to" => end($messages)->id])->save();
            }

            return $messages;
        });

        if ($messages === []) {
            return;
        }

        $this->to === ClientThread::CLIENT ? $this->emailClient($tenant, $messages) : $this->emailStaff($tenant, $messages);
    }

    /** @param  list<ClientMessage>  $messages */
    private function emailClient(Tenant $tenant, array $messages): void
    {
        $recipients = User::where('tenant_id', $tenant->id)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', ['owner', 'admin']))
            ->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, (new NewMessages($tenant->name, self::excerpts($messages)))->locale(AppStatusChanger::emailLocale($tenant)));
        }
    }

    /** @param  list<ClientMessage>  $messages */
    private function emailStaff(Tenant $tenant, array $messages): void
    {
        $staff = User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->get();
        $count = count($messages);

        Notification::send($staff, new StaffEmail(
            $count === 1 ? "New message from {$tenant->name}" : "{$count} new messages from {$tenant->name}",
            array_map(fn (string $excerpt): string => "\"{$excerpt}\"", self::excerpts($messages)),
            TenantResource::getUrl('messages', ['record' => $tenant], panel: 'admin'),
            'Open messages',
        ));
    }

    /**
     * @param  list<ClientMessage>  $messages
     * @return list<string> the start of each message (files named), as plain text
     */
    public static function excerpts(array $messages): array
    {
        return array_map(function (ClientMessage $message): string {
            $text = Str::limit(trim((string) $message->body), 200);
            $files = $message->attachments->pluck('name')->all();

            return trim($text.($files !== [] ? ' ['.implode(', ', $files).']' : ''));
        }, $messages);
    }
}
