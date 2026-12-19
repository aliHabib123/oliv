{{-- Cards 5.3 and 10.4: App\Notifications\AppStatusChanged. Rendered in the client's language; Arabic reads right to left.
     Keep each HTML block free of blank lines: the mail layout parses the body as Markdown.
     Card 6.2: the outro names the support address (config yottocode.support_email) as a mailto link; the words are escaped first. --}}
@php($align = $direction === 'rtl' ? 'right' : 'left')
<x-mail::message>
<div dir="{{ $direction }}" lang="{{ $locale }}" style="text-align: {{ $align }};">
<p>{{ __('app_status.email.greeting', ['name' => $name], $locale) }}</p>
@if ($platform)
<p>{{ __('app_status.email.intro_platform', ['client' => $clientName, 'platform' => $platform->label($locale), 'status' => $statusLabel], $locale) }}</p>
@else
<p>{{ __('app_status.email.intro', ['client' => $clientName, 'status' => $statusLabel], $locale) }}</p>
@endif
<p>{{ $status->description($locale) }}</p>
@if ($reason)
<p><strong>{{ __($status === \App\Enums\AppStatus::Rejected ? 'app_status.email.rejected_heading' : 'app_status.email.reason_heading', [], $locale) }}</strong><br>{!! nl2br(e($reason)) !!}</p>
@endif
@if ($note)
<p><strong>{{ __('app_status.email.note_heading', [], $locale) }}</strong><br>{!! nl2br(e($note)) !!}</p>
@endif
@if ($testLink)
<p>{!! str_replace(':link', '<a href="'.e($testLink).'">'.e($testLink).'</a>', e(__('app_status.email.test_link', [], $locale))) !!}<br>{{ __('app_status.email.test_next', [], $locale) }}</p>
@endif
</div>

<x-mail::button :url="$url">
{{ __('app_status.email.button', [], $locale) }}
</x-mail::button>

<div dir="{{ $direction }}" lang="{{ $locale }}" style="text-align: {{ $align }};">
<p>{!! str_replace(':email', '<a href="mailto:'.e($supportEmail).'">'.e($supportEmail).'</a>', e(__('app_status.email.outro', [], $locale))) !!}</p>
<p>{{ __('app_status.email.signoff', [], $locale) }}</p>
</div>
</x-mail::message>
