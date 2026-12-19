{{--
    Card 9.3: "Countries: All · Change" (App\Filament\Forms\Components\CountryPicker), in the Alpine scope of
    .yc-countries ({ open }). Change shows a checkbox per country under it; All countries clears the pick.
    $statePath is the picker's state path (e.g. data.sections.{key}.data.countries).
--}}
<span class="yc-schedule-line yc-countries-line" data-yc-countries-line>
    <span class="yc-schedule-line-text" data-yc-countries-summary>Countries: {{ $summary }}</span>
    <span aria-hidden="true">·</span>
    <button
        type="button"
        class="yc-schedule-line-action"
        data-yc-countries-change
        x-on:click="open = ! open"
        x-bind:aria-expanded="open ? 'true' : 'false'"
        x-text="open ? 'Done' : 'Change'"
    >Change</button>
    @if ($clearable)
        <span aria-hidden="true">·</span>
        <button
            type="button"
            class="yc-schedule-line-action"
            data-yc-countries-clear
            x-on:click="$wire.set(@js($statePath), [])"
        >All countries</button>
    @endif
</span>
