<?php

namespace App\Filament\Forms\Components;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Support\StoredImage;
use Filament\Forms\Components\BaseFileUpload;
use Illuminate\Support\Arr;

/**
 * An upload field whose stored file is gone from the disk loads empty (FilePond would wait for
 * it forever), with a note to upload it again while it stays empty (card 3.19). A required field
 * then shows its required error on save. Outside URLs are kept as they are.
 *
 * The page must use RemembersMissingUploads: it keeps which fields lost their file outside the
 * form data, so the note survives requests and is never saved with the form.
 */
class MissingUpload
{
    public const NOTE = 'The earlier image is missing. Upload it again.';

    /** Suffix of the mark left next to the field while the form is filled ("<field>_missing"). */
    public const MARK = '_missing';

    public static function apply(BaseFileUpload $upload): BaseFileUpload
    {
        return $upload
            ->afterStateHydrated(static function (BaseFileUpload $component, string|array|null $rawState): void {
                // Old full addresses of our storage are paths on the disk (any host: APP_URL changes).
                $files = array_map(StoredImage::toPath(...), array_filter(Arr::wrap($rawState), fn ($file): bool => is_string($file) && ! blank($file)));
                $kept = array_filter($files, fn (string $file): bool => StoredImage::exists($file));

                $component->rawState($kept);

                // Hydrated again later (e.g. with the emptied state): only a stored file changes the note.
                if ($files !== [] && count($kept) < count($files)) {
                    $livewire = $component->getLivewire();
                    data_set($livewire, $component->getStatePath().self::MARK, true);
                }
            })
            ->hint(static fn (BaseFileUpload $component): ?string => self::showsNote($component) ? self::NOTE : null)
            ->hintColor('warning')
            ->hintIcon(static fn (BaseFileUpload $component): ?string => self::showsNote($component) ? 'heroicon-m-exclamation-triangle' : null);
    }

    public static function showsNote(BaseFileUpload $component): bool
    {
        $livewire = $component->getLivewire();
        $path = $component->getStatePath();

        $missing = data_get($livewire, $path.self::MARK) === true
            || (in_array(RemembersMissingUploads::class, class_uses_recursive($livewire), true) && isset($livewire->missingUploads[$path]));

        return $missing && blank($component->getRawState());
    }

    /**
     * Form data without marks, for pages that store raw builder or repeater state.
     */
    public static function withoutMarks(array $state): array
    {
        foreach ($state as $key => $value) {
            if (is_string($key) && str_ends_with($key, self::MARK) && $value === true) {
                unset($state[$key]);
            } elseif (is_array($value)) {
                $state[$key] = self::withoutMarks($value);
            }
        }

        return $state;
    }
}
