{{-- Card 10.10: the latest changes to the Setup rules, newest first (setup_step_rule_changes). --}}
<section class="yc-setup-rules-part" aria-labelledby="yc-setup-rules-history">
    <div class="yc-setup-part-head">
        <h2 class="yc-setup-part-heading" id="yc-setup-rules-history">Recent changes</h2>
    </div>

    @if ($changes === [])
        <p class="yc-setup-part-note">No changes yet. Every step is required.</p>
    @else
        <ul class="yc-setup-rules-list" role="list">
            @foreach ($changes as $change)
                <li class="yc-setup-rules-history-row" data-setup-rule-change>
                    <span class="yc-setup-rules-row-title">{{ $change['step'] }}</span>
                    <span class="yc-setup-rules-history-move">{{ $change['from'] }} → {{ $change['to'] }}</span>
                    <span class="yc-setup-rules-row-why">{{ $change['who'] }}, {{ $change['when'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</section>
