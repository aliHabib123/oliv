<?php

namespace App\Filament\Widgets;

use App\Models\CartEvent;
use App\Models\CheckoutSession;
use App\Models\User;
use App\Services\Commerce\Data\Money;
use App\Services\Overview\ClientOverview;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Str;

class CartStatsOverview extends BaseWidget
{
    protected function getStats(): array
    {
        /** @var User|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'tenant')) {
            return [];
        }

        $tenant = $user->tenant;

        if (! $tenant) {
            return [];
        }

        // Total items added to cart (last 30 days)
        $totalItemsAdded = CartEvent::where('tenant_id', $tenant->id)
            ->where('event_type', 'add_to_cart')
            ->where('created_at', '>=', now()->subDays(30))
            ->sum('quantity');

        // Native checkouts started (last 30 days)
        $totalCheckouts = CheckoutSession::where('tenant_id', $tenant->id)
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        // App orders and their value, as on the Overview (last 30 days)
        $sales = app(ClientOverview::class)->sales($tenant, 30);
        $completedOrders = $sales['orders']['current'];

        // Conversion rate
        $conversionRate = $totalCheckouts > 0
            ? round(($completedOrders / $totalCheckouts) * 100, 1)
            : 0;

        return [
            Stat::make('Items Added to Cart', $totalItemsAdded)
                ->description('Last 30 days')
                ->descriptionIcon('heroicon-m-shopping-cart')
                ->color('success'),

            Stat::make('Checkouts Created', $totalCheckouts)
                ->description('Last 30 days')
                ->descriptionIcon('heroicon-m-cursor-arrow-rays')
                ->color('info'),

            Stat::make('Orders Completed', $completedOrders)
                ->description("Conversion rate: {$conversionRate}%")
                ->descriptionIcon('heroicon-m-check-circle')
                ->color('success'),

            Stat::make('Total Order Value', $sales['currency'].' '.number_format((float) $sales['revenue']['current'], Money::exponent($sales['currency'])))
                ->description($sales['other_currency_orders'] > 0
                    ? 'Last 30 days; '.$sales['other_currency_orders'].' '.Str::plural('order', $sales['other_currency_orders']).' in other currencies not included'
                    : 'Last 30 days')
                ->descriptionIcon('heroicon-m-currency-dollar')
                ->color('warning'),
        ];
    }
}
