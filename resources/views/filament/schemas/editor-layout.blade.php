{{-- App\Filament\Schemas\Components\EditorLayout: the shared editor layout (components/editor-layout.blade.php) in a Filament schema. --}}
<x-editor-layout
    :label="$getPreviewLabel()"
    :lift="$isLifted()"
    :attributes="\Filament\Support\prepare_inherited_attributes(new \Illuminate\View\ComponentAttributeBag($getExtraAttributes()))"
>
    {{ $getChildSchema() }}

    <x-slot:preview>
        {{ $getChildSchema(\App\Filament\Schemas\Components\EditorLayout::PREVIEW_SCHEMA_KEY) }}
    </x-slot:preview>
</x-editor-layout>
