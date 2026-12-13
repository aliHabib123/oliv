<?php

namespace App\Filament\Widgets;

use App\Models\CartEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Home\HomeStoreHealth;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PopularProductsChart extends ChartWidget
{
    protected ?string $heading = 'Most Added Products (Last 30 Days)';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '450px';

    /** Seconds a "Product #…" label is kept when the store couldn't name the product. */
    public const FALLBACK_TTL = 300;

    protected function getData(): array
    {
        /** @var User|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'tenant')) {
            return [
                'datasets' => [],
                'labels' => [],
            ];
        }

        $tenant = $user->tenant;

        if (! $tenant) {
            return [
                'datasets' => [],
                'labels' => [],
            ];
        }

        // Get top 10 products by quantity added
        $topProducts = CartEvent::where('tenant_id', $tenant->id)
            ->where('event_type', 'add_to_cart')
            ->where('created_at', '>=', now()->subDays(30))
            ->select('product_id', DB::raw('SUM(quantity) as total_quantity'))
            ->groupBy('product_id')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get();

        // Product titles from the store, cached per client for an hour
        $labels = $topProducts->map(fn ($item) => $this->label($tenant, (string) $item->product_id))->toArray();

        $data = $topProducts->pluck('total_quantity')->toArray();

        return [
            'datasets' => [
                [
                    'label' => 'Quantity Added',
                    'data' => $data,
                    'backgroundColor' => 'rgba(132, 117, 78, 0.7)',
                    'borderColor' => 'rgb(132, 117, 78)',
                    'borderWidth' => 1,
                ],
            ],
            'labels' => $labels,
        ];
    }

    private function label(Tenant $tenant, string $productId): string
    {
        $key = "product_title_{$tenant->id}_{$productId}";

        if ($title = Cache::get($key)) {
            return $title;
        }

        // Store reads use the home screen's short timeout and down flag, so a down store
        // costs one failed read per window, not one per product on every dashboard load.
        $title = null;

        if (! HomeStoreHealth::isDown($tenant->id)) {
            try {
                $title = HomeStoreHealth::read(fn () => app(CommerceManager::class)->forTenant($tenant)->product($productId)?->title);
            } catch (\Throwable $exception) {
                HomeStoreHealth::failed($tenant->id, $exception, ['while' => 'naming popular products']);
            }
        }

        if (! $title) {
            $parts = explode('/', $productId);
            $fallback = 'Product #'.substr(end($parts), -6);
            Cache::put($key, $fallback, self::FALLBACK_TTL);

            return $fallback;
        }

        // Truncate for display, full title shown in tooltip
        $title = strlen($title) > 30 ? substr($title, 0, 27).'...' : $title;
        Cache::put($key, $title, 3600);

        return $title;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
            'scales' => [
                'x' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'stepSize' => 1,
                    ],
                ],
                'y' => [
                    'ticks' => [
                        'autoSkip' => false,
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
            'maintainAspectRatio' => false,
        ];
    }
}
