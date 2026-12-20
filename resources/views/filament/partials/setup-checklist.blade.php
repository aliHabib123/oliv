{{--
    Card 8.2: the client's Setup list (SetupChecklist), one numbered list in two parts. The Setup page
    shows it with a button per step ($interactive); the staff Client form shows it read-only.
--}}
@php
    $interactive ??= false;
    $parts = [
        ['heading' => 'Get your app ready', 'note' => 'Done in order. Each step opens when the one before it is done.', 'steps' => array_values(array_filter($steps, fn ($step) => $step['critical']))],
        ['heading' => 'Before we publish', 'note' => 'Any order, once the steps above are done.'.(collect($steps)->contains('optional', true) ? ' Steps marked Optional aren\'t needed to submit your app.' : ''), 'steps' => array_values(array_filter($steps, fn ($step) => ! $step['critical']))],
    ];
@endphp

<div class="yc-setup" data-interactive="{{ $interactive ? 'true' : 'false' }}">
    @foreach ($parts as $part)
        @continue ($part['steps'] === [])
        <section class="yc-setup-part" aria-labelledby="yc-setup-part-{{ $loop->index }}">
            <div class="yc-setup-part-head">
                <h2 class="yc-setup-part-heading" id="yc-setup-part-{{ $loop->index }}">{{ $part['heading'] }}</h2>
                <p class="yc-setup-part-note">{{ $part['note'] }}</p>
            </div>

            <ol class="yc-setup-steps" role="list" start="{{ $part['steps'][0]['number'] }}">
                @foreach ($part['steps'] as $step)
                    @php
                        $state = $step['locked'] ? 'locked' : $step['status']->value;
                        // Card 10.12: sent to YottoCode (closed) or reopened by YottoCode.
                        $access = $step['access'] ?? null;
                        $editing = $access?->closed() ? 'closed' : ($access?->reopened() ? 'reopened' : null);
                    @endphp
                    <li class="yc-setup-step" data-step="{{ $step['key'] }}" data-state="{{ $state }}"@if ($step['current']) data-current="true" aria-current="step"@endif{!! ($step['optional'] ?? false) ? ' data-optional="true"' : '' !!}{!! $editing ? ' data-editing="'.$editing.'"' : '' !!}>
                        <span class="yc-setup-step-marker" aria-hidden="true">
                            @if ($step['status'] === \App\Services\Setup\SetupStatus::Done)
                                <x-filament::icon icon="heroicon-m-check" class="yc-setup-step-marker-icon" />
                            @elseif ($step['locked'])
                                <x-filament::icon icon="heroicon-m-lock-closed" class="yc-setup-step-marker-icon" />
                            @else
                                {{ $step['number'] }}
                            @endif
                        </span>

                        <div class="yc-setup-step-body">
                            <div class="yc-setup-step-head">
                                <h3 class="yc-setup-step-title">
                                    <span class="sr-only">Step {{ $step['number'] }}:</span>
                                    {{ $step['title'] }}
                                </h3>
                                @if ($step['locked'])
                                    <x-filament::badge color="gray" icon="heroicon-m-lock-closed" class="yc-setup-step-status">Locked</x-filament::badge>
                                @elseif ($editing === 'closed')
                                    <x-filament::badge color="gray" icon="heroicon-m-lock-closed" class="yc-setup-step-status">{{ $access->label() }}</x-filament::badge>
                                @else
                                    <x-filament::badge :color="$step['status']->color()" class="yc-setup-step-status">{{ $step['status']->label() }}</x-filament::badge>
                                @endif
                                @if ($editing === 'reopened')
                                    <x-filament::badge color="warning" icon="heroicon-m-lock-open" class="yc-setup-step-reopened">{{ $access->label() }}</x-filament::badge>
                                @endif
                                @if ($step['optional'] ?? false)
                                    {{-- Card 10.10: staff made this step optional for now; it keeps its button. --}}
                                    <x-filament::badge color="gray" class="yc-setup-step-optional">Optional</x-filament::badge>
                                @endif
                                @if ($step['current'])
                                    <span class="yc-setup-step-next">Next step</span>
                                @endif
                            </div>

                            <p class="yc-setup-step-what">{{ $step['what'] }}</p>
                            <p class="yc-setup-step-why"><span class="yc-setup-step-why-label">Why:</span> {{ $step['why'] }}</p>
                            <p class="yc-setup-step-time">
                                <x-filament::icon icon="heroicon-m-clock" class="yc-setup-step-time-icon" />
                                About {{ $step['minutes'] }} min
                            </p>

                            @if (($step['optional'] ?? false) && $step['status'] !== \App\Services\Setup\SetupStatus::Done)
                                <p class="yc-setup-step-optional-note">Not needed to submit your app. You can still do it now or later.</p>
                            @endif

                            @if ($editing === 'reopened')
                                <p class="yc-setup-step-reopened-note">{{ $access->message() }}</p>
                            @endif

                            @if ($step['locked'])
                                <p class="yc-setup-step-missing">{{ $step['critical'] ? 'Opens when the steps before it are done.' : 'Opens when the first '.count(\App\Services\Setup\SetupChecklist::CRITICAL).' steps are done.' }}</p>
                            @elseif (in_array($step['status'], [\App\Services\Setup\SetupStatus::NeedsAttention, \App\Services\Setup\SetupStatus::Waiting, \App\Services\Setup\SetupStatus::NeedsFirebase], true) && $step['missing'])
                                {{-- A step to do is explained above; one that needs attention says what is left, one waiting for us says so. --}}
                                <p class="yc-setup-step-missing">{{ $step['missing'] }}</p>
                            @endif

                            @if ($step['stores'] ?? null)
                                {{-- Card 10.2: each store account has its own status, our note when we sent it back, and its button. --}}
                                <ul class="yc-setup-stores" role="list">
                                    @foreach ($step['stores'] as $store)
                                        <li class="yc-setup-store" data-store="{{ $store['key'] }}" data-state="{{ $store['status']->value }}">
                                            <div class="yc-setup-store-head">
                                                <span class="yc-setup-store-name">{{ $store['name'] }}</span>
                                                <x-filament::badge :color="$store['status']->color()" size="sm">{{ $store['label'] }}</x-filament::badge>
                                            </div>
                                            @if ($store['note'])
                                                <p class="yc-setup-store-note"><span class="yc-setup-store-note-label">From YottoCode:</span> {{ $store['note'] }}</p>
                                            @endif
                                            @if ($interactive && ($store['wire'] || $store['guide']))
                                                <div class="yc-setup-store-actions">
                                                    @if ($store['wire'])
                                                        <x-filament::button
                                                            :wire:click="$store['wire']"
                                                            size="sm"
                                                            color="gray"
                                                            outlined
                                                            icon="heroicon-m-check"
                                                            :aria-label="'I\'ve invited YottoCode to '.$store['name']"
                                                        >
                                                            I've invited YottoCode
                                                        </x-filament::button>
                                                    @endif
                                                    @if ($store['guide'])
                                                        <x-filament::link :href="$store['guide']" target="_blank" size="sm" color="gray" icon="heroicon-o-question-mark-circle">How to invite us<span class="sr-only"> to {{ $store['name'] }} (opens in a new tab)</span></x-filament::link>
                                                    @endif
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>

                        @if (($interactive && ! $step['locked']) || ($step['guide'] ?? null))
                            <div class="yc-setup-step-actions">
                                @if (! $interactive)
                                    {{-- Staff view: no buttons, only the guide to send the client. --}}
                                @elseif ($step['locked'])
                                    {{-- Locked: no button; the badge and the note above say when it opens. --}}
                                @elseif ($editing === 'closed' && ! $step['action'])
                                    {{-- Card 10.12: sent to YottoCode; a change goes through a message to us. --}}
                                    <x-filament::button
                                        tag="a"
                                        :href="$access->askUrl()"
                                        color="gray"
                                        outlined
                                        icon="heroicon-m-chat-bubble-left-right"
                                        class="yc-setup-step-button"
                                        :aria-label="'Ask for a change to '.$step['title']"
                                    >
                                        Ask for a change
                                    </x-filament::button>
                                @elseif (($step['action']['wire'] ?? null) !== null)
                                    <x-filament::button
                                        :wire:click="$step['action']['wire']"
                                        :color="$step['current'] ? 'primary' : 'gray'"
                                        :outlined="! $step['current']"
                                        icon="heroicon-m-check"
                                        class="yc-setup-step-button"
                                    >
                                        {{ $step['action']['label'] }}
                                    </x-filament::button>
                                @elseif ($step['action'])
                                    <x-filament::button
                                        tag="a"
                                        :href="$step['action']['url']"
                                        :target="$step['action']['external'] ? '_blank' : null"
                                        :color="$step['current'] ? 'primary' : 'gray'"
                                        :outlined="! $step['current']"
                                        :icon="$step['current'] ? 'heroicon-m-arrow-right' : null"
                                        icon-position="after"
                                        class="yc-setup-step-button"
                                    >
                                        {{ $step['action']['label'] }}
                                    </x-filament::button>
                                @else
                                    <p class="yc-setup-step-ask">Your account owner or an admin does this step.</p>
                                @endif

                                @if ($step['guide'] ?? null)
                                    <x-filament::link :href="$step['guide']['url']" target="_blank" size="sm" color="gray" icon="heroicon-o-question-mark-circle" class="yc-setup-step-guide">{{ $step['guide']['label'] }}</x-filament::link>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endforeach
</div>
