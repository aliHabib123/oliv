{{--
    Card 10.6: a client's message thread (App\Filament\Concerns\ShowsMessages), polled for new
    messages. Text is escaped and keeps its line breaks; attachments open through the authorized
    route only. $answerable: the client may answer open requests here; $staff: staff may close them.
--}}
@php($answerable ??= false)
@php($staff ??= false)
<div class="yc-messages" wire:poll.15s>
    @if ($requests->isNotEmpty())
        <section class="yc-messages-requests" aria-labelledby="yc-messages-requests-heading">
            <h2 class="yc-messages-requests-heading" id="yc-messages-requests-heading">
                {{ $staff ? 'Open requests' : 'YottoCode needs from you' }}
            </h2>
            <ul role="list">
                @foreach ($requests as $request)
                    <li class="yc-messages-request" data-request="{{ $request->id }}">
                        <div class="yc-messages-request-text">
                            <x-filament::badge :color="$request->kind === 'file' ? 'info' : 'warning'" size="sm">
                                {{ $request->kind === 'file' ? 'File needed' : 'Answer needed' }}
                            </x-filament::badge>
                            <p>{{ $request->question }}</p>
                        </div>
                        @if ($answerable)
                            {{ ($this->answerRequestAction)(['request' => $request->id]) }}
                        @elseif ($staff)
                            {{ ($this->cancelRequestAction)(['request' => $request->id]) }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <ol class="yc-messages-list" role="log" aria-live="polite" aria-label="Messages">
        @forelse ($messages as $message)
            <li class="yc-message" data-mine="{{ $message['mine'] ? 'true' : 'false' }}" data-from="{{ $message['fromStaff'] ? 'staff' : 'client' }}">
                <p class="yc-message-head">
                    <span class="yc-message-author">{{ $message['author'] }}</span>
                    <span class="yc-overview-muted">{{ $message['date'] }}</span>
                    @if ($message['request'])
                        <x-filament::badge size="sm" :color="$message['request']['asks'] ? 'warning' : 'success'">
                            {{ $message['request']['asks'] ? 'Request' : 'Answer' }}
                        </x-filament::badge>
                    @endif
                </p>
                @if ($message['body'] !== null)
                    <p class="yc-message-body">{{ $message['body'] }}</p>
                @endif
                @if ($message['attachments'] !== [])
                    <ul class="yc-message-files" role="list">
                        @foreach ($message['attachments'] as $file)
                            <li>
                                @if ($file['image'])
                                    <a href="{{ $file['url'] }}" target="_blank" rel="noopener" class="yc-message-image">
                                        <img src="{{ $file['url'] }}" alt="{{ $file['name'] }}" loading="lazy">
                                        <span class="sr-only">(opens in a new tab)</span>
                                    </a>
                                @else
                                    <x-filament::link :href="$file['url']" icon="heroicon-o-document-arrow-down" size="sm">
                                        {{ $file['name'] }} ({{ $file['size'] }})
                                    </x-filament::link>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </li>
        @empty
            <li class="yc-overview-muted">No messages yet. {{ $staff ? 'Write to the client below.' : 'Write to us below: questions, files, anything about your app.' }}</li>
        @endforelse
    </ol>

    <form wire:submit="send" class="yc-messages-composer">
        {{ $this->form }}
        <div>
            <x-filament::button type="submit" icon="heroicon-m-paper-airplane">Send</x-filament::button>
        </div>
    </form>
</div>
