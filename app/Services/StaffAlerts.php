<?php

namespace App\Services;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Enums\StoreAccount;
use App\Filament\Resources\TenantResource;
use App\Models\AppSubmission;
use App\Models\ClientMessage;
use App\Models\ClientRequest;
use App\Models\SetupReopening;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\StaffEmail;
use App\Services\Setup\SetupChecklist;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Str;

/**
 * Problems staff must act on: logged as critical and sent to every staff user (super_admin)
 * as a Filament notification in the admin panel. Sent once per key per window.
 */
class StaffAlerts
{
    /**
     * Credentials stay broken until someone fixes them: one reminder per gateway per window.
     */
    public const CREDENTIALS_WINDOW_SECONDS = 6 * 3600;

    /** Card 10.6: at most one "New message" bell per client in this many minutes. */
    public const MESSAGE_BELL_MINUTES = 10;

    /** Card 10.9: at most one "Store listing changed" bell per client in this many minutes. */
    public const STORE_LISTING_BELL_MINUTES = 60;

    /**
     * @param  string  $key  Includes the client (tenant_id) so one client's alert never silences another's.
     * @return bool False when the same alert was already sent within the window.
     */
    public function send(string $key, string $title, string $body, array $context = [], int $windowSeconds = 86400): bool
    {
        if (! Cache::add("staff-alert:{$key}", now()->toIso8601String(), $windowSeconds)) {
            Log::info('Staff alert already sent in this window', ['key' => $key, ...$context]);

            return false;
        }

        Log::critical("Staff alert: {$title}", ['key' => $key, 'body' => $body, ...$context]);

        $this->notifyStaff($key, Notification::make()->title($title)->body($body)->danger());

        return true;
    }

    /**
     * Card 10.3: the client pressed "Submit my app". Every staff user gets the bell notification
     * and an email (queued). Sent once per submission (AppSubmitter refuses a second open one).
     */
    public function clientSubmittedApp(Tenant $tenant, AppSubmission $submission): void
    {
        Log::info('Client submitted their app', ['tenant_id' => $tenant->id, 'submission_id' => $submission->id]);

        $by = $submission->submitter?->email;
        $platforms = implode(' and ', array_map(fn (string $platform): string => AppPlatform::from($platform)->label('en'), $submission->platforms));

        $this->tellStaff(
            "app-submitted:{$submission->id}",
            $tenant,
            'App submitted',
            sprintf('Client "%s" submitted their app for %s%s. Review their setup and start the build, then move each platform on the client.', $tenant->name, $platforms, $by ? " ({$by})" : ''),
            'success',
            "App submitted: {$tenant->name}",
        );
    }

    /**
     * Card 10.4: the client approved the test version of one platform. Staff submit it to the store next.
     */
    public function clientApprovedTestVersion(Tenant $tenant, AppPlatform $platform, User $by): void
    {
        Log::info('Client approved a test version', ['tenant_id' => $tenant->id, 'platform' => $platform->value]);

        $this->tellStaff(
            "test-approved:{$tenant->id}:{$platform->value}:".now()->timestamp,
            $tenant,
            "{$platform->label('en')} test version approved",
            sprintf('Client "%s" approved the %s test version (%s). Submit it to %s, then move the platform on the client.', $tenant->name, $platform->label('en'), $by->email, $platform === AppPlatform::Ios ? 'the App Store' : 'Google Play'),
            'success',
            "{$platform->label('en')} test version approved: {$tenant->name}",
        );
    }

    /**
     * Card 10.4: the client reported a problem with the test version of one platform. It stays at
     * Test version ready; staff fix it and send a new test link, or reply.
     */
    public function clientReportedTestProblem(Tenant $tenant, AppPlatform $platform, User $by, string $problem): void
    {
        Log::info('Client reported a problem with a test version', ['tenant_id' => $tenant->id, 'platform' => $platform->value]);

        $this->tellStaff(
            "test-problem:{$tenant->id}:{$platform->value}:".now()->timestamp,
            $tenant,
            "Problem with the {$platform->label('en')} test version",
            sprintf('Client "%s" (%s) reported a problem with the %s test version: "%s"', $tenant->name, $by->email, $platform->label('en'), Str::limit($problem, 500)),
            'warning',
            "Problem with the {$platform->label('en')} test version: {$tenant->name}",
        );
    }

    /**
     * Card 10.6: a client wrote in their Messages thread. A bell notification at most once per
     * client per MESSAGE_BELL_MINUTES (the email comes batched, SendMessageDigest); it opens the thread.
     */
    public function clientSentMessage(Tenant $tenant, User $by, ClientMessage $message): void
    {
        if (! Cache::add("staff-alert:client-message:{$tenant->id}", true, now()->addMinutes(self::MESSAGE_BELL_MINUTES))) {
            return;
        }

        $this->notifyStaff("client-message:{$tenant->id}", Notification::make()
            ->title("New message from {$tenant->name}")
            ->body(sprintf('%s: "%s"', $by->name, Str::limit((string) $message->body ?: 'Sent a file', 200)))
            ->info()
            ->actions([
                Action::make('openMessages')
                    ->label('Open messages')
                    ->url(TenantResource::getUrl('messages', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /**
     * Card 10.9: a client who already submitted their app filled in or changed their store listing.
     * One bell (no email) per client per STORE_LISTING_BELL_MINUTES, so a burst of saves is one
     * notice; it opens the client's Store listing tab.
     */
    public function clientChangedStoreListing(Tenant $tenant, User $by): void
    {
        if (! Cache::add("staff-alert:store-listing:{$tenant->id}", true, now()->addMinutes(self::STORE_LISTING_BELL_MINUTES))) {
            return;
        }

        Log::info('Client changed their store listing after submitting', ['tenant_id' => $tenant->id, 'user_id' => $by->id]);

        $this->notifyStaff("store-listing:{$tenant->id}", Notification::make()
            ->title("Store listing changed: {$tenant->name}")
            ->body(sprintf('%s (%s) filled in or changed the store listing after submitting the app. Check it before the store pages go out.', $by->name, $by->email))
            ->info()
            ->actions([
                Action::make('openStoreListing')
                    ->label('Open store listing')
                    ->url(TenantResource::getUrl('store-listing', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /** Card 10.6: the client answered a request for information (bell + email). */
    public function clientAnsweredRequest(Tenant $tenant, User $by, ClientRequest $request): void
    {
        Log::info('Client answered a request', ['tenant_id' => $tenant->id, 'request_id' => $request->id]);

        $this->tellStaff(
            "request-answered:{$request->id}",
            $tenant,
            "{$tenant->name} answered a request",
            sprintf('%s (%s) answered "%s". Read the answer in their messages.', $by->name, $by->email, Str::limit($request->question, 200)),
            'success',
            "Request answered: {$tenant->name}",
            TenantResource::getUrl('messages', ['record' => $tenant], panel: 'admin'),
        );
    }

    /**
     * Card 10.12: the client is done with the Setup steps staff reopened (answered the request they
     * came with, or pressed "Send changes to YottoCode"). One bell listing the reopened steps and the
     * ones the client saved.
     *
     * @param  list<SetupReopening>  $reopenings  the ones that just closed
     */
    public function clientSentSetupChanges(Tenant $tenant, User $by, array $reopenings): void
    {
        $titles = fn (array $steps): string => implode(', ', array_map(fn (string $step): string => SetupChecklist::title($step), array_values(array_intersect(SetupChecklist::STEPS, $steps))));
        $reopened = array_merge(...array_map(fn (SetupReopening $reopening): array => $reopening->steps, $reopenings));
        $changed = array_merge(...array_map(fn (SetupReopening $reopening): array => $reopening->changed_steps ?? [], $reopenings));

        Log::info('Client sent Setup changes', ['tenant_id' => $tenant->id, 'reopenings' => array_map(fn (SetupReopening $reopening): int => $reopening->id, $reopenings)]);

        $this->notifyStaff('setup-changes:'.$tenant->id.':'.$reopenings[0]->id, Notification::make()
            ->title("Setup changes from {$tenant->name}")
            ->body(sprintf(
                '%s (%s) is done with the reopened steps (%s). %s They are closed again.',
                $by->name,
                $by->email,
                $titles($reopened),
                $changed === [] ? 'Nothing was saved on them.' : 'Changed: '.$titles($changed).'.',
            ))
            ->info()
            ->actions([
                Action::make('openClient')
                    ->label('Open client')
                    ->url(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /**
     * Card 10.5: the daily stuck check (App\Services\Apps\StuckApps) found platforms of one client in
     * the same state for more than a week. One bell notification (no email) listing them.
     *
     * @param  list<array{platform: AppPlatform, status: AppStatus, days: int}>  $stuck
     */
    public function appsStuck(Tenant $tenant, array $stuck): void
    {
        $lines = array_map(
            fn (array $item): string => sprintf('%s has been at "%s" for %d days', $item['platform']->label('en'), $item['status']->label('en', $item['platform']), $item['days']),
            $stuck,
        );

        Log::info('Apps stuck in the same state', ['tenant_id' => $tenant->id, 'stuck' => $lines]);

        $this->notifyStaff("app-stuck:{$tenant->id}", Notification::make()
            ->title("App stuck: {$tenant->name}")
            ->body(implode('. ', $lines).'. Move it on, or ask the client what is holding it up.')
            ->warning()
            ->actions([
                Action::make('openClient')
                    ->label('Open client')
                    ->url(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /** A bell notification for every staff user, with "Open client", and the same as a queued email. */
    private function tellStaff(string $key, Tenant $tenant, string $title, string $body, string $status, string $subject, ?string $url = null): void
    {
        $url ??= TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin');

        $this->notifyStaff($key, Notification::make()
            ->title($title)
            ->body($body)
            ->status($status)
            ->actions([
                Action::make('openClient')
                    ->label('Open client')
                    ->url($url)
                    ->markAsRead(),
            ]));

        try {
            NotificationFacade::send($this->staff(), new StaffEmail($subject, [$body], $url));
        } catch (\Throwable $e) {
            Log::error('Staff alert: could not email staff', ['key' => $key, 'tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Card 8.2: the client added YottoCode to their Firebase project ("I've invited YottoCode" on
     * Setup). Staff save the server key and app files on the client next; until then the client is
     * in "Clients needing attention".
     */
    public function clientInvitedToFirebase(Tenant $tenant): void
    {
        Log::info('Client invited YottoCode to Firebase', ['tenant_id' => $tenant->id]);

        $this->notifyStaff("firebase-invited:{$tenant->id}", Notification::make()
            ->title('Firebase invite from a client')
            ->body(sprintf('Client "%s" added YottoCode to their Firebase project. Save the server key and both app files in the Firebase section of the client.', $tenant->name))
            ->info()
            ->actions([
                Action::make('openClient')
                    ->label('Open client')
                    ->url(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /**
     * Card 10.2: the client invited YottoCode to their Apple Developer or Google Play Console account
     * ("I've invited YottoCode" on Setup). Staff accept the invite, then mark it accepted on the client,
     * or send it back with a reason if it never arrived.
     */
    public function clientInvitedToStoreAccount(Tenant $tenant, StoreAccount $store): void
    {
        Log::info('Client invited YottoCode to a store account', ['tenant_id' => $tenant->id, 'store' => $store->value]);

        $this->notifyStaff("store-invited:{$store->value}:{$tenant->id}", Notification::make()
            ->title($store->label().' invite from a client')
            ->body(sprintf('Client "%s" invited YottoCode to their %s account (%s). Accept it, then press "Invite accepted" in the App store accounts section of the client, or "Not received" with a reason.', $tenant->name, $store->label(), $store->inviteHow()))
            ->info()
            ->actions([
                Action::make('openClient')
                    ->label('Open client')
                    ->url(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /**
     * Card 6.6: a client's store was reset (by its owner or by staff). Logged and sent to every staff
     * user, once per reset, with who asked for it and what was removed.
     *
     * @param  array<string, int>  $removed  rows removed per table
     * @param  list<string>  $problems  what could not be cleaned up, for staff to finish by hand
     */
    public function clientStoreReset(Tenant $tenant, ?User $requestedBy, array $removed, array $problems = []): void
    {
        $by = $requestedBy === null ? 'unknown user' : ($requestedBy->hasRole('super_admin') ? "staff ({$requestedBy->email})" : "their owner ({$requestedBy->email})");

        Log::info('Client store reset', [
            'tenant_id' => $tenant->id,
            'requested_by' => $requestedBy?->id,
            'removed' => $removed,
            'problems' => $problems,
        ]);

        $body = sprintf('Client "%s" was reset by %s and is back on step 1 of onboarding. Removed %d records.', $tenant->name, $by, array_sum($removed));

        if ($problems !== []) {
            $body .= ' To finish by hand: '.implode(' ', $problems);
        }

        $this->notifyStaff("store-reset:{$tenant->id}", Notification::make()
            ->title('Client store reset')
            ->body($body)
            ->status($problems === [] ? 'info' : 'warning')
            ->actions([
                Action::make('openClient')
                    ->label('Open client')
                    ->url(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'))
                    ->markAsRead(),
            ]));
    }

    /** @return Collection<int, User> every staff user (super_admin) */
    private function staff(): Collection
    {
        return User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->get();
    }

    /** Every staff user (super_admin) gets it in the admin panel's notifications, escaped (notifyStaff()). */
    /** Text as element content: <, > and & escaped; quotes stay readable (never used in an attribute). */
    private static function plainText(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Every staff bell goes out here. Titles and bodies are plain text that carries client names
     * and words, and the bell renders HTML, so both are escaped here, once, for every alert
     * (callers pass plain text; the emails escape their own).
     */
    private function notifyStaff(string $key, Notification $notification): void
    {
        $notification
            ->title(self::plainText($notification->getTitle()))
            ->body(self::plainText($notification->getBody()));

        try {
            $notification->sendToDatabase($this->staff());
        } catch (\Throwable $e) {
            Log::error('Staff alert: could not notify staff in the admin panel', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Card 8.1: no industry has a template, so clients can't get past the sign-up Template step.
     * One alert for the whole platform per window, not per client or page load: one fix serves every client.
     */
    public function starterTemplatesMissing(Tenant $tenant): bool
    {
        return $this->send(
            'starter-templates-missing',
            'Sign-up has no templates',
            sprintf('Client "%s" reached the Template step of sign-up, but no industry has an active template, so they cannot continue. Run `php artisan migrate --force` to add the starter templates, or turn a template on under Presets.', $tenant->name),
            ['tenant_id' => $tenant->id],
        );
    }

    public function pspCredentialsRejected(int $tenantId, int $gatewayId, string $gatewayType, ?string $clientName): bool
    {
        return $this->send(
            "psp-credentials:{$tenantId}:{$gatewayId}",
            'Payment provider rejected our credentials',
            sprintf('%s refused the credentials of client "%s" (gateway #%d). Payments for this client cannot be verified until they are fixed.', $gatewayType, $clientName ?? "#{$tenantId}", $gatewayId),
            ['tenant_id' => $tenantId, 'gateway_id' => $gatewayId, 'gateway_type' => $gatewayType],
            self::CREDENTIALS_WINDOW_SECONDS,
        );
    }

    /**
     * A shopper asked the client's store for their data: staff download the export from
     * Privacy requests and give it to the client.
     */
    public function shopperDataExportReady(int $tenantId, int $requestId, ?string $clientName): bool
    {
        return $this->send(
            "shopper-data-export:{$tenantId}:{$requestId}",
            'Customer data request ready',
            sprintf('A customer of client "%s" asked for the data we hold about them (privacy request #%d). Download the export from Privacy requests and send it to the client; the store platform expects it within 30 days.', $clientName ?? "#{$tenantId}", $requestId),
            ['tenant_id' => $tenantId, 'request_id' => $requestId],
        );
    }

    public function shopperDataRequestFailed(int $tenantId, int $requestId, string $type): bool
    {
        return $this->send(
            "shopper-data-failed:{$tenantId}:{$requestId}",
            'Privacy request failed',
            sprintf('Privacy request #%d (%s) for client #%d could not be completed after retries. Retry it from Privacy requests.', $requestId, $type, $tenantId),
            ['tenant_id' => $tenantId, 'request_id' => $requestId, 'type' => $type],
        );
    }
}
