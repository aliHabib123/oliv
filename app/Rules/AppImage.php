<?php

namespace App\Rules;

use App\Models\Tenant;
use App\Support\PngImage;
use App\Support\StoredImage;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * An app icon or splash image (cards 5.1, 6.1), checked from the file's bytes, on upload (Client
 * form, Branding) and again by the "Ready to publish" checklist on the stored file.
 *
 *  - icon: what the App Store and Play Store take, a square PNG of at least 1024 px with no
 *    transparency;
 *  - splash: a square PNG of at least 960 px (Android 12+ shows the splash icon in a circle on a
 *    960 px canvas); transparency is fine, the splash colour shows through.
 */
class AppImage implements ValidationRule
{
    public const ICON_MIN_SIZE = 1024;

    public const SPLASH_MIN_SIZE = 960;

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
        $png = $value instanceof UploadedFile ? PngImage::fromFile((string) $value->getRealPath()) : null;
        $problem = $this->problem($png);

        if ($problem !== null) {
            $fail($problem);
        }
    }

    /** Whether a path stored for the client is its own file and passes the same checks. */
    public function isValidStored(Tenant $tenant, ?string $path): bool
    {
        return $this->storedProblem($tenant, $path) === null;
    }

    /**
     * What is wrong with an image stored for the client, in plain words (not uploaded, file gone
     * or not in the client's own folder, or failing the upload checks), or null when it is fine.
     * Only a file in the client's own app-assets folder counts: never another client's image.
     */
    public function storedProblem(Tenant $tenant, ?string $path): ?string
    {
        if (! is_string($path) || blank($path)) {
            return "{$this->what()} hasn't been uploaded.";
        }

        // Only the PNG header is read (PngImage::fromStream), never the whole file.
        $stream = ! $tenant->ownsAppAsset($path) || ! StoredImage::exists($path) ? null : Storage::disk(StoredImage::DISK)->readStream($path);

        if (! is_resource($stream)) {
            return "{$this->what()} file is missing. Upload it again.";
        }

        try {
            return $this->problem(PngImage::fromStream($stream));
        } finally {
            fclose($stream);
        }
    }

    /** What is wrong with the image, in plain words, or null when it is fine. */
    public function problem(?PngImage $png): ?string
    {
        $what = $this->what();

        if ($png === null) {
            return "{$what} must be a PNG file.";
        }

        $min = $this->icon ? self::ICON_MIN_SIZE : self::SPLASH_MIN_SIZE;
        $size = "This one is {$png->width} × {$png->height} px.";

        if (! $png->isSquare()) {
            return "{$what} must be square. {$size}";
        }

        if ($png->width < $min) {
            return "{$what} must be at least {$min} × {$min} px. {$size}";
        }

        if ($this->icon && $png->hasTransparency) {
            return "{$what} can't have transparency. Save it as a PNG without an alpha channel: Apple rejects icons with one.";
        }

        return null;
    }

    private function what(): string
    {
        return $this->icon ? 'The app icon' : 'The splash image';
    }
}
