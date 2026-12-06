<x-filament-widgets::widget class="yc-publish-checklist-widget">
    <x-filament::section
        heading="Ready to publish"
        :description="$done === count($lines)
            ? 'Everything is in place. We build your app next.'
            : $done.' of '.count($lines).' done. When every line is ticked, your app is ready to publish and we start building it.'"
    >
        @include('filament.partials.publish-checklist', ['lines' => $lines])
    </x-filament::section>
</x-filament-widgets::widget>
