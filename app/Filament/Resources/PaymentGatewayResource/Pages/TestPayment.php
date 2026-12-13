<?php

namespace App\Filament\Resources\PaymentGatewayResource\Pages;

use App\Filament\Resources\PaymentGatewayResource;
use App\Models\PaymentTestRun;
use App\Services\Payment\PaymentTestRunner;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

/**
 * Card 5.2: one staff test payment on a sandbox gateway. Links to the provider's hosted page and
 * shows, refreshing every few seconds, whether the payment and its webhook came back.
 */
class TestPayment extends Page
{
    use InteractsWithRecord;

    protected static string $resource = PaymentGatewayResource::class;

    protected string $view = 'filament.pages.test-payment';

    protected static ?string $title = 'Test payment';

    public string $run;

    public function mount(int|string $record, string $run): void
    {
        $this->record = $this->resolveRecord($record);

        abort_unless(auth()->user()?->can('update', $this->record), 403);
        abort_unless(PaymentTestRun::where('uuid', $run)->where('payment_gateway_id', $this->record->getKey())->exists(), 404);

        $this->run = $run;
    }

    public function getTestRun(): PaymentTestRun
    {
        return PaymentTestRun::where('uuid', $this->run)->where('payment_gateway_id', $this->record->getKey())->firstOrFail();
    }

    /** Asks the provider now, for when the browser did not come back (tab closed, return blocked). */
    public function checkNow(): void
    {
        abort_unless(auth()->user()?->can('update', $this->record), 403);

        app(PaymentTestRunner::class)->check($this->getTestRun());
    }

    public function getPaymentPageUrl(): ?string
    {
        $run = $this->getTestRun();

        if ($run->status !== PaymentTestRun::STATUS_WAITING) {
            return null;
        }

        return $run->payment_url ?? ($run->psp_reference === null && ! $run->expectsWebhook() ? route('payments.test-run.open', ['run' => $run]) : null);
    }

    public function getBreadcrumbs(): array
    {
        return [
            PaymentGatewayResource::getUrl('index') => 'Payments',
            'Test payment',
        ];
    }
}
