{{-- Card 8.10: the client's in-app messages, newest first, with what shoppers see of each now. --}}
<section class="yc-push-history" aria-labelledby="yc-inapp-list-heading">
    <h2 id="yc-inapp-list-heading" class="yc-push-history-heading">Your messages</h2>

    @if ($messages === [])
        <p class="yc-push-history-empty">Messages you save show here.</p>
    @else
        <ul class="yc-push-history-list">
            @foreach ($messages as $message)
                <li @class(['yc-push-history-item', 'yc-inapp-item-editing' => $message['editing']]) wire:key="inapp-message-{{ $message['id'] }}">
                    <div class="yc-push-history-top">
                        <strong class="yc-push-history-title" dir="auto">{{ $message['title'] }}</strong>
                        <span @class(['yc-push-status', 'yc-push-status-'.match ($message['state']) { 'showing' => 'sent', 'scheduled' => 'scheduled', default => 'off' }])>{{ $message['state_label'] }}</span>
                    </div>
                    <p class="yc-push-history-meta">{{ $message['type'] }} · <bdi>{{ $message['audience'] }}</bdi> · {{ $message['dates'] }}</p>
                    <div class="yc-inapp-item-actions">
                        @if ($message['editing'])
                            <span class="yc-push-history-meta">Editing</span>
                        @else
                            <button type="button" class="yc-inapp-item-edit" wire:click="edit({{ $message['id'] }})">Edit</button>
                        @endif
                        <button type="button" class="yc-push-history-cancel" wire:click="delete({{ $message['id'] }})" wire:confirm="Delete this message? Shoppers stop seeing it.">Delete</button>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
