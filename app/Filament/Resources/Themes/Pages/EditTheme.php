<?php

namespace App\Filament\Resources\Themes\Pages;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Resources\Themes\ThemeResource;
use Filament\Resources\Pages\EditRecord;

class EditTheme extends EditRecord
{
    use RemembersMissingUploads;

    protected static string $resource = ThemeResource::class;

    public function getTitle(): string
    {
        return 'Edit '.$this->getRecord()->industryLabel();
    }

    protected function getRedirectUrl(): ?string
    {
        return ThemeResource::getUrl('index');
    }
}
