<?php

namespace App\Filament\Pages;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\CartEventsChart;
use App\Filament\Widgets\CartStatsOverview;
use App\Filament\Widgets\PopularProductsChart;
use App\Filament\Widgets\RecentCheckoutsTable;
use App\Models\Tenant;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Contracts\Auth\Authenticatable;

class CartAnalytics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::INSIGHTS;

    protected static ?string $navigationLabel = 'Cart & checkout';

    protected static ?int $navigationSort = 1;

    /** Client sidebar only; staff opening it keep the old behaviour. */
    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    protected static ?string $title = 'Cart & Checkout Analytics';

    public ?Tenant $tenant = null;

    public function mount(): void
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            abort(403);
        }

        if ($user->hasRole('super_admin')) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->tenant = $this->resolveTenant();
    }

    public static function canAccess(): bool
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasAnyRole')) {
            return $user->hasAnyRole(['super_admin', 'owner', 'admin']);
        }

        return false;
    }

    protected function resolveTenant(): Tenant
    {
        /** @var Authenticatable $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'tenant')) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        /** @var Tenant|null $tenant */
        $tenant = $user->tenant;

        if (! $tenant) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        return $tenant;
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CartStatsOverview::class,
            PopularProductsChart::class,
            CartEventsChart::class,
            RecentCheckoutsTable::class,
        ];
    }
}
