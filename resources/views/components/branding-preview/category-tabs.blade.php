{{-- The top-level categories as the app's tabs under the Home header (see home-header.blade.php); hidden for one Home screen. --}}
<div class="yc-brand-category-tabs" data-yc-home-tabs{{ $preview['show_tabs'] && $preview['tabs'] !== [] ? '' : ' hidden' }}>
    @foreach ($preview['tabs'] as $tab)
        <span @class(['yc-brand-category-tab', 'yc-brand-category-tab-on' => $loop->first])@if (filled($tab['id'] ?? null)) data-id="{{ $tab['id'] }}"@endif{!! $loop->first ? $part($parts['selected_tab']) : '' !!}>{{ $tab['title'] }}</span>
    @endforeach
</div>
