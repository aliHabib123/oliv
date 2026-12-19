{{--
    Card 8.10: the client's latest pushes. "Sent" is what we know: the devices Firebase accepted the
    push for. Firebase doesn't report back per push when a phone shows or opens it; its own reports
    (Firebase console > Messaging) count deliveries on Android and opens, a day or so later, under
    each send's label. So no delivered or opened numbers are shown here.
--}}
<section class="yc-push-history" aria-labelledby="yc-push-history-heading">
    <h2 id="yc-push-history-heading" class="yc-push-history-heading">Sent and scheduled</h2>

    @if ($sends === [])
        <p class="yc-push-history-empty">Notifications you send or schedule show here.</p>
    @else
        <p class="yc-push-history-note">
            <strong>Sent</strong> is the number of devices Firebase accepted the notification for.
            Firebase reports deliveries (Android only) and opens in your Firebase console under Messaging, about a day later; look for the label shown on each notification.
        </p>

        <ul class="yc-push-history-list">
            @foreach ($sends as $send)
                <li class="yc-push-history-item" wire:key="push-send-{{ $send['id'] }}">
                    <div class="yc-push-history-top">
                        <strong class="yc-push-history-title" dir="auto">{{ $send['title'] }}</strong>
                        <span @class(['yc-push-status', 'yc-push-status-'.$send['status']])>{{ $send['status_label'] }}</span>
                    </div>
                    <p class="yc-push-history-message" dir="auto">{{ $send['message'] }}</p>
                    <p class="yc-push-history-meta">
                        <bdi>{{ $send['audience'] }}</bdi> · {{ $send['when'] }}
                    </p>
                    <p class="yc-push-history-meta">
                        @if ($send['sent'] === null)
                            About {{ $send['devices'] }} {{ \Illuminate\Support\Str::plural('device', $send['devices']) }} now
                        @else
                            Sent: {{ $send['sent'] }} of {{ $send['devices'] }} {{ \Illuminate\Support\Str::plural('device', $send['devices']) }}
                            · Delivered and opened: in Firebase, label <code>{{ $send['label'] }}</code>
                        @endif
                    </p>
                    @if ($send['status'] === \App\Models\PushSend::STATUS_SCHEDULED)
                        <button type="button" class="yc-push-history-cancel" wire:click="cancelScheduled({{ $send['id'] }})" wire:confirm="Cancel this scheduled notification? It won't be sent.">Cancel</button>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
