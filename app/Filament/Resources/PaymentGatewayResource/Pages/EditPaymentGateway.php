<?php

namespace App\Filament\Resources\PaymentGatewayResource\Pages;

use App\Filament\Resources\PaymentGatewayResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Cache;

class EditPaymentGateway extends EditRecord
{
    protected static string $resource = PaymentGatewayResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PaymentGatewayResource::testConnectionAction(),
            PaymentGatewayResource::testPaymentAction(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /** Card 6.4: users who may not see the secret keys never get them in the page state. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return PaymentGatewayResource::maySeeSecrets($this->getRecord())
            ? $data
            : PaymentGatewayResource::withoutSecrets($data, $this->getRecord()->gateway_type);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PaymentGatewayResource::keepStoredSecrets($this->getRecord(), $data);
    }

    protected function afterSave(): void
    {
        // Clear payment settings cache when gateway config changes
        $tenantId = $this->record->tenant_id;
        Cache::forget("payment_settings:{$tenantId}");
    }
}
