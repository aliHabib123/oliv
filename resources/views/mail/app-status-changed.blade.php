{{-- Card 5.3: App\Notifications\AppStatusChanged. Rendered in the client's language; Arabic reads right to left.
     Keep each HTML block free of blank lines: the mail layout parses the body as Markdown. --}}
@php($align = $direction === 'rtl' ? 'right' : 'left')
<x-mail::message>
<div dir="{{ $direction }}" lang="{{ $locale }}" style="text-align: {{ $align }};">
<p>{{ __('app_status.email.greeting', ['name' => $name], $locale) }}</p>
<p>{{ __('app_status.email.intro', ['client' => $clientName, 'status' => $status->label($locale)], $locale) }}</p>
<p>{{ $status->description($locale) }}</p>
@if ($reason)
<p><strong>{{ __('app_status.email.reason_heading', [], $locale) }}</strong><br>{!! nl2br(e($reason)) !!}</p>
@endif
</div>

<x-mail::button :url="$url">
{{ __('app_status.email.button', [], $locale) }}
</x-mail::button>

<div dir="{{ $direction }}" lang="{{ $locale }}" style="text-align: {{ $align }};">
<p>{{ __('app_status.email.outro', [], $locale) }}</p>
<p>{{ __('app_status.email.signoff', [], $locale) }}</p>
</div>
</x-mail::message>
