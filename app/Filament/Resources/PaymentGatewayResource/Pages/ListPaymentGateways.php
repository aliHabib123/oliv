<?php

namespace App\Filament\Resources\PaymentGatewayResource\Pages;

use App\Filament\Guides\GuideLink;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Schemas\SetupStepNotice;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListPaymentGateways extends ListRecords
{
    protected static string $resource = PaymentGatewayResource::class;

    /** Card 10.12: closed after submitting (or reopened by YottoCode): said above the list. */
    public function getSubheading(): string|Htmlable|null
    {
        return SetupStepNotice::html(auth()->user()?->tenant, 'payments');
    }

    protected function getHeaderActions(): array
    {
        return [
            GuideLink::allGuidesAction('payments'),
            Actions\CreateAction::make(),
        ];
    }
}
