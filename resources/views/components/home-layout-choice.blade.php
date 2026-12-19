@props([
    // App\Services\Home\HomeLayoutChoice::options()
    'options',
    // The value shown as chosen ('single' or 'per_category').
    'selected',
    // The radio name the sign-up form posts.
    'name' => 'home_layout_mode',
    // On a Livewire page: the property the answer is bound to (live, so the phone follows it).
    'wireModel' => null,
])
{{--
    Card 8.7: the one question after the top-level categories, two picture cards. Same component on the sign-up
    step (a plain form field) and on Store details (Livewire). Each picture is a small phone: no tabs, or tabs at
    the top. The industry's default carries "Recommended for <industry>". Styling: public/css/phone-frame.css
    (.yc-layout-*), loaded by both the sign-up pages and the portal.
--}}
<fieldset {{ $attributes->class('yc-layout-choice') }} data-yc-home-layout>
    <legend class="yc-layout-choice-question">{{ \App\Services\Home\HomeLayoutChoice::QUESTION }}</legend>
    <div class="yc-layout-choice-cards">
        @foreach ($options as $option)
            <label class="yc-layout-card" data-layout="{{ $option['value'] }}">
                <input
                    type="radio"
                    class="yc-layout-card-input"
                    name="{{ $name }}"
                    value="{{ $option['value'] }}"
                    @if ($wireModel) wire:model.live="{{ $wireModel }}" @endif
                    @checked($option['value'] === $selected)
                >
                <span class="yc-layout-card-picture" aria-hidden="true">
                    <span class="yc-layout-phone">
                        <span class="yc-layout-phone-bar"></span>
                        @if ($option['tabs'])
                            <span class="yc-layout-phone-tabs"><span class="yc-layout-phone-tab-on"></span><span></span><span></span></span>
                        @endif
                        <span class="yc-layout-phone-banner"></span>
                        <span class="yc-layout-phone-row"><span></span><span></span></span>
                        <span class="yc-layout-phone-row"><span></span><span></span></span>
                    </span>
                </span>
                <span class="yc-layout-card-body">
                    <span class="yc-layout-card-title">{{ $option['title'] }}</span>
                    <span class="yc-layout-card-text">{{ $option['text'] }}</span>
                    @if ($option['recommended'])
                        <span class="yc-layout-card-badge" data-yc-recommended>{{ $option['recommended'] }}</span>
                    @endif
                </span>
            </label>
        @endforeach
    </div>
</fieldset>
