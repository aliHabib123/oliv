<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Filament\Resources\TenantResource;
use Filament\Resources\Pages\EditRecord;

class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;

    /** Fields only staff may change; the form hides them from everyone else. */
    public const STAFF_ONLY_FIELDS = [
        'status',
        'shopify_storefront_token',
        'shopify_admin_token',
        'shopify_client_secret',
    ];

    /** What a client's own users may see of their record; nothing else reaches the browser. */
    public const CLIENT_VISIBLE_FIELDS = [
        'name',
        'app_key',
        'shopify_shop_domain',
        'shopify_client_id',
        'home_layout',
    ];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // EditRecord fills the Livewire state with every attribute of the record, hidden fields
        // included, so tokens would sit in the page snapshot. Clients get an allowlist instead.
        if (! TenantResource::isStaff()) {
            $data = array_intersect_key($data, array_flip(self::CLIENT_VISIBLE_FIELDS));
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Defence in depth: never trust posted state for staff-only fields.
        if (! TenantResource::isStaff()) {
            $data = array_diff_key($data, array_flip(self::STAFF_ONLY_FIELDS));
        }

        return $data;
    }
}
