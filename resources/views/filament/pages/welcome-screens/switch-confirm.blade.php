{{-- Confirm modal of a layout switch on the Welcome screens page: what can't move to the new layout. --}}
<div class="yc-theme-switch">
    <p>Your images and text move to the new layout where they fit. These don’t fit and will be removed when you save:</p>

    <ul>
        @foreach ($dropped as $item)
            <li class="yc-theme-switch-section">{{ $item }}</li>
        @endforeach
    </ul>

    <p class="yc-theme-switch-note">Shoppers keep seeing your published welcome screens until you publish. Until you save, reloading the page brings back your last saved version.</p>
</div>
