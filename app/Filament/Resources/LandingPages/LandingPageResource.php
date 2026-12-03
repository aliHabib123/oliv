<?php

namespace App\Filament\Resources\LandingPages;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Filament\Resources\LandingPages\Pages\ListLandingPages;
use App\Filament\Resources\LandingPages\Tables\LandingPagesTable;
use App\Models\LandingPage;
use App\Models\Tenant;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Landing pages (card 3.21): a client's event pages (back to school, a sale), listed with their
 * status and edited in EditLandingPage. Client sidebar only, under Storefront after Home screen
 * and Welcome screens; staff opening it are sent to Clients, like the Home screen.
 *
 * Every query is the signed-in client's own pages, so another client's page is a 404.
 */
class LandingPageResource extends Resource
{
    protected static ?string $model = LandingPage::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::STOREFRONT;

    protected static ?string $navigationLabel = 'Landing pages';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'landing page';

    protected static ?string $pluralModelLabel = 'landing pages';

    protected static ?string $slug = 'landing-pages';

    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    /** Owners and admins of a client, as for the Home screen (staff are redirected on mount). */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public static function isStaff(): bool
    {
        return NavigationGroups::isStaff();
    }

    /**
     * The signed-in client; null for staff and accounts without a client.
     */
    public static function tenant(): ?Tenant
    {
        $user = auth()->user();

        if (! $user || $user->hasRole('super_admin') || $user->tenant_id === null) {
            return null;
        }

        return Tenant::find($user->tenant_id);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();
        $query = parent::getEloquentQuery();

        if (! $user || $user->hasRole('super_admin') || $user->tenant_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('tenant_id', $user->tenant_id);
    }

    public static function table(Table $table): Table
    {
        return LandingPagesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLandingPages::route('/'),
            'edit' => EditLandingPage::route('/{record}/edit'),
        ];
    }
}
