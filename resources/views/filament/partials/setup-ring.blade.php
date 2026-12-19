{{-- Card 8.2: Setup's sidebar icon, a ring that fills as steps are done ($done of $total). --}}
@php
    $circumference = 2 * M_PI * 9;
    $filled = $total > 0 ? $circumference * $done / $total : 0;
@endphp
<svg class="yc-setup-ring" viewBox="0 0 24 24" role="img" aria-label="{{ $done }} of {{ $total }} setup steps done" data-done="{{ $done }}" data-total="{{ $total }}">
    <circle class="yc-setup-ring-track" cx="12" cy="12" r="9" fill="none" stroke-width="3" />
    <circle class="yc-setup-ring-fill" cx="12" cy="12" r="9" fill="none" stroke-width="3" stroke-linecap="round"
        stroke-dasharray="{{ round($filled, 2) }} {{ round($circumference, 2) }}" transform="rotate(-90 12 12)" />
</svg>
