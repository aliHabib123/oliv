<x-filament-panels::page>
    {{-- Card 8.5: the shared editor layout (form left, phone right, level with the title); no page-own layout. --}}
    <form wire:submit="save">
        <x-editor-layout :lift="true" label="Preview">
            <div class="bg-white rounded-lg shadow p-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Preset name</label>
                        <input type="text" value="{{ $presetName }}" disabled
                            class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100"
                            placeholder="">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Theme</label>
                        <input type="text" value="{{ $themeName }}" disabled
                            class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100"
                            placeholder="">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Style</label>
                        <input type="text" value="{{ $style }}" disabled
                            class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100"
                            placeholder="">
                    </div>
                </div>
            </div>

            {{ $this->form }}

            <div>
                <button
                    type="submit"
                    class="inline-flex items-center justify-center px-4 py-2 text-sm font-medium text-white bg-primary-600 rounded-lg hover:bg-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500"
                >
                    Save
                </button>
            </div>

            <x-slot:preview>
                <livewire:home-tab-preview
                    :layoutData="$this->data['layout_data'] ?? []"
                    :tenant="null"
                    :sampleSet="$sampleSet"
                    :key="'preset-editor-preview-' . ($this->presetId ?? 'none')"
                />
            </x-slot:preview>
        </x-editor-layout>
    </form>
</x-filament-panels::page>
