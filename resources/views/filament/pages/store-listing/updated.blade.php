{{-- Card 10.9: when the store listing was last saved, and by whom. --}}
<p class="yc-store-listing-updated" data-store-listing-updated>
    @if ($updated)
        Last updated {{ $updated['at'] }}@if ($updated['by']) by {{ $updated['by'] }}@endif.
    @else
        Not filled in yet. We've started it from your app name and store details.
    @endif
</p>
