<?php

namespace App\Filament\Resources\PaymentGatewayResource\Pages;

use App\Filament\Concerns\ScopesToClient;
use App\Filament\Resources\PaymentGatewayResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Cache;

class CreatePaymentGateway extends CreateRecord
{
    protected static string $resource = PaymentGatewayResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Never trust a posted tenant_id: a gateway belongs to the signed-in user's client.
        $data['tenant_id'] = ScopesToClient::ownTenantIdOrAbort();

        return $data;
    }

    protected function afterCreate(): void
    {
        Cache::forget("payment_settings:{$this->record->tenant_id}");
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
