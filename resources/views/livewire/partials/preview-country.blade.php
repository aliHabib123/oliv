{{--
    Card 9.3: the phone previews' country switch (App\Livewire\Concerns\PreviewsCountry), next to the language
    shown. "Every country" shows everything; a country shows what shoppers there get. Nothing for a client with
    one country.
--}}
@if (count($countries) > 1)
    <label class="yc-preview-country" data-yc-preview-country>
        <span class="yc-sr-only">Preview country</span>
        <select wire:model.live="country" class="yc-preview-country-select" aria-label="Preview country">
            <option value="">Every country</option>
            @foreach ($countries as $option)
                <option value="{{ $option['code'] }}" wire:key="preview-country-{{ $option['code'] }}">{{ $option['label'] }}</option>
            @endforeach
        </select>
    </label>
@endif
