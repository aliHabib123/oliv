{{-- The sign-up step indicator. $current is the index of the open step; earlier steps show as done. $compact (in a step's form column): only the open step is named on screen. --}}
@php
    $steps = ['Connect store', 'Template', 'Branding', 'Top-level categories', 'Store info', 'Finish'];
    $compact ??= false;
@endphp
<div @class(['flex items-center justify-center gap-2 text-xs font-medium text-gray-500', 'mb-8' => ! $compact]) data-wizard-steps>
    @foreach ($steps as $i => $label)
        <div class="flex items-center gap-2" @if ($i === $current) aria-current="step" @endif>
            <span class="flex items-center justify-center h-6 w-6 rounded-full text-[11px] font-semibold
                {{ $i <= $current ? 'text-white' : 'bg-gray-200 text-gray-500' }}"
                @if($i <= $current) style="background-color: {{ $i < $current ? '#10b981' : 'var(--yc-blue-strong)' }};" @endif>
                @if($i < $current)
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                @else
                    {{ $i + 1 }}
                @endif
            </span>
            {{-- Below 640px only the numbers show; screen readers always hear every name. --}}
            <span @class(['text-gray-900' => $i === $current, 'sr-only', 'sm:not-sr-only' => ! $compact || $i === $current])>{{ $label }}</span>
        </div>
        @if (! $loop->last)
            <span class="w-6 h-px bg-gray-200"></span>
        @endif
    @endforeach
</div>
