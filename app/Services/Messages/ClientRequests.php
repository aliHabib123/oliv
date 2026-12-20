<?php

namespace App\Services\Messages;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppPlatformStatus;
use App\Models\ClientRequest;
use App\Models\SetupReopening;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppStatusChanger;
use App\Services\Setup\SetupEditing;
use App\Services\StaffAlerts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Card 10.6: staff's requests for information (a text answer or a file), asked in the client's
 * thread.
 *
 * While a request is open, every platform on its way to the stores (past Setting up and not yet
 * live) is at Needs your action with the question as the reason (AppStatusChanger); the request
 * keeps where each platform stood before. Before the client has submitted (both platforms Setting
 * up) or once both are live, no status changes: the request just shows as open on Messages, Setup
 * and the Overview. When the last open request touching a platform is answered or cancelled, the
 * platform moves back to where it was, unless staff moved it meanwhile.
 */
class ClientRequests
{
    public const MAX_LENGTH = 1000;

    public function __construct(
        private MessageThread $thread,
        private AppStatusChanger $changer,
        private StaffAlerts $alerts,
    ) {}

    /**
     * @param  list<string>  $reopenSteps  card 10.12: Setup steps the client may change while the request is open
     *
     * @throws InvalidArgumentException
     */
    public function open(Tenant $tenant, User $staff, string $kind, string $question, array $reopenSteps = []): ClientRequest
    {
        $question = trim($question);

        if (! $staff->hasRole('super_admin')) {
            throw new InvalidArgumentException('Only YottoCode staff ask for information.');
        }

        if (! in_array($kind, [ClientRequest::KIND_ANSWER, ClientRequest::KIND_FILE], true) || $question === '' || mb_strlen($question) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Write what the client needs to send, up to '.self::MAX_LENGTH.' characters.');
        }

        return DB::transaction(function () use ($tenant, $staff, $kind, $question, $reopenSteps): ClientRequest {
            Tenant::whereKey($tenant->id)->lockForUpdate()->first();

            $request = ClientRequest::create([
                'tenant_id' => $tenant->id,
                'created_by' => $staff->id,
                'kind' => $kind,
                'question' => $question,
                'status' => ClientRequest::OPEN,
            ]);

            $this->thread->post($tenant, $staff, $question, request: $request);

            // Card 10.12: the ticked Setup steps open for this client until the request is answered or closed.
            if ($reopenSteps !== []) {
                app(SetupEditing::class)->reopen($tenant, $reopenSteps, $question, $staff, $request);
            }

            // Platforms on their way to the stores. One that another open request holds right now
            // (Needs your action with its question) stays with that request.
            $platforms = [];
            $previous = [];

            foreach ($tenant->platforms() as $value => $row) {
                if (in_array($row->status, [AppStatus::SettingUp, AppStatus::Live], true)) {
                    continue;
                }

                $platforms[] = $value;

                if ($this->holder($tenant, $value, except: $request->id) === null) {
                    $previous[$value] = self::snapshot($row);
                }
            }

            $request->forceFill(['platforms' => $platforms, 'previous' => $previous])->save();

            $moving = array_map(fn (string $value): AppPlatform => AppPlatform::from($value), array_keys($previous));

            if ($moving !== []) {
                $this->changer->change($tenant, AppStatus::NeedsAction, $question, platforms: $moving, by: $staff);
                $this->hold($tenant, $moving, $request);
            }

            return $request;
        });
    }

    /**
     * The client answers: a text answer, or (for a file request) at least one file.
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws InvalidArgumentException with a message for the client
     */
    public function answer(ClientRequest $request, User $user, ?string $text, array $files = []): void
    {
        $tenant = Tenant::findOrFail($request->tenant_id);

        if ($user->hasRole('super_admin') || ! MessageThread::mayUse($user, $tenant)) {
            throw new InvalidArgumentException('Your team answers this request.');
        }

        if ($request->kind === ClientRequest::KIND_FILE && $files === []) {
            throw new InvalidArgumentException('Add the file we asked for.');
        }

        if ($request->kind === ClientRequest::KIND_ANSWER && trim((string) $text) === '') {
            throw new InvalidArgumentException('Write your answer.');
        }

        DB::transaction(function () use ($request, $user, $text, $files, $tenant): void {
            $request = $this->lockOpen($request);
            $this->thread->post($tenant, $user, $text, $files, $request);
            $this->close($request, ClientRequest::ANSWERED, $user);
        });

        $this->alerts->clientAnsweredRequest($tenant, $user, $request->fresh());
    }

    /** Staff close a request without an answer (no longer needed). */
    public function cancel(ClientRequest $request, User $staff): void
    {
        if (! $staff->hasRole('super_admin')) {
            throw new InvalidArgumentException('Only YottoCode staff close a request.');
        }

        DB::transaction(function () use ($request, $staff): void {
            $this->close($this->lockOpen($request), ClientRequest::CANCELLED, $staff);
        });
    }

    /** @throws InvalidArgumentException when it was answered or closed meanwhile */
    private function lockOpen(ClientRequest $request): ClientRequest
    {
        Tenant::whereKey($request->tenant_id)->lockForUpdate()->first();
        $request = ClientRequest::whereKey($request->id)->firstOrFail();

        if (! $request->isOpen()) {
            throw new InvalidArgumentException('This request is already closed.');
        }

        return $request;
    }

    /** Closes the request; platforms it held go back, or to the next open request that wants them. */
    private function close(ClientRequest $request, string $status, User $by): void
    {
        $request->forceFill(['status' => $status, 'closed_by' => $by->id, 'closed_at' => now()])->save();
        $tenant = Tenant::findOrFail($request->tenant_id);

        // Card 10.12: the Setup steps it reopened close again (answered: staff get a bell listing what changed).
        app(SetupEditing::class)->close(
            $tenant,
            $status === ClientRequest::ANSWERED ? SetupReopening::CLOSED_ANSWERED : SetupReopening::CLOSED_CANCELLED,
            $by,
            $request,
        );

        foreach ($request->previous ?? [] as $value => $before) {
            $row = $tenant->platforms()[$value];

            // Staff moved it on meanwhile (or the store was reset): leave it where it is.
            if (! self::heldBy($row, $request)) {
                continue;
            }

            $next = ClientRequest::open()->where('tenant_id', $tenant->id)->orderBy('id')->get()
                ->first(fn (ClientRequest $other): bool => in_array($value, $other->platforms ?? [], true));

            if ($next !== null) {
                // Still waiting on the client: the next request holds the platform, with its question as the reason.
                $next->forceFill(['previous' => [...($next->previous ?? []), $value => $before]])->save();
                $this->changer->change($tenant, AppStatus::NeedsAction, $next->question, platforms: [AppPlatform::from($value)], by: $by);
                $this->hold($tenant, [AppPlatform::from($value)], $next);

                continue;
            }

            $this->changer->change(
                $tenant,
                AppStatus::from($before['status']),
                $before['reason'] ?? null,
                platforms: [AppPlatform::from($value)],
                // In the client's language: it is on their timeline and in their email.
                note: $status === ClientRequest::ANSWERED ? __('messages.request_answered_note', [], AppStatusChanger::emailLocale($tenant)) : null,
                testLink: $before['test_link'] ?? null,
                by: $by,
            );
        }
    }

    /** The open request (other than $except) holding the platform right now, if any. */
    private function holder(Tenant $tenant, string $platform, int $except): ?ClientRequest
    {
        $row = $tenant->platforms()[$platform];

        return ClientRequest::open()->where('tenant_id', $tenant->id)->whereKeyNot($except)->get()
            ->first(fn (ClientRequest $request): bool => self::heldBy($row, $request));
    }

    /**
     * The request put the platform at Needs your action and nothing moved it since: AppStatusChanger
     * clears the hold on any move, so two requests with the same question are never confused.
     */
    private static function heldBy(AppPlatformStatus $row, ClientRequest $request): bool
    {
        return $row->held_by_request_id !== null
            && (int) $row->held_by_request_id === $request->id
            && $row->status === AppStatus::NeedsAction;
    }

    /** @param  list<AppPlatform>  $platforms  now held by the request */
    private function hold(Tenant $tenant, array $platforms, ClientRequest $request): void
    {
        AppPlatformStatus::where('tenant_id', $tenant->id)
            ->whereIn('platform', array_map(fn (AppPlatform $platform): string => $platform->value, $platforms))
            ->update(['held_by_request_id' => $request->id]);
    }

    /** @return array{status: string, reason: ?string, test_link: ?string} */
    private static function snapshot(AppPlatformStatus $row): array
    {
        return ['status' => $row->status->value, 'reason' => $row->reason, 'test_link' => $row->test_link];
    }
}
