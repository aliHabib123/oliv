<?php

namespace App\Services\Messages;

use App\Jobs\SendMessageDigest;
use App\Models\ClientMessage;
use App\Models\ClientRequest;
use App\Models\ClientThread;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StaffAlerts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Card 10.6: posting to a client's thread, from the client's team or from staff. Each message
 * marks the thread read for its own side; the other side gets one email for what they haven't
 * read, DIGEST_DELAY_MINUTES later (SendMessageDigest), however many messages arrive meanwhile.
 * A client message also rings the staff bell (StaffAlerts).
 */
class MessageThread
{
    public const DIGEST_DELAY_MINUTES = 10;

    public const MAX_LENGTH = 5000;

    /** Who may read and write a client's thread: staff, and the client's own owner, admins and editors. */
    public const CLIENT_ROLES = ['owner', 'admin', 'editor'];

    public function __construct(private StaffAlerts $alerts) {}

    public static function mayUse(?User $user, Tenant $tenant): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole('super_admin')
            || ((int) $user->tenant_id === $tenant->id && $user->hasAnyRole(self::CLIENT_ROLES));
    }

    public static function side(User $user): string
    {
        return $user->hasRole('super_admin') ? ClientThread::STAFF : ClientThread::CLIENT;
    }

    /**
     * @param  list<UploadedFile>  $files
     *
     * @throws InvalidArgumentException with a message for the person writing
     */
    public function post(Tenant $tenant, User $author, ?string $body, array $files = [], ?ClientRequest $request = null): ClientMessage
    {
        if (! self::mayUse($author, $tenant)) {
            throw new InvalidArgumentException('You can\'t write to this client\'s messages.');
        }

        $body = trim((string) $body);

        if ($body === '' && $files === []) {
            throw new InvalidArgumentException('Write a message or add a file.');
        }

        if (mb_strlen($body) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Messages can be up to '.self::MAX_LENGTH.' characters.');
        }

        if (count($files) > MessageAttachments::MAX_FILES) {
            throw new InvalidArgumentException('Add up to '.MessageAttachments::MAX_FILES.' files to a message.');
        }

        // Every file is checked before anything is saved.
        foreach ($files as $file) {
            MessageAttachments::assertAcceptable($file);
        }

        $side = self::side($author);

        // Files written for a message that is then rolled back go too: here, or in the caller's
        // transaction (ClientRequests::answer()) after this one is done.
        $stored = [];
        $cleanUp = function () use (&$stored): void {
            Storage::disk(MessageAttachments::DISK)->delete($stored);
        };
        DB::afterRollBack($cleanUp);

        try {
            $message = $this->save($tenant, $author, $body, $files, $request, $side, $stored);
        } catch (\Throwable $e) {
            $cleanUp();

            throw $e;
        }

        $this->scheduleDigest($tenant, $side === ClientThread::STAFF ? ClientThread::CLIENT : ClientThread::STAFF);

        if ($side === ClientThread::CLIENT && $request === null) {
            $this->alerts->clientSentMessage($tenant, $author, $message);
        }

        return $message;
    }

    /**
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $stored  paths written so far
     */
    private function save(Tenant $tenant, User $author, string $body, array $files, ?ClientRequest $request, string $side, array &$stored): ClientMessage
    {
        return DB::transaction(function () use ($tenant, $author, $body, $files, $request, $side, &$stored): ClientMessage {

            $message = ClientMessage::create([
                'tenant_id' => $tenant->id,
                'user_id' => $author->id,
                'from_staff' => $side === ClientThread::STAFF,
                'body' => $body === '' ? null : $body,
                'client_request_id' => $request?->id,
            ]);

            foreach ($files as $file) {
                $stored[] = MessageAttachments::store($message, $file)->path;
            }

            // Writing means having read what came before.
            ClientThread::for($tenant->id)->markRead($side);

            return $message;
        });
    }

    /** One pending digest per client and side: later messages in the window go into the same email. */
    private function scheduleDigest(Tenant $tenant, string $to): void
    {
        // Only once the message is saved: a rolled-back message must not hold the slot.
        DB::afterCommit(function () use ($tenant, $to): void {
            if (Cache::add(SendMessageDigest::pendingKey($tenant->id, $to), true, now()->addMinutes(self::DIGEST_DELAY_MINUTES + 5))) {
                SendMessageDigest::dispatch($tenant->id, $to)->delay(now()->addMinutes(self::DIGEST_DELAY_MINUTES));
            }
        });
    }
}
