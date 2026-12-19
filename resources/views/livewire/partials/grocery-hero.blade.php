{{--
    Card 8.16: Grocery's hero (yottocode-app grocery_hero_section.dart), included by preview-section with its $data
    and $colorPart. "full": the first slide inside the gutter (medium radius) with pill dots over the bottom of the
    picture; "peek": slides from the gutter with the next one showing at the end, no dots. Slide text sits at the
    bottom start over a scrim from the start edge: badge (caption 800, secondary), title (headline, on primary),
    subtitle (label 400) and the call to action as Grocery's small yellow pill. Styles: public/css/phone-frame.css
    (.yc-grocery-hero*).
--}}
@php($peek = $data['style'] === 'peek')
@php($slides = $peek ? array_slice($data['slides'], 0, 2) : array_slice($data['slides'], 0, 1))
@php($dots = ! $peek && count($data['slides']) > 1)

<div @class(['yc-grocery-hero', 'yc-grocery-hero-peek' => $peek, 'yc-app-pad' => ! $peek]) data-style="{{ $data['style'] }}">
    @foreach ($slides as $slide)
        <div @class(['yc-grocery-hero-slide', 'yc-app-ratio-hero', 'yc-grocery-hero-dotted' => $dots])>
            @if ($slide['image'])
                <img src="{{ $slide['image'] }}" alt="" loading="lazy">
            @endif

            @if ($slide['badge'] || $slide['title'] || $slide['subtitle'] || $slide['cta'])
                <div class="yc-grocery-hero-text">
                    @if ($slide['badge'])
                        <span class="yc-grocery-hero-badge"{!! $colorPart('secondary') !!}>{{ $slide['badge'] }}</span>
                    @endif
                    @if ($slide['title'])
                        <h3 class="yc-grocery-hero-title">{{ $slide['title'] }}</h3>
                    @endif
                    @if ($slide['subtitle'])
                        <p class="yc-grocery-hero-subtitle">{{ $slide['subtitle'] }}</p>
                    @endif
                    @if ($slide['cta'])
                        <span class="yc-grocery-button yc-grocery-button-xs yc-grocery-button-tertiary"{!! $colorPart('secondary') !!}>{{ $slide['cta'] }}</span>
                    @endif
                </div>
            @endif

            @if ($dots && $loop->first)
                <span class="yc-grocery-hero-dots" aria-label="{{ count($data['slides']) }} slides">
                    @foreach ($data['slides'] as $dot)
                        <span @class(['yc-grocery-hero-dot', 'yc-grocery-hero-dot-on' => $loop->first])></span>
                    @endforeach
                </span>
            @endif
        </div>
    @endforeach
</div>
