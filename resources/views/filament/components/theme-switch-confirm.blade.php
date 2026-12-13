@php
    /** @var list<array{tab: string, section: string, reason: string}> $hidden */
    // No theme names here: clients see this too (Branding → Industry and template, card 3.22).
    $byTab = collect($hidden)->groupBy('tab');
@endphp

<div class="yc-theme-switch">
    @if ($byTab->isEmpty())
        <p>Every section shoppers see now stays visible. The app's fonts, layout and some accent colors change; your brand colors stay.</p>
    @else
        <p>
            The new industry hides {{ count($hidden) }} {{ \Illuminate\Support\Str::plural('section', count($hidden)) }}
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
            Nothing is deleted. Switch back to your current industry to show them again.
        </p>
    @endif

    <p class="yc-theme-switch-note yc-theme-switch-images">
        Banners and tiles you uploaded are cropped to your current industry's shapes. After switching,
        upload them again on the Home screen so they fit the new one.
    </p>
</div>
