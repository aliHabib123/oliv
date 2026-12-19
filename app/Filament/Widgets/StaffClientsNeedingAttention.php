<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Overview\StaffOverview;
use Filament\Widgets\Widget;

/**
 * Staff Overview "Clients needing attention" (card 3.3): each client with its reasons and a
 * link to the client. Reasons are defined in StaffOverview::needingAttention().
 */
class StaffClientsNeedingAttention extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 3;

    protected string $view = 'filament.widgets.staff-clients-needing-attention';

    public static function canView(): bool
    {
        return OverviewAccess::isStaff();
    }

    public static function clientUrl(int $id): string
    {
        return TenantResource::getUrl('edit', ['record' => $id]);
    }

    /** Problems in red, to-dos in amber; a submitted app (card 10.3) is news, in blue. */
    public static function reasonColor(string $key): string
    {
        return match ($key) {
            'orders', 'checkout', 'past_due', 'shopify', 'rejected' => 'danger',
            'submitted' => 'info',
            default => 'warning',
        };
    }

    protected function getViewData(): array
    {
        return ['clients' => app(StaffOverview::class)->needingAttention()];
    }
}
