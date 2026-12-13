<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Commerce\Data\Money;
use App\Services\Overview\ClientOverview;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Client Overview sales tiles (card 3.3): app orders, app revenue, average order value and
 * abandoned carts for the period picked above the widgets, against the period before.
 */
class ClientSalesStats extends StatsOverviewWidget
{
    use ChecksWidgetAccess;
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected int|array|null $columns = ['md' => 2, 'xl' => 4];

    public static function canView(): bool
    {
        return OverviewAccess::canSeeSales();
    }

    public function period(): int
    {
        $period = (int) ($this->pageFilters['period'] ?? ClientOverview::PERIODS[0]);

        return in_array($period, ClientOverview::PERIODS, true) ? $period : ClientOverview::PERIODS[0];
    }

    /** @var array<int, array<string, mixed>> period => sales, for this render only */
    protected array $salesByPeriod = [];

    /** @return array<string, mixed> */
    public function sales(): array
    {
        $period = $this->period();

        return $this->salesByPeriod[$period] ??= app(ClientOverview::class)->sales(OverviewAccess::tenant(), $period);
    }

    protected function getHeading(): ?string
    {
        return 'Sales from your app';
    }

    protected function getDescription(): ?string
    {
        $sales = $this->sales();
        $text = "Last {$sales['days']} days, compared with the {$sales['days']} days before. Only orders placed in your app count.";

        if ($sales['other_currency_orders'] > 0) {
            $text .= $sales['other_currency_orders'] === 1
                ? " Revenue is in {$sales['currency']}: 1 order in another currency isn't counted in revenue or average order value."
                : " Revenue is in {$sales['currency']}: {$sales['other_currency_orders']} orders in other currencies aren't counted in revenue or average order value.";
        }

        return $text;
    }

    protected function getStats(): array
    {
        $sales = $this->sales();
        $days = $sales['days'];
        $currency = $sales['currency'];

        $orders = Stat::make('App orders', number_format($sales['orders']['current']));
        $revenue = Stat::make('App revenue', self::money($sales['revenue']['current'], $currency));
        $average = Stat::make('Average order value', $sales['average']['current'] === null ? '–' : self::money($sales['average']['current'], $currency));
        $carts = Stat::make('Abandoned carts', number_format($sales['abandoned_carts']['current']));

        self::withChange($orders, $sales['orders']['current'], $sales['orders']['previous'], $days);
        self::withChange($revenue, (float) $sales['revenue']['current'], (float) $sales['revenue']['previous'], $days);

        if ($sales['average']['current'] === null) {
            $average->description('No app orders yet in this period');
        } else {
            self::withChange($average, (float) $sales['average']['current'], (float) ($sales['average']['previous'] ?? 0), $days);
        }

        self::withChange($carts, $sales['abandoned_carts']['current'], $sales['abandoned_carts']['previous'], $days, higherIsBetter: false);

        return [
            $orders->extraAttributes(['data-tile' => 'orders']),
            $revenue->extraAttributes(['data-tile' => 'revenue']),
            $average->extraAttributes(['data-tile' => 'average']),
            $carts->extraAttributes(['data-tile' => 'abandoned_carts']),
        ];
    }

    public static function money(string $amount, string $currency): string
    {
        return $currency.' '.number_format((float) $amount, Money::exponent($currency));
    }

    /** "+25% vs previous 7 days", in green when it's good news and red when it isn't. */
    public static function changeText(float $current, float $previous, int $days): string
    {
        if ($previous == 0.0) {
            return $current == 0.0 ? "No change from the previous {$days} days" : "None in the previous {$days} days";
        }

        $percent = (int) round(($current - $previous) / $previous * 100);

        return match (true) {
            $percent === 0 => "Same as the previous {$days} days",
            $percent > 0 => "+{$percent}% vs previous {$days} days",
            default => '−'.abs($percent)."% vs previous {$days} days",
        };
    }

    private static function withChange(Stat $stat, float $current, float $previous, int $days, bool $higherIsBetter = true): void
    {
        $stat->description(self::changeText($current, $previous, $days));

        if ($current == $previous) {
            return;
        }

        $up = $current > $previous;

        $stat->descriptionIcon($up ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color($up === $higherIsBetter ? 'success' : 'danger');
    }
}
