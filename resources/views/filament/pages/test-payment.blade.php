@php
    $run = $this->getTestRun();
    $provider = $run->type()->getLabel();
    $pageUrl = $this->getPaymentPageUrl();
    $finished = $run->isFinished();
    $steps = [
        [
            'label' => 'Payment page made',
            'state' => match ($run->status) {
                'create_failed' => ['danger', 'Failed'],
                'creating' => ['gray', 'Waiting'],
                default => ['success', 'Done'],
            },
            'detail' => $run->status === 'create_failed' ? $run->status_message : "{$run->currency} {$run->amount} on the {$provider} sandbox. No order is placed.",
        ],
        [
            'label' => 'Payment result',
            'state' => match ($run->status) {
                'paid' => ['success', 'Paid'],
                'declined' => ['danger', 'Declined'],
                default => ['gray', 'Waiting'],
            },
            'detail' => $run->status_message && $run->status !== 'create_failed'
                ? $run->status_message
                : ($run->returned_at ? "Back from the payment page {$run->returned_at->diffForHumans()}; status checked with {$provider}." : 'Pay on the payment page with the provider\'s test card or test account.'),
        ],
        $run->expectsWebhook()
            ? [
                'label' => 'Webhook from '.$provider,
                'state' => match ($run->webhook_status) {
                    'verified' => ['success', 'Received'],
                    'rejected' => ['danger', 'Signature did not match'],
                    default => ['gray', 'Waiting'],
                },
                'detail' => match ($run->webhook_status) {
                    'verified' => "Received and checked {$run->webhook_received_at->diffForHumans()}".($run->webhook_event ? " ({$run->webhook_event})." : '.'),
                    'rejected' => 'A webhook came in but its signature did not match the saved keys. Check the webhook secret saved for this provider.',
                    default => "{$provider} usually sends it within a minute of paying. If it never comes, check the webhook address in your {$provider} account.",
                },
            ]
            : [
                'label' => 'Confirmation',
                'state' => $run->hasResult() ? ['success', 'Confirmed'] : ['gray', 'Waiting'],
                'detail' => 'Amazon Payment Services sends no webhook to YottoCode; the result is confirmed with a status check.',
            ],
    ];
@endphp

<x-filament-panels::page>
    <div class="yc-test-payment" @unless ($finished) wire:poll.4s @endunless>
        <x-filament::section>
            <x-slot name="heading">{{ $provider }} test payment</x-slot>
            <x-slot name="description">A small payment in the sandbox, to check the keys, the payment page and the webhook. It never creates an order and is not counted in sales.</x-slot>

            <ol class="yc-test-payment__steps">
                @foreach ($steps as $step)
                    <li class="yc-test-payment__step">
                        <div class="yc-test-payment__step-head">
                            <span class="yc-test-payment__step-label">{{ $step['label'] }}</span>
                            <x-filament::badge :color="$step['state'][0]">{{ $step['state'][1] }}</x-filament::badge>
                        </div>
                        <p class="yc-test-payment__detail">{{ $step['detail'] }}</p>
                    </li>
                @endforeach
            </ol>

            <div class="yc-test-payment__actions">
                @if ($pageUrl)
                    <x-filament::button tag="a" :href="$pageUrl" target="_blank" rel="noopener" icon="heroicon-o-arrow-top-right-on-square">
                        Open payment page
                    </x-filament::button>
                @endif
                @if ($run->status !== 'create_failed')
                    <x-filament::button color="gray" wire:click="checkNow" icon="heroicon-o-arrow-path">
                        Check now
                    </x-filament::button>
                @endif
            </div>

            <p class="yc-test-payment__detail">
                {{ $finished ? 'This test is finished.' : 'This page refreshes by itself.' }}
            </p>
        </x-filament::section>
    </div>
</x-filament-panels::page>
