<?php

namespace App\Filament\Forms\Components;

use Closure;
use Filament\Forms\Components\FileUpload;

/**
 * A FileUpload whose aspect ratio drives the browser crop only.
 *
 * Filament's imageAspectRatio() also adds Laravel's `dimensions:ratio` rule, whose tolerance
 * is below one pixel: a correctly cropped image smaller than the target size (not scaled up)
 * can be a pixel off and fail. SectionImageUpload checks the shape itself, with a tolerance.
 */
class CroppedFileUpload extends FileUpload
{
    /**
     * @param  string | array<string> | Closure | null  $ratio
     */
    public function imageAspectRatio(string|array|Closure|null $ratio): static
    {
        $this->imageAspectRatio = $ratio;

        return $this;
    }
}
