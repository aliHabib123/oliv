<?php

namespace App\Filament\Resources\Presets\Pages;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Resources\Presets\PresetResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePreset extends CreateRecord
{
    use RemembersMissingUploads;

    protected static string $resource = PresetResource::class;
}
