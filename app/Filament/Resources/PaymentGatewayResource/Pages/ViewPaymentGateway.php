<?php

namespace App\Filament\Resources\PaymentGatewayResource\Pages;

use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Schemas\SetupStepNotice;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Card 10.12: a payment provider, read-only, while the client's Payments step is closed (sent to
 * YottoCode; PaymentGatewayPolicy). Secret keys stay out of the page as on Edit (card 6.4).
 */
class ViewPaymentGateway extends ViewRecord
{
    protected static string $resource = PaymentGatewayResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return SetupStepNotice::html(auth()->user()?->tenant, 'payments');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return PaymentGatewayResource::maySeeSecrets($this->getRecord())
            ? $data
            : PaymentGatewayResource::withoutSecrets($data, $this->getRecord()->gateway_type);
    }

    public function getBreadcrumbs(): array
    {
        return [
            PaymentGatewayResource::getUrl('index') => 'Payments',
            $this->getRecord()->display_name ?: 'Payment provider',
        ];
    }
}
