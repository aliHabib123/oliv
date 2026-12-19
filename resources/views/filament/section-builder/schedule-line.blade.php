{{--
    Card 8.17: a section's schedule as one line inside the section (HomeSectionBlocks::scheduleLine()), in the
    Alpine scope of .yc-schedule ({ open }). Change shows the two date-time fields under it; Show always clears both
    times (saved and published as usual). $statePath is the schedule's state path (data.sections.{key}.data.schedule).
--}}
<span class="yc-schedule-line" data-yc-schedule-line>
    <span class="yc-schedule-line-text" data-yc-schedule-when>Shown: {{ $when }}</span>
    <span aria-hidden="true">·</span>
    <button
        type="button"
        class="yc-schedule-line-action"
        data-yc-schedule-change
        x-on:click="open = ! open"
        x-bind:aria-expanded="open ? 'true' : 'false'"
        x-text="open ? 'Done' : 'Change'"
    >Change</button>
    @if ($scheduled)
        <span aria-hidden="true">·</span>
        <button
            type="button"
            class="yc-schedule-line-action"
            data-yc-schedule-clear
            x-on:click="$wire.set(@js($statePath.'.starts_at'), null, false); $wire.set(@js($statePath.'.ends_at'), null)"
        >Show always</button>
    @endif
</span>
