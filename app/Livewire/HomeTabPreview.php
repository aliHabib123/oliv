<?php

namespace App\Livewire;

use App\Models\Tenant;
use Livewire\Attributes\On;
use Livewire\Component;

class HomeTabPreview extends Component
{
    public array $layoutData = [];

    public ?Tenant $tenant = null;

    /** Folder of sample product images (public/img/template-preview/<key>); falls back to "other". */
    public ?string $sampleSet = null;

    #[On('preview-updated')]
    public function updatePreview($data)
    {
        $this->layoutData = $data;
    }

    public function render()
    {
        return view('filament.components.home-tab-preview');
    }
}
