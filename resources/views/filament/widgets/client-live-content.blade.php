@php
    use App\Filament\Widgets\ClientLiveContent;

    $announcement = $content['announcement'];
    $welcomeUrl = ClientLiveContent::welcomeScreensUrl();
    $announcementUrl = ClientLiveContent::homeScreenUrl($announcement['tab_handle']);
@endphp

<x-filament-widgets::widget class="yc-overview-live">
    <x-filament::section heading="Live in your app" description="What shoppers see now, and what starts soon.">
        <ul class="yc-overview-status" role="list">
            <li class="yc-overview-status-row" data-row="welcome">
                <span class="yc-overview-status-label">Welcome screens</span>
                <x-filament::badge :color="$content['welcome_on'] ? 'success' : 'gray'">
                    {{ $content['welcome_on'] ? 'On' : 'Off' }}
                </x-filament::badge>
                @if ($welcomeUrl)
                    <x-filament::link :href="$welcomeUrl" size="sm" class="yc-overview-status-link">Edit</x-filament::link>
                @endif
            </li>
            <li class="yc-overview-status-row" data-row="announcement">
                <span class="yc-overview-status-label">
                    Announcement bar
                    @if ($announcement['text'])
                        <span class="yc-overview-muted">“{{ $announcement['text'] }}”</span>
                    @endif
                </span>
                @if ($announcement['status'] === 'live')
                    <x-filament::badge color="success">
                        {{ $announcement['ends_at'] ? 'On until '.ClientLiveContent::when($announcement['ends_at'], $timezone) : 'On' }}
                    </x-filament::badge>
                @elseif ($announcement['status'] === 'scheduled')
                    <x-filament::badge color="info">Starts {{ ClientLiveContent::when($announcement['starts_at'], $timezone) }}</x-filament::badge>
                @else
                    <x-filament::badge color="gray">Off</x-filament::badge>
                @endif
                @if ($announcementUrl)
                    <x-filament::link :href="$announcementUrl" size="sm" class="yc-overview-status-link">Edit</x-filament::link>
                @endif
            </li>
        </ul>

        <div class="yc-overview-columns">
            <div data-list="live">
                <h3 class="yc-overview-list-heading">Live now</h3>
                @forelse ($content['live'] as $item)
                    @php($url = ClientLiveContent::homeScreenUrl($item['tab_handle']))
                    <div class="yc-overview-item">
                        <div class="yc-overview-item-main">
                            @if ($url)
                                <a href="{{ $url }}" class="yc-overview-item-name">{{ $item['name'] }}</a>
                            @else
                                <span class="yc-overview-item-name">{{ $item['name'] }}</span>
                            @endif
                            <span class="yc-overview-muted">{{ $item['type'] }} · {{ $item['tab'] }}</span>
                        </div>
                        <span class="yc-overview-item-when">Ends {{ ClientLiveContent::when($item['ends_at'], $timezone) }}</span>
                    </div>
                @empty
                    <p class="yc-overview-empty">Nothing with an end date is showing right now.</p>
                @endforelse
            </div>

            <div data-list="coming_up">
                <h3 class="yc-overview-list-heading">Coming up</h3>
                @forelse ($content['coming_up'] as $item)
                    @php($url = ClientLiveContent::homeScreenUrl($item['tab_handle']))
                    <div class="yc-overview-item">
                        <div class="yc-overview-item-main">
                            @if ($url)
                                <a href="{{ $url }}" class="yc-overview-item-name">{{ $item['name'] }}</a>
                            @else
                                <span class="yc-overview-item-name">{{ $item['name'] }}</span>
                            @endif
                            <span class="yc-overview-muted">{{ $item['type'] }} · {{ $item['tab'] }}</span>
                        </div>
                        <span class="yc-overview-item-when">Starts {{ ClientLiveContent::when($item['starts_at'], $timezone) }}</span>
                    </div>
                @empty
                    <p class="yc-overview-empty">Nothing starts in the next {{ $comingUpDays }} days.</p>
                @endforelse
            </div>
        </div>

        <p class="yc-overview-footnote">Times in {{ $timezoneLabel }}. Change it in Store details.</p>
    </x-filament::section>
</x-filament-widgets::widget>
