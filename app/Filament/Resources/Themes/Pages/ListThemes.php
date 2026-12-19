<?php

namespace App\Filament\Resources\Themes\Pages;

use App\Filament\Resources\Themes\ThemeResource;
use Filament\Resources\Pages\ListRecords;

class ListThemes extends ListRecords
{
    protected static string $resource = ThemeResource::class;

    public function getSubheading(): ?string
    {
        return 'How each industry shows when clients pick their industry and template, in this order. Drag to reorder. An industry with no active template is not offered.';
    }
}
