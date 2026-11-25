<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Overview\ClientOverview;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;

/** Client Overview chart (card 3.3): app orders per day, last 14 days. */
class ClientOrdersChart extends ChartWidget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 2;

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    public static function canView(): bool
    {
        return OverviewAccess::canSeeSales();
    }

    /** @var list<array{date: string, orders: int}>|null for this render only */
    protected ?array $days = null;

    /** @return list<array{date: string, orders: int}> */
    public function days(): array
    {
        return $this->days ??= app(ClientOverview::class)->ordersPerDay(OverviewAccess::tenant());
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'App orders per day';
    }

    public function getDescription(): string|Htmlable|null
    {
        $total = array_sum(array_column($this->days(), 'orders'));

        return $total === 0
            ? 'No app orders in the last '.ClientOverview::CHART_DAYS.' days yet. They show here as soon as shoppers check out in your app.'
            : 'Last '.ClientOverview::CHART_DAYS.' days, '.number_format($total).' '.($total === 1 ? 'order' : 'orders').' in total.';
    }

    protected function getData(): array
    {
        $days = $this->days();

        return [
            'datasets' => [[
                'label' => 'App orders',
                'data' => array_column($days, 'orders'),
                // Brand blue (--yc-blue-strong); reads on light and dark backgrounds.
                'backgroundColor' => 'rgba(42, 171, 238, 0.75)',
                'borderColor' => '#2aabee',
                'borderWidth' => 1,
                'borderRadius' => 6,
            ]],
            'labels' => array_map(fn (array $day): string => Carbon::parse($day['date'])->format('j M'), $days),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'y' => ['beginAtZero' => true, 'suggestedMax' => 5, 'ticks' => ['precision' => 0]],
                'x' => ['grid' => ['display' => false]],
            ],
        ];
    }
}
