{{--
    Card 5.5: a Payments field's name as the form shows it, read from PaymentGatewayType so a
    renamed or removed field breaks the guide's test instead of leaving stale steps.
--}}
@props(['gateway', 'name', 'wallet' => false])
@php
    $type = $gateway instanceof \App\Enums\PaymentGatewayType ? $gateway : \App\Enums\PaymentGatewayType::from($gateway);
    $fields = $wallet ? [...$type->getApplePayFields(), ...$type->getGooglePayFields()] : $type->getFieldDefinitions();

    if (! isset($fields[$name])) {
        throw new \InvalidArgumentException("{$type->getLabel()} has no Payments field \"{$name}\".");
    }
@endphp
<strong class="yc-guide-field">{{ $fields[$name]['label'] }}</strong>
