<?php

namespace App\Rules;

use App\Support\PngImage;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * An app icon or splash image uploaded on the Client form (card 5.1), checked from the file's bytes.
 * The icon must be what the App Store and Play Store take: a square PNG of at least 1024 px with
 * no transparency. The splash must be a PNG (the app build reads only PNGs).
 */
class AppImage implements ValidationRule
{
    public const ICON_MIN_SIZE = 1024;

    private function __construct(private readonly bool $icon) {}

    public static function icon(): self
    {
        return new self(true);
    }

    public static function splash(): self
    {
        return new self(false);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $what = $this->icon ? 'The app icon' : 'The splash image';
        $png = $value instanceof UploadedFile ? PngImage::fromFile((string) $value->getRealPath()) : null;

        if ($png === null) {
            $fail("{$what} must be a PNG file.");

            return;
        }

        if (! $this->icon) {
            return;
        }

        $size = "This one is {$png->width} × {$png->height} px.";

        if (! $png->isSquare()) {
            $fail("{$what} must be square. {$size}");
        } elseif ($png->width < self::ICON_MIN_SIZE) {
            $fail("{$what} must be at least 1024 × 1024 px. {$size}");
        } elseif ($png->hasTransparency) {
            $fail("{$what} can't have transparency. Save it as a PNG without an alpha channel: Apple rejects icons with one.");
        }
    }
}
