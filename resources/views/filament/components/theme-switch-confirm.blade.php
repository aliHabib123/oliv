@php
    /** @var \App\Models\Theme $theme */
    /** @var \App\Models\Theme|null $current */
    /** @var list<array{tab: string, section: string, reason: string}> $hidden */
    $byTab = collect($hidden)->groupBy('tab');
@endphp

<div class="yc-theme-switch">
    @if ($byTab->isEmpty())
        <p>Every section shoppers see now stays visible with {{ $theme->name }}. The app's colors and fonts change.</p>
    @else
        <p>
            {{ $theme->name }} hides {{ count($hidden) }} {{ \Illuminate\Support\Str::plural('section', count($hidden)) }}
            shoppers see now:
        </p>

        @foreach ($byTab as $tab => $sections)
            <div class="yc-theme-switch-tab">
                <p class="yc-theme-switch-tab-name">{{ $tab }}</p>
                <ul>
                    @foreach ($sections as $item)
                        <li>
                            <span class="yc-theme-switch-section">{{ $item['section'] }}</span>
                            <span class="yc-theme-switch-reason">{{ $item['reason'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach

        <p class="yc-theme-switch-note">
            Nothing is deleted.
            @if ($current)
                Switch back to {{ $current->name }} to show them again.
            @endif
        </p>
    @endif

    <p class="yc-theme-switch-note yc-theme-switch-images">
        Banners and tiles you uploaded are cropped to {{ $current?->name ?? 'your current theme' }}’s shapes. After switching,
        upload them again on the Home screen so they fit {{ $theme->name }}.
    </p>
</div>
