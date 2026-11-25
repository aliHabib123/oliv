<?php

namespace App\Filament\Resources\CardBrandResource\Pages;

use App\Filament\Concerns\ScopesToClient;
use App\Filament\Resources\CardBrandResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCardBrand extends CreateRecord
{
    protected static string $resource = CardBrandResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Never trust a posted tenant_id: a card brand belongs to the signed-in user's client.
        $data['tenant_id'] = ScopesToClient::ownTenantIdOrAbort();

        // Set name from card brand options based on slug
        $options = CardBrandResource::getCardBrandOptions();
        $data['name'] = $options[$data['slug']] ?? $data['slug'];

        return $data;
    }
}
