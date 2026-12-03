<?php

namespace App\Filament\Concerns;

use App\Filament\Forms\Components\MissingUpload;

/**
 * For pages with MissingUpload fields: which fields lost their stored file, by state path.
 *
 * MissingUpload marks a field in the form data while the form is filled (repeater and builder
 * items only get their final keys afterwards); at the end of that request the marks move here,
 * so the form data never holds them when it is saved.
 */
trait RemembersMissingUploads
{
    /** @var array<string, true> */
    public array $missingUploads = [];

    public function dehydrateRemembersMissingUploads(): void
    {
        if (is_array($this->data ?? null)) {
            $this->data = $this->takeMissingMarks($this->data, 'data');
        }
    }

    private function takeMissingMarks(array $state, string $path): array
    {
        foreach ($state as $name => $value) {
            if (is_string($name) && str_ends_with($name, MissingUpload::MARK) && $value === true) {
                $this->missingUploads[$path.'.'.substr($name, 0, -strlen(MissingUpload::MARK))] = true;
                unset($state[$name]);
            } elseif (is_array($value)) {
                $state[$name] = $this->takeMissingMarks($value, "{$path}.{$name}");
            }
        }

        return $state;
    }
}
