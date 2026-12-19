<?php

namespace App\Models;

use App\Support\StoredImage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Card 8.10: a message shown inside the client's app (contracts/in-app-messages/v1).
 */
class InAppMessage extends Model
{
    public const TYPE_TOP_BANNER = 'top_banner';

    public const TYPE_POPUP = 'popup';

    public const TYPE_BOTTOM_SHEET = 'bottom_sheet';

    public const TYPE_FULL_SCREEN = 'full_screen';

    /** Type => what the portal calls it, in screen order. */
    public const TYPES = [
        self::TYPE_TOP_BANNER => 'Top banner',
        self::TYPE_POPUP => 'Pop-up',
        self::TYPE_BOTTOM_SHEET => 'Bottom sheet',
        self::TYPE_FULL_SCREEN => 'Full screen',
    ];

    /** One line under each type card. */
    public const TYPE_DESCRIPTIONS = [
        self::TYPE_TOP_BANNER => 'A small card at the top. Shoppers tap it or swipe it away.',
        self::TYPE_POPUP => 'A box in the middle of the screen, with a button.',
        self::TYPE_BOTTOM_SHEET => 'Slides up from the bottom, with a button.',
        self::TYPE_FULL_SCREEN => 'Covers the whole screen with your picture.',
    ];

    /** The picture's ratio name per type (contract image.ratio) and its shape. */
    public const RATIO_NAMES = [
        self::TYPE_TOP_BANNER => 'square',
        self::TYPE_POPUP => 'landscape',
        self::TYPE_BOTTOM_SHEET => 'wide',
        self::TYPE_FULL_SCREEN => 'portrait',
    ];

    public const RATIOS = [
        'square' => '1:1',
        'landscape' => '4:3',
        'wide' => '16:9',
        'portrait' => '9:16',
    ];

    public const AUDIENCE_EVERYONE = 'everyone';

    public const AUDIENCE_SIGNED_IN = 'signed_in';

    public const AUDIENCE_GUESTS = 'guests';

    public const AUDIENCE_LANGUAGE = 'language';

    public const AUDIENCES = [
        self::AUDIENCE_EVERYONE => 'Everyone',
        self::AUDIENCE_SIGNED_IN => 'Shoppers signed in',
        self::AUDIENCE_GUESTS => 'Shoppers not signed in',
        self::AUDIENCE_LANGUAGE => 'By language',
    ];

    public const FREQUENCY_ONCE = 'once';

    public const FREQUENCY_EVERY_OPEN = 'every_open';

    public const FREQUENCIES = [
        self::FREQUENCY_ONCE => 'Once per phone',
        self::FREQUENCY_EVERY_OPEN => 'Every time the app opens',
    ];

    /** Folder on the public disk for pictures (client id below it). */
    public const IMAGE_DIRECTORY = 'in-app-messages';

    protected $fillable = [
        'tenant_id', 'type', 'title', 'message', 'image', 'image_by_language', 'button_label', 'link',
        'audience', 'audience_language', 'countries', 'frequency', 'active', 'starts_at', 'ends_at',
    ];

    protected $casts = [
        'title' => 'array',
        'message' => 'array',
        'image' => 'array',
        // Card 9.4: {code: {url, ratio}}, the picture for some languages; null when none.
        'image_by_language' => 'array',
        'button_label' => 'array',
        'link' => 'array',
        // Card 9.3: the countries it shows in (CountryTargeting); null is all countries.
        'countries' => 'array',
        'active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Card 8.10: a replaced or deleted message's picture goes too, unless another message uses it.
        static::updated(function (InAppMessage $message): void {
            if ($message->wasChanged('image') || $message->wasChanged('image_by_language')) {
                $old = self::picturePaths(json_decode((string) $message->getRawOriginal('image'), true), json_decode((string) $message->getRawOriginal('image_by_language'), true));
                $new = self::picturePaths($message->image, $message->image_by_language);

                foreach (array_diff($old, $new) as $path) {
                    self::deletePictureIfUnused($path);
                }
            }
        });

        static::deleted(function (InAppMessage $message): void {
            foreach (self::picturePaths($message->image, $message->image_by_language) as $path) {
                self::deletePictureIfUnused($path);
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function scopeForTenant(Builder $query, Tenant $tenant): Builder
    {
        return $query->where('tenant_id', $tenant->id);
    }

    /** Turned on and inside its dates at $at. */
    public function scopeShowingAt(Builder $query, CarbonInterface $at): Builder
    {
        return $query->where('active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at));
    }

    /** showing, scheduled, ended or off, at $at. */
    public function state(CarbonInterface $at): string
    {
        return match (true) {
            ! $this->active => 'off',
            $this->ends_at !== null && $this->ends_at->lessThanOrEqualTo($at) => 'ended',
            $this->starts_at !== null && $this->starts_at->greaterThan($at) => 'scheduled',
            default => 'showing',
        };
    }

    /**
     * Whether a stored picture really has the shape of $type (its pixels, not its label), within
     * 2%: a picture cropped for another type, or one that can't be read, doesn't fit.
     */
    public static function pictureFits(?array $image, string $type): bool
    {
        $path = is_array($image) && is_string($image['url'] ?? null) ? $image['url'] : null;
        $ratio = self::RATIOS[self::RATIO_NAMES[$type] ?? ''] ?? null;

        if ($path === null || $ratio === null || StoredImage::isUrl($path) || ! StoredImage::exists($path)) {
            return false;
        }

        $size = @getimagesize(Storage::disk(StoredImage::DISK)->path($path));

        if (! $size || $size[0] < 1 || $size[1] < 1) {
            return false;
        }

        [$w, $h] = array_map('intval', explode(':', $ratio));

        return abs(($size[0] / $size[1]) / ($w / $h) - 1) <= 0.02;
    }

    /**
     * Deletes a picture file of this folder once no in-app message points at it any more.
     */
    public static function deletePictureIfUnused(?string $path): void
    {
        if (! is_string($path) || $path === '' || ! str_starts_with($path, self::IMAGE_DIRECTORY.'/')) {
            return;
        }

        // Pictures per language sit under language codes; their file names are unique (ULIDs).
        $inUse = self::query()
            ->where(fn (Builder $query) => $query->where('image->url', $path)->orWhere('image_by_language', 'like', '%'.basename($path).'%'))
            ->exists();

        if (! $inUse) {
            Storage::disk(StoredImage::DISK)->delete($path);
        }
    }

    /**
     * Card 9.4: every picture file a message uses (its picture and its pictures per language).
     *
     * @return list<string>
     */
    public static function picturePaths(mixed $image, mixed $byLanguage): array
    {
        $paths = [];

        foreach ([$image, ...(is_array($byLanguage) ? array_values($byLanguage) : [])] as $picture) {
            if (is_array($picture) && is_string($picture['url'] ?? null) && $picture['url'] !== '') {
                $paths[] = $picture['url'];
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Card 9.4: the pictures per language with their full address ({code: {url, ratio}}), or null when there
     * are none or the message has no picture (the app falls back to it). Never one for $defaultLanguage.
     *
     * @return array<string, array{url: string, ratio: string}>|null
     */
    public function picturesForApp(?string $defaultLanguage = null): ?array
    {
        if ($this->imageForApp() === null || ! is_array($this->image_by_language)) {
            return null;
        }

        $pictures = [];

        foreach ($this->image_by_language as $code => $picture) {
            $url = is_array($picture) ? StoredImage::url($picture['url'] ?? null) : null;

            // Card 9.4 QA: never the client's default language's (its picture is the image).
            if (is_string($code) && $url !== null && $code !== $defaultLanguage) {
                $pictures[$code] = ['url' => $url, 'ratio' => (string) ($picture['ratio'] ?? self::RATIO_NAMES[$this->type] ?? 'square')];
            }
        }

        return $pictures === [] ? null : $pictures;
    }

    /** The contract image with its full address, or null. */
    public function imageForApp(): ?array
    {
        $url = is_array($this->image) ? StoredImage::url($this->image['url'] ?? null) : null;

        return $url ? ['url' => $url, 'ratio' => (string) ($this->image['ratio'] ?? self::RATIO_NAMES[$this->type] ?? 'square')] : null;
    }
}
