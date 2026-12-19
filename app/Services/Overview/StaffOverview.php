<?php

namespace App\Services\Overview;

use App\Enums\AppStatus;
use App\Enums\StoreAccount;
use App\Models\CheckoutSession;
use App\Models\Tenant;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff Overview (card 3.3): client counts, the onboarding funnel and clients needing
 * attention, from our own tables only. One snapshot query per part, cached TTL seconds.
 *
 * Onboarding has no per-step record, so each step is read from what the step saves
 * (see stepsDone()); a later step implies the earlier ones, since the wizard is linear.
 */
class StaffOverview
{
    public const TTL = 300;

    public const STUCK_AFTER_DAYS = 3;

    /** Shopify access without a refresh token, expiring within this many days, needs a reconnect. */
    public const TOKEN_WARNING_DAYS = 3;

    /** Funnel steps in wizard order => on-screen name. */
    public const STEPS = [
        'connect_store' => 'Connect store',
        'template' => 'Template',
        'branding' => 'Branding',
        'categories' => 'Top-level categories',
        'store_info' => 'Store info',
        'complete' => 'Complete',
    ];

    /** Client statuses that leave a client out of onboarding and attention (not paid, or closed). */
    private const INACTIVE_STATUSES = ['pending_payment', 'suspended', 'cancelled'];

    public const CLIENTS_KEY = 'overview:staff:clients';

    public const FUNNEL_KEY = 'overview:staff:funnel';

    public const ATTENTION_KEY = 'overview:staff:attention';

    /** A token whose refresh should have happened more than this long ago has stopped renewing. */
    public const STALE_REFRESH_HOURS = 24;

    /** Every cached part: a client's status, onboarding or app status changed. */
    public static function forget(): void
    {
        foreach ([self::CLIENTS_KEY, self::FUNNEL_KEY, self::ATTENTION_KEY] as $key) {
            Cache::forget($key);
        }
    }

    /** clients(), read once per request (the class is bound scoped). */
    private ?Collection $clients = null;

    /**
     * @return array{total: int, live: int, onboarding: int, suspended: int}
     */
    public function clientCounts(): array
    {
        return Cache::remember(self::CLIENTS_KEY, self::TTL, function (): array {
            $clients = $this->clients();

            return [
                'total' => $clients->count(),
                'live' => $clients->filter(fn (array $c): bool => $this->isLive($c))->count(),
                'onboarding' => $clients->filter(fn (array $c): bool => $this->isOnboarding($c))->count(),
                'suspended' => $clients->where('status', 'suspended')->count(),
            ];
        });
    }

    /**
     * How many clients reached each step, over every client that has paid (not awaiting
     * payment). "Reached" = every step before it is done; Complete = onboarding finished.
     *
     * @return array{started: int, steps: list<array{key: string, label: string, count: int}>}
     */
    public function funnel(): array
    {
        return Cache::remember(self::FUNNEL_KEY, self::TTL, function (): array {
            $clients = $this->clients()->reject(fn (array $c): bool => $c['status'] === 'pending_payment');
            $keys = array_keys(self::STEPS);
            $steps = [];

            foreach ($keys as $index => $key) {
                // Reached step N = done steps 0..N-1 (the first step is reached by everyone).
                $count = $index === 0
                    ? $clients->count()
                    : $clients->filter(fn (array $c): bool => $c['done'] >= $index)->count();

                $steps[] = ['key' => $key, 'label' => self::STEPS[$key], 'count' => $count];
            }

            return ['started' => $clients->count(), 'steps' => $steps];
        });
    }

    /**
     * Clients needing attention, worst first, each with its reasons (plain sentences).
     *
     * @return list<array{id: int, name: string, reasons: list<array{key: string, text: string}>}>
     */
    public function needingAttention(): array
    {
        return Cache::remember(self::ATTENTION_KEY, self::TTL, function (): array {
            $now = Carbon::now();
            $since = $now->copy()->subDay();

            // Failed checkouts in the last 24 h, per client (index: status, updated_at).
            $failures = DB::table('checkout_sessions')
                ->where('status', CheckoutSession::STATUS_FAILED)
                ->where('updated_at', '>=', $since)
                ->groupBy('tenant_id')
                ->selectRaw('tenant_id')
                ->selectRaw("SUM(CASE WHEN failure_reason LIKE 'Shopify order creation failed%' THEN 1 ELSE 0 END) as failed_orders")
                ->selectRaw('COUNT(*) as failed_sessions')
                ->get()
                ->keyBy('tenant_id');

            $pastDue = self::idSet(DB::table('subscriptions')->where('status', 'past_due')->distinct()->pluck('tenant_id'));

            $published = self::idSet(DB::table('home_tabs')
                ->where('is_default', true)
                ->where('status', 'active')
                ->whereNotNull('published_at')
                ->distinct()
                ->pluck('tenant_id'));

            $checkoutThreshold = max(1, (int) config('overview.checkout_failures_threshold', 3));

            $rows = [];

            foreach ($this->clients() as $client) {
                if (isset(self::inactiveStatuses()[$client['status']])) {
                    continue;
                }

                $reasons = [];
                $complete = $client['done'] >= self::complete();

                if (! $complete && $client['created_at']->lt($now->copy()->subDays(self::STUCK_AFTER_DAYS))) {
                    $step = self::STEPS[array_keys(self::STEPS)[$client['done']]];
                    $days = (int) $client['created_at']->diffInDays($now);
                    $reasons[] = ['key' => 'stuck', 'text' => "Onboarding stuck at {$step}, signed up {$days} days ago"];
                }

                if ($complete && ! $client['connected']) {
                    $reasons[] = ['key' => 'shopify', 'text' => 'Shopify not connected'];
                } elseif ($client['connected'] && $client['token_expires_at'] !== null) {
                    $expiresAt = $client['token_expires_at'];

                    if ($client['has_refresh_token']) {
                        // Renewed on the next store call; still expired a day later means renewing stopped working.
                        if ($expiresAt->lt($now->copy()->subHours(self::STALE_REFRESH_HOURS))) {
                            $reasons[] = ['key' => 'shopify', 'text' => 'Shopify access not renewed since '.$expiresAt->format('j M Y')];
                        }
                    } elseif ($expiresAt->lte($now)) {
                        $reasons[] = ['key' => 'shopify', 'text' => 'Shopify access expired on '.$expiresAt->format('j M Y')];
                    } elseif ($expiresAt->lte($now->copy()->addDays(self::TOKEN_WARNING_DAYS))) {
                        $reasons[] = ['key' => 'shopify', 'text' => 'Shopify access expires on '.$expiresAt->format('j M Y')];
                    }
                }

                if ($complete && ! isset($published[$client['id']])) {
                    $reasons[] = ['key' => 'home', 'text' => 'No published Home screen'];
                }

                if ($failure = $failures->get($client['id'])) {
                    $failedOrders = (int) $failure->failed_orders;
                    $otherFailures = (int) $failure->failed_sessions - $failedOrders;

                    if ($failedOrders > 0) {
                        $reasons[] = ['key' => 'orders', 'text' => $failedOrders === 1
                            ? '1 paid order not created in the store (last 24 h)'
                            : "{$failedOrders} paid orders not created in the store (last 24 h)"];
                    }

                    if ($otherFailures >= $checkoutThreshold) {
                        $reasons[] = ['key' => 'checkout', 'text' => $otherFailures === 1
                            ? '1 failed checkout (last 24 h)'
                            : "{$otherFailures} failed checkouts (last 24 h)"];
                    }
                }

                // Card 10.3: the client submitted their app; staff review it and build it next.
                if ($client['app_status'] === AppStatus::Submitted->value) {
                    $reasons[] = ['key' => 'submitted', 'text' => 'App submitted'.($client['app_status_changed_at'] ? ' on '.$client['app_status_changed_at']->format('j M Y') : '').'. Review it and start the build'];
                }

                // Card 8.2: the client invited us to their Firebase project; staff save the key and files.
                if ($client['firebase_invited_at'] !== null && ! $client['firebase_saved']) {
                    $reasons[] = ['key' => 'firebase', 'text' => 'Waiting on us: Firebase invite since '.$client['firebase_invited_at']->format('j M Y').'. Save the server key and both app files'];
                }

                // Card 10.2: the client invited us to a store account; staff accept it and mark it on the client.
                foreach ($client['store_invites'] as $label => $invitedAt) {
                    $reasons[] = ['key' => 'store_invite', 'text' => "Waiting on us: {$label} invite since ".$invitedAt->format('j M Y').'. Accept it and mark it on the client'];
                }

                // Card 6.2: staff asked the client for something; follow up until it is done.
                if ($client['app_status'] === AppStatus::NeedsAction->value) {
                    $waitingSince = $client['app_status_changed_at'] ? ' since '.$client['app_status_changed_at']->format('j M Y') : '';
                    $reasons[] = ['key' => 'needs_action', 'text' => 'App waiting on the client'.$waitingSince.($client['app_status_reason'] ? ': '.Str::limit($client['app_status_reason'], 80) : '')];
                }

                // Card 10.4: Apple or Google rejected the app; staff fix it and send it again.
                if ($client['app_status'] === AppStatus::Rejected->value) {
                    $reasons[] = ['key' => 'rejected', 'text' => 'App rejected by the store'.($client['app_status_reason'] ? ': '.Str::limit($client['app_status_reason'], 80) : '')];
                }

                if ($client['status'] === 'past_due' || isset($pastDue[$client['id']])) {
                    $reasons[] = ['key' => 'past_due', 'text' => 'Subscription payment past due'.self::graceLeft($client, $now)];
                }

                if ($reasons !== []) {
                    $rows[] = ['id' => $client['id'], 'name' => $client['name'], 'reasons' => $reasons];
                }
            }

            usort($rows, fn (array $a, array $b): int => [count($b['reasons']), $a['name']] <=> [count($a['reasons']), $b['name']]);

            return $rows;
        });
    }

    /**
     * Every client with what the dashboard needs, from one query (clients are few; the
     * onboarding state lives in JSON, so it is read here rather than in SQL).
     *
     * `done` = number of funnel steps finished, 0..complete() (complete() = onboarding complete).
     *
     * @return Collection<int, array{id: int, name: string, status: string, past_due_since: Carbon|null, created_at: Carbon, connected: bool, token_expires_at: Carbon|null, has_refresh_token: bool, active_subscription: bool, done: int, app_status: string, app_status_reason: string|null, app_status_changed_at: Carbon|null, firebase_invited_at: Carbon|null, firebase_saved: bool, store_invites: array<string, Carbon>}>
     */
    private function clients(): Collection
    {
        return $this->clients ??= $this->loadClients();
    }

    private function loadClients(): Collection
    {
        $activeSubscriptions = self::idSet(DB::table('subscriptions')->where('status', 'active')->distinct()->pluck('tenant_id'));

        // Only whether the Shopify tokens are there: the secrets themselves are never loaded.
        return DB::table('tenants as t')
            ->leftJoin('app_configurations as c', 'c.tenant_id', '=', 't.id')
            ->orderBy('t.id')
            ->select([
                't.id', 't.name', 't.status', 't.past_due_since', 't.created_at',
                't.shopify_shop_domain', 't.shopify_admin_token_expires_at', 't.app_status', 't.app_status_reason', 't.app_status_changed_at', 't.firebase_invited_at', 'c.config',
                't.apple_invited_at', 't.apple_invite_accepted_at', 't.google_invited_at', 't.google_invite_accepted_at',
            ])
            // Card 8.2: staff saved the Firebase server key and both app files (the Setup step's done rule).
            ->selectRaw('(t.firebase_service_account IS NOT NULL AND t.firebase_android_config IS NOT NULL AND t.firebase_ios_config IS NOT NULL) as firebase_saved')
            ->selectRaw("(t.shopify_admin_token IS NOT NULL AND t.shopify_admin_token <> '') as has_token")
            ->selectRaw("(t.shopify_admin_refresh_token IS NOT NULL AND t.shopify_admin_refresh_token <> '') as has_refresh_token")
            ->get()
            ->unique('id')
            ->map(function (object $row) use ($activeSubscriptions): array {
                $config = is_string($row->config) ? json_decode($row->config, true) : null;
                $config = is_array($config) ? $config : [];
                $connected = filled($row->shopify_shop_domain) && (bool) $row->has_token;

                return [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'status' => (string) $row->status,
                    'past_due_since' => $row->past_due_since ? Carbon::parse($row->past_due_since) : null,
                    'created_at' => Carbon::parse($row->created_at),
                    'connected' => $connected,
                    'token_expires_at' => $row->shopify_admin_token_expires_at ? Carbon::parse($row->shopify_admin_token_expires_at) : null,
                    'has_refresh_token' => (bool) $row->has_refresh_token,
                    'active_subscription' => isset($activeSubscriptions[(int) $row->id]),
                    'done' => OnboardingLink::stepsDone($config, $connected),
                    'app_status' => (string) $row->app_status,
                    'app_status_reason' => $row->app_status_reason !== null ? (string) $row->app_status_reason : null,
                    'app_status_changed_at' => $row->app_status_changed_at ? Carbon::parse($row->app_status_changed_at) : null,
                    'firebase_invited_at' => $row->firebase_invited_at ? Carbon::parse($row->firebase_invited_at) : null,
                    'firebase_saved' => (bool) $row->firebase_saved,
                    // Card 10.2: store label => when the client said they invited us, for invites not accepted yet.
                    'store_invites' => collect(StoreAccount::cases())
                        ->filter(fn (StoreAccount $store): bool => $row->{$store->invitedColumn()} !== null && $row->{$store->acceptedColumn()} === null)
                        ->mapWithKeys(fn (StoreAccount $store): array => [$store->label() => Carbon::parse($row->{$store->invitedColumn()})])
                        ->all(),
                ];
            })
            ->values();
    }

    /** Card 6.9: how long a past-due client's app keeps working (Tenant::billingGraceEnd()). */
    private static function graceLeft(array $client, Carbon $now): string
    {
        if ($client['status'] !== 'past_due' || $client['past_due_since'] === null) {
            return '';
        }

        $end = Tenant::billingGraceEnd($client['past_due_since']);

        if ($end->lte($now)) {
            return ', app stopped on '.$end->format('j M Y');
        }

        $days = (int) ceil($now->diffInDays($end));

        return $days === 1 ? ', app stops in 1 day' : ", app stops in {$days} days";
    }

    /** `done` of a client whose onboarding is complete: the last step, "Complete". */
    public static function complete(): int
    {
        return count(self::STEPS) - 1;
    }

    /** Onboarding complete, an active subscription, and not suspended. */
    private function isLive(array $client): bool
    {
        return $client['done'] >= self::complete() && $client['active_subscription'] && ! isset(self::inactiveStatuses()[$client['status']]);
    }

    /** Paid (or staff-created), not suspended, onboarding not finished. */
    private function isOnboarding(array $client): bool
    {
        return $client['done'] < self::complete() && ! isset(self::inactiveStatuses()[$client['status']]);
    }

    /** @return array<string, int> status => index, for isset() lookups */
    private static function inactiveStatuses(): array
    {
        return array_flip(self::INACTIVE_STATUSES);
    }

    /**
     * @param  iterable<int|string>  $ids
     * @return array<int, true> client id => true, for isset() lookups
     */
    private static function idSet(iterable $ids): array
    {
        $set = [];

        foreach ($ids as $id) {
            $set[(int) $id] = true;
        }

        return $set;
    }
}
