<?php

namespace App\Services\Overview;

use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\Money;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Home\SectionValidator;
use App\Services\Welcome\WelcomeScreens;
use App\Support\CurrencyExponent;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Numbers and lists for a client's Overview (card 3.3). Everything comes from our own
 * tables (no store calls), one client at a time, cached per client for TTL seconds.
 *
 * An "app order" is an order the app placed in the store through native checkout: a
 * shopify_orders_mapping row. Its value is the checkout session amount, in the session currency.
 */
class ClientOverview
{
    public const TTL = 300;

    public const PERIODS = [7, 30];

    public const CHART_DAYS = 14;

    /** A cart with items untouched this long counts as abandoned. */
    public const ABANDONED_AFTER_HOURS = 24;

    /** "Coming up" lists scheduled content that starts within this many days. */
    public const COMING_UP_DAYS = 14;

    public function __construct(private LegacyBlockConverter $converter) {}

    public static function salesKey(int $tenantId, int $days): string
    {
        return "overview:client:{$tenantId}:sales:{$days}";
    }

    /** Keyed by the (UTC) day too, so a chart cached just before midnight isn't shown the next day. */
    public static function chartKey(int $tenantId, ?string $date = null): string
    {
        $date ??= Carbon::now()->toDateString();

        return "overview:client:{$tenantId}:orders-per-day:{$date}";
    }

    public static function liveKey(int $tenantId): string
    {
        return "overview:client:{$tenantId}:live";
    }

    /** Called when what shoppers see changes (publish, welcome screens), so the list isn't stale. */
    public static function forgetLiveContent(int $tenantId): void
    {
        Cache::forget(self::liveKey($tenantId));
    }

    public static function storeCurrency(int $tenantId): string
    {
        $config = AppConfiguration::where('tenant_id', $tenantId)->value('config');
        $config = is_string($config) ? json_decode($config, true) : $config;
        $currency = is_array($config) ? Arr::get($config, 'checkout.currency') : null;

        return is_string($currency) && $currency !== '' ? strtoupper($currency) : CurrencyExponent::DEFAULT_CURRENCY;
    }

    /**
     * App orders, revenue, average order value and abandoned carts for the last $days days,
     * each with the same figure for the $days before that.
     *
     * @return array{
     *     days: int,
     *     currency: string,
     *     orders: array{current: int, previous: int},
     *     revenue: array{current: string, previous: string},
     *     average: array{current: string|null, previous: string|null},
     *     abandoned_carts: array{current: int, previous: int},
     *     other_currency_orders: int,
     * }
     */
    public function sales(Tenant $tenant, int $days): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : self::PERIODS[0];

        return Cache::remember(self::salesKey($tenant->id, $days), self::TTL, fn (): array => $this->computeSales($tenant->id, $days));
    }

    private function computeSales(int $tenantId, int $days): array
    {
        $now = Carbon::now();
        $start = $now->copy()->subDays($days);
        $previousStart = $now->copy()->subDays(2 * $days);
        $currency = self::storeCurrency($tenantId);
        $exponent = Money::exponent($currency);

        // One grouped query over both periods (index: tenant_id, created_at).
        $rows = DB::table('shopify_orders_mapping as m')
            ->join('checkout_sessions as s', 's.id', '=', 'm.checkout_session_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.created_at', '>=', $previousStart)
            ->where('m.created_at', '<', $now)
            ->groupBy('s.currency')
            ->selectRaw('s.currency as currency')
            ->selectRaw('SUM(CASE WHEN m.created_at >= ? THEN 1 ELSE 0 END) as current_orders', [$start])
            ->selectRaw('SUM(CASE WHEN m.created_at < ? THEN 1 ELSE 0 END) as previous_orders', [$start])
            ->selectRaw('SUM(CASE WHEN m.created_at >= ? THEN s.amount ELSE 0 END) as current_revenue', [$start])
            ->selectRaw('SUM(CASE WHEN m.created_at < ? THEN s.amount ELSE 0 END) as previous_revenue', [$start])
            ->get();

        $orders = ['current' => 0, 'previous' => 0];
        $storeOrders = ['current' => 0, 'previous' => 0];
        $revenue = ['current' => 0.0, 'previous' => 0.0];
        $otherCurrencyOrders = 0;

        foreach ($rows as $row) {
            $orders['current'] += (int) $row->current_orders;
            $orders['previous'] += (int) $row->previous_orders;

            if (strtoupper((string) $row->currency) === $currency) {
                $storeOrders['current'] += (int) $row->current_orders;
                $storeOrders['previous'] += (int) $row->previous_orders;
                $revenue['current'] += (float) $row->current_revenue;
                $revenue['previous'] += (float) $row->previous_revenue;
            } else {
                $otherCurrencyOrders += (int) $row->current_orders;
            }
        }

        $format = fn (float $amount): string => number_format($amount, $exponent, '.', '');
        $average = fn (string $period): ?string => $storeOrders[$period] > 0
            ? $format($revenue[$period] / $storeOrders[$period])
            : null;

        // Abandoned: still has items and untouched for a day (a checkout through the app empties
        // the cart). A cart only becomes abandoned a day after its last activity, so both windows
        // are shifted back by that day and stay $days long each:
        // current [now - days - 24h, now - 24h), previous [now - 2*days - 24h, now - days - 24h).
        // Index: tenant_id, last_activity_at.
        $idleSince = $now->copy()->subHours(self::ABANDONED_AFTER_HOURS);
        $cartsStart = $idleSince->copy()->subDays($days);
        $cartsPreviousStart = $idleSince->copy()->subDays(2 * $days);
        $carts = DB::table('carts')
            ->where('tenant_id', $tenantId)
            ->where('last_activity_at', '>=', $cartsPreviousStart)
            ->where('last_activity_at', '<', $idleSince)
            ->where('cart_data->total_quantity', '>', 0)
            ->selectRaw('SUM(CASE WHEN last_activity_at >= ? THEN 1 ELSE 0 END) as current_carts', [$cartsStart])
            ->selectRaw('SUM(CASE WHEN last_activity_at < ? THEN 1 ELSE 0 END) as previous_carts', [$cartsStart])
            ->first();

        return [
            'days' => $days,
            'currency' => $currency,
            'orders' => $orders,
            'revenue' => ['current' => $format($revenue['current']), 'previous' => $format($revenue['previous'])],
            'average' => ['current' => $average('current'), 'previous' => $average('previous')],
            'abandoned_carts' => ['current' => (int) ($carts->current_carts ?? 0), 'previous' => (int) ($carts->previous_carts ?? 0)],
            'other_currency_orders' => $otherCurrencyOrders,
        ];
    }

    /**
     * App orders per day (UTC days) for the last CHART_DAYS days, today included, oldest first.
     *
     * @return list<array{date: string, orders: int}>
     */
    public function ordersPerDay(Tenant $tenant): array
    {
        $today = Carbon::now()->startOfDay();

        return Cache::remember(self::chartKey($tenant->id, $today->toDateString()), self::TTL, function () use ($today, $tenant): array {
            $from = $today->copy()->subDays(self::CHART_DAYS - 1);

            $counts = DB::table('shopify_orders_mapping')
                ->where('tenant_id', $tenant->id)
                ->where('created_at', '>=', $from)
                ->selectRaw('DATE(created_at) as day, COUNT(*) as orders')
                ->groupBy('day')
                ->pluck('orders', 'day');

            $days = [];

            for ($date = $from->copy(); $date->lte($today); $date->addDay()) {
                $key = $date->toDateString();
                $days[] = ['date' => $key, 'orders' => (int) ($counts[$key] ?? 0)];
            }

            return $days;
        });
    }

    /**
     * What shoppers see now and soon: scheduled Home screen sections (published only, of a
     * type the client's theme shows), the announcement bar, and whether welcome screens are on.
     *
     * Times are ISO 8601 UTC strings so the cached value stays plain data; the widget shows them in
     * the client's time zone. `next_change` is when the lists next change (a start or an end).
     *
     * @return array{
     *     live: list<array{name: string, type: string, tab: string, tab_handle: string|null, starts_at: string|null, ends_at: string|null}>,
     *     coming_up: list<array{name: string, type: string, tab: string, tab_handle: string|null, starts_at: string|null, ends_at: string|null}>,
     *     announcement: array{status: string, text: string|null, ends_at: string|null, starts_at: string|null, tab_handle: string|null},
     *     welcome_on: bool,
     *     next_change: string|null,
     * }
     */
    public function liveContent(Tenant $tenant): array
    {
        $key = self::liveKey($tenant->id);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $content = $this->computeLiveContent($tenant);

        // Kept until the next start or end changes the lists (at most TTL), so a section never
        // stays under "Live now" after it ends, or under "Coming up" after it starts.
        $ttl = self::TTL;

        if ($content['next_change'] !== null) {
            $ttl = max(1, min($ttl, (int) ceil(Carbon::now()->diffInSeconds(Carbon::parse($content['next_change']), false))));
        }

        Cache::put($key, $content, $ttl);

        return $content;
    }

    private function computeLiveContent(Tenant $tenant): array
    {
        $now = Carbon::now();
        $soon = $now->copy()->addDays(self::COMING_UP_DAYS);
        $theme = $tenant->theme ?? Theme::default();
        // Type => most sections of that type shown per tab (null = no cap), as the app applies it.
        $caps = $theme ? array_column($theme->toContract()['allowed_sections'], 'max', 'type') : [];

        $live = [];
        $comingUp = [];
        $announcement = null;
        $nextChange = null;
        $boundary = function (?Carbon $at) use (&$nextChange, $now): void {
            if ($at !== null && $at->gt($now) && ($nextChange === null || $at->lt($nextChange))) {
                $nextChange = $at->copy();
            }
        };

        foreach ($this->publishedTabs($tenant) as [$tabName, $handle, $sections]) {
            $shownNow = $this->shownAt($sections, $caps, $now);

            foreach ($sections as $index => $section) {
                $type = $section['type'] ?? null;

                if (! is_string($type) || ! array_key_exists($type, $caps) || ($section['visible'] ?? false) !== true) {
                    continue;
                }

                [$startsAt, $endsAt] = $this->window($section['schedule'] ?? null);

                if ($startsAt === false) {
                    continue; // unreadable schedule: the app doesn't show it either
                }

                $boundary($startsAt);
                $boundary($endsAt);
                // A start further out than the window enters "Coming up" COMING_UP_DAYS before it.
                $boundary($startsAt?->copy()->subDays(self::COMING_UP_DAYS));

                // Over its type's cap the app leaves a section out, so it isn't listed either.
                $isLive = isset($shownNow[$index]);
                $isComing = $startsAt !== null && $startsAt->gt($now) && $startsAt->lte($soon)
                    && isset($this->shownAt($sections, $caps, $startsAt)[$index]);

                $item = [
                    'name' => $this->sectionName($section),
                    'type' => SectionValidator::typeLabel($type),
                    'tab' => $tabName,
                    'tab_handle' => $handle,
                    'starts_at' => $startsAt?->toIso8601ZuluString(),
                    'ends_at' => $endsAt?->toIso8601ZuluString(),
                ];

                if ($type === 'announcement_bar' && ($isLive || $isComing) && ($announcement === null || ($isLive && $announcement['status'] !== 'live'))) {
                    $announcement = ['status' => $isLive ? 'live' : 'scheduled', 'text' => $item['name'], 'starts_at' => $item['starts_at'], 'ends_at' => $item['ends_at'], 'tab_handle' => $handle];
                }

                // Only scheduled content: sections without a schedule are simply "the home screen".
                if ($isLive && $endsAt !== null) {
                    $live[] = $item;
                } elseif ($isComing) {
                    $comingUp[] = $item;
                }
            }
        }

        usort($live, fn (array $a, array $b): int => strcmp($a['ends_at'], $b['ends_at']));
        usort($comingUp, fn (array $a, array $b): int => strcmp($a['starts_at'], $b['starts_at']));

        $welcome = app(WelcomeScreens::class)->forTenant($tenant);

        return [
            'live' => $live,
            'coming_up' => $comingUp,
            'announcement' => $announcement ?? ['status' => 'off', 'text' => null, 'starts_at' => null, 'ends_at' => null, 'tab_handle' => null],
            'welcome_on' => ($welcome['enabled'] ?? false) === true && ($welcome['screens'] ?? []) !== [],
            'next_change' => $nextChange?->toIso8601ZuluString(),
        ];
    }

    /**
     * Indexes of the sections the app shows at $at, like HomeScreenService::visibleSections():
     * visible, inside their schedule, of a type the theme allows and within its cap, in order.
     *
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, int|null>  $caps
     * @return array<int, true>
     */
    private function shownAt(array $sections, array $caps, Carbon $at): array
    {
        $counts = [];
        $shown = [];

        foreach ($sections as $index => $section) {
            $type = $section['type'] ?? null;

            if (! is_string($type) || ! array_key_exists($type, $caps) || ($section['visible'] ?? false) !== true) {
                continue;
            }

            [$startsAt, $endsAt] = $this->window($section['schedule'] ?? null);

            if ($startsAt === false || ($startsAt !== null && $startsAt->gt($at)) || ($endsAt !== null && $endsAt->lte($at))) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;

            if ($caps[$type] !== null && $counts[$type] > $caps[$type]) {
                continue;
            }

            $shown[$index] = true;
        }

        return $shown;
    }

    /**
     * Published, active tabs as [name, category handle (null = default tab), sections].
     *
     * @return list<array{0: string, 1: string|null, 2: list<array<string, mixed>>}>
     */
    private function publishedTabs(Tenant $tenant): array
    {
        $tabs = HomeTab::where('tenant_id', $tenant->id)
            ->active()
            ->whereNotNull('published_at')
            ->orderByDesc('is_default')
            ->orderBy('category_title')
            ->get(['id', 'tenant_id', 'is_default', 'category_handle', 'category_title', 'sections', 'layout_data']);

        $result = [];

        foreach ($tabs as $tab) {
            $sections = $tab->sections ?? $this->converter->convert($tab->layout_data ?? [], ['tenant_id' => $tenant->id, 'home_tab_id' => $tab->id]);
            $result[] = [
                $tab->is_default ? 'Default tab' : ($tab->category_title ?: $tab->category_handle),
                $tab->is_default ? null : $tab->category_handle,
                array_values(array_filter($sections, 'is_array')),
            ];
        }

        return $result;
    }

    /**
     * @return array{0: Carbon|null|false, 1: Carbon|null} false when the schedule can't be read
     */
    private function window(mixed $schedule): array
    {
        if (! is_array($schedule)) {
            return [null, null];
        }

        try {
            return [
                isset($schedule['starts_at']) ? Carbon::parse($schedule['starts_at']) : null,
                isset($schedule['ends_at']) ? Carbon::parse($schedule['ends_at']) : null,
            ];
        } catch (\Throwable) {
            return [false, null];
        }
    }

    /** The English title a client gave the section, or its type's plain name. */
    private function sectionName(array $section): string
    {
        $props = is_array($section['props'] ?? null) ? $section['props'] : [];

        foreach (['title.en', 'messages.0.text.en', 'slides.0.title.en', 'items.0.title.en'] as $path) {
            $text = Arr::get($props, $path);

            if (is_string($text) && trim($text) !== '') {
                return trim($text);
            }
        }

        return SectionValidator::typeLabel((string) ($section['type'] ?? ''));
    }
}
