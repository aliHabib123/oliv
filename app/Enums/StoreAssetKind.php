<?php

namespace App\Enums;

/**
 * Card 10.9: the optional pictures of a client's store listing: screenshots per device size the
 * stores ask for, and the Google Play feature graphic. Each kind says which sizes the store takes
 * and how many; StoreListingAssets checks every upload against it, from the file's bytes.
 */
enum StoreAssetKind: string
{
    case Iphone69 = 'iphone_69';
    case Iphone65 = 'iphone_65';
    case Ipad13 = 'ipad_13';
    case AndroidPhone = 'android_phone';
    case FeatureGraphic = 'feature_graphic';

    /** Largest file we take, in KB (under the portal's 12 MB upload limit). */
    public const MAX_KB = 8192;

    /** Google Play: each side of a phone screenshot between these, the long side at most twice the short one. */
    public const PLAY_MIN_SIDE = 320;

    public const PLAY_MAX_SIDE = 3840;

    public function label(): string
    {
        return match ($this) {
            self::Iphone69 => 'iPhone 6.9" screenshots',
            self::Iphone65 => 'iPhone 6.5" screenshots',
            self::Ipad13 => 'iPad 13" screenshots',
            self::AndroidPhone => 'Android phone screenshots',
            self::FeatureGraphic => 'Google Play feature graphic',
        };
    }

    /** "App Store" or "Google Play". */
    public function storeName(): string
    {
        return $this->isApple() ? 'App Store' : 'Google Play';
    }

    public function isApple(): bool
    {
        return in_array($this, [self::Iphone69, self::Iphone65, self::Ipad13], true);
    }

    /** How many of this kind a listing holds: Apple takes 10 per size, Google Play 8 phone screenshots, 1 feature graphic. */
    public function maxFiles(): int
    {
        return match ($this) {
            self::Iphone69, self::Iphone65, self::Ipad13 => 10,
            self::AndroidPhone => 8,
            self::FeatureGraphic => 1,
        };
    }

    /**
     * The exact sizes Apple takes, portrait (width × height); landscape is the same turned round.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function appleSizes(): array
    {
        return match ($this) {
            self::Iphone69 => [[1320, 2868], [1290, 2796], [1260, 2736]],
            self::Iphone65 => [[1284, 2778], [1242, 2688]],
            self::Ipad13 => [[2064, 2752], [2048, 2732]],
            default => [],
        };
    }

    /** What the client should upload, in plain words (shown under the upload box). */
    public function sizeHint(): string
    {
        return match ($this) {
            self::Iphone69, self::Iphone65, self::Ipad13 => sprintf(
                '%s px, portrait or landscape. PNG or JPEG, up to %d.',
                implode(' or ', array_map(fn (array $size): string => "{$size[0]} × {$size[1]}", $this->appleSizes())),
                $this->maxFiles(),
            ),
            self::AndroidPhone => sprintf(
                'Between %d and %d px on each side, the long side at most twice the short side (1080 × 1920 px works well). PNG or JPEG, up to %d.',
                self::PLAY_MIN_SIDE,
                self::PLAY_MAX_SIDE,
                $this->maxFiles(),
            ),
            self::FeatureGraphic => 'Exactly 1024 × 500 px. PNG or JPEG. The banner at the top of your Google Play page.',
        };
    }

    /** What is wrong with a picture of this size for this kind, in plain words, or null when it fits. */
    public function sizeProblem(int $width, int $height): ?string
    {
        $is = "This one is {$width} × {$height} px.";

        if ($this->isApple()) {
            foreach ($this->appleSizes() as [$w, $h]) {
                if (($width === $w && $height === $h) || ($width === $h && $height === $w)) {
                    return null;
                }
            }

            $sizes = implode(', ', array_map(fn (array $size): string => "{$size[0]} × {$size[1]}", $this->appleSizes()));

            return "{$this->label()} must be one of these sizes (portrait or landscape): {$sizes} px. {$is}";
        }

        if ($this === self::FeatureGraphic) {
            return $width === 1024 && $height === 500 ? null : "The feature graphic must be exactly 1024 × 500 px. {$is}";
        }

        $short = min($width, $height);
        $long = max($width, $height);

        if ($short < self::PLAY_MIN_SIDE || $long > self::PLAY_MAX_SIDE) {
            return sprintf('Android phone screenshots must be between %d and %d px on each side. %s', self::PLAY_MIN_SIDE, self::PLAY_MAX_SIDE, $is);
        }

        if ($long > 2 * $short) {
            return "Android phone screenshots can't be more than twice as long as they are wide. {$is}";
        }

        return null;
    }

    /**
     * Where the zip download puts the $number-th picture of this kind (from 1), laid out as fastlane
     * expects: deliver's screenshots/<locale>/ for the App Store, each file prefixed with App Store
     * Connect's display type (deliver reads the device from the size; the prefix keeps the sizes
     * apart and in order), and supply's metadata/android/<locale>/images/ for Google Play.
     */
    public function fastlanePath(int $number, string $locale, string $extension): string
    {
        $nn = sprintf('%02d', $number);

        return match ($this) {
            self::Iphone69, self::Iphone65, self::Ipad13 => "screenshots/{$locale}/{$this->appleDisplayType()}_{$nn}.{$extension}",
            self::AndroidPhone => "metadata/android/{$locale}/images/phoneScreenshots/{$nn}.{$extension}",
            self::FeatureGraphic => "metadata/android/{$locale}/images/featureGraphic.{$extension}",
        };
    }

    /** App Store Connect's screenshot display type (6.9" iPhones share the 6.7" slot, 13" iPads the 12.9" one). */
    public function appleDisplayType(): ?string
    {
        return match ($this) {
            self::Iphone69 => 'APP_IPHONE_67',
            self::Iphone65 => 'APP_IPHONE_65',
            self::Ipad13 => 'APP_IPAD_PRO_3GEN_129',
            default => null,
        };
    }
}
