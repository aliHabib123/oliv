<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Images uploaded in the portal are stored as a path on the public disk ("home-screen/5/01K….jpg"),
 * never as a full address: the address is built when they are served, from the disk's current URL,
 * so changing APP_URL or the domain breaks nothing (card 3.19). Images on outside hosts
 * (e.g. cdn.shopify.com) are stored as their URL and served as they are.
 *
 * In home sections and welcome screens an image is the contract image {url, ratio, alt?}; stored,
 * its url holds the path. Pictures per language (image_by_language) are such images too.
 */
class StoredImage
{
    public const DISK = 'public';

    /**
     * Card 9.4: next to an image, optional pictures for some languages ({"ar": image}); the app shows the
     * shopper's language's picture, else the image (contracts sections/v1 common image_by_language).
     */
    public const PICTURES_BY_LANGUAGE = 'image_by_language';

    /** Top folders our uploads go to. An old full address of one of them, on any host, is ours. */
    public const FOLDERS = ['home-screen', 'welcome-screens', 'home-layout', 'app-settings', 'templates', 'notifications', 'addons', 'card-brands', 'landing-pages', 'app-assets'];

    public static function isUrl(string $value): bool
    {
        return (bool) preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $value);
    }

    /**
     * The disk path for a full address of our public storage (on any host: old APP_URLs vary),
     * else the value unchanged.
     */
    public static function toPath(string $value): string
    {
        $value = trim($value);
        $base = self::base();

        if ($base !== '' && str_starts_with($value, $base)) {
            // An address on the disk's own URL (e.g. the R2 bucket's domain) is ours whatever the folder.
            $path = self::safePath((string) preg_replace('#[?\#].*$#s', '', substr($value, strlen($base))));

            return $path ?? $value;
        }

        // Any host, also under a sub-path (https://host/app/storage/…); a query or fragment is dropped.
        if (! preg_match('#^(?:(?:https?:)?//[^/?\#]+)?(?:/[^?\#]*?)?/storage/([^?\#]+)(?:[?\#].*)?$#is', $value, $match)) {
            return $value;
        }

        $path = self::safePath($match[1]);

        if ($path === null) {
            return $value;
        }

        if (in_array(explode('/', $path)[0], self::FOLDERS, true)) {
            return $path;
        }

        try {
            return self::disk()->exists($path) ? $path : $value;
        } catch (\Throwable) {
            return $value;
        }
    }

    /**
     * The full address to serve: a path gets the disk's current URL, a URL is kept.
     * $relative gives "/storage/…" for our own files, for pages of the portal (they then load
     * on whichever host the portal is opened).
     */
    public static function url(?string $value, bool $relative = false): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            return null;
        }

        if (self::isUrl($value)) {
            return $value;
        }

        return self::relative(url(self::disk()->url($value)), $relative);
    }

    /**
     * The disk's URL our paths are added to, ending in "/": "https://portal…/storage/" for the
     * local disk, the bucket's public URL when the public disk is S3-compatible storage (R2).
     */
    public static function base(bool $relative = false): string
    {
        try {
            return self::relative(rtrim(url(self::disk()->url('')), '/').'/', $relative);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Whether the file is there: true for outside URLs (not checked), false for a path whose file
     * is gone from the disk.
     */
    public static function exists(?string $value): bool
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            return false;
        }

        if (self::isUrl($value)) {
            return true;
        }

        try {
            return self::disk()->exists($value);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Every contract image in a section, a list of sections or a welcome document, with its url
     * converted to a disk path where it is one of ours.
     */
    public static function toPaths(array $data): array
    {
        return self::map($data, fn (array $image): array => ['url' => self::toPath($image['url'])] + $image);
    }

    /**
     * Every contract image with its url made a full address (paths need not exist), e.g. to
     * check stored content against the contract.
     */
    public static function toUrls(array $data): array
    {
        return self::map($data, fn (array $image): array => ['url' => self::url($image['url'])] + $image);
    }

    /**
     * What the API serves: every contract image with a full address, and images whose file is
     * missing left out. $missing tells whether any was left out.
     */
    public static function serve(array $data, ?bool &$missing = null): array
    {
        $missing = false;

        return self::map($data, function (array $image) use (&$missing): ?array {
            if (! self::exists($image['url'])) {
                $missing = true;

                return null;
            }

            return ['url' => self::url($image['url'])] + $image;
        });
    }

    /**
     * Card 9.4 QA: content as served, without pictures for $language in any image_by_language (the client's
     * default language, whose picture is the image itself, e.g. after the default changed); a map left empty
     * goes too.
     */
    public static function withoutPicturesIn(array $data, string $language): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if ($key === self::PICTURES_BY_LANGUAGE) {
                unset($value[$language]);

                if ($value === []) {
                    unset($data[$key]);
                } else {
                    $data[$key] = $value;
                }

                continue;
            }

            $data[$key] = self::withoutPicturesIn($value, $language);
        }

        return $data;
    }

    /**
     * Applies $change to each contract image ({url, ratio} with string values) at any depth;
     * an image it turns into null is removed.
     */
    private static function map(array $data, callable $change): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if (self::isImage($value)) {
                $image = $change($value);

                if ($image === null) {
                    unset($data[$key]);
                } else {
                    $data[$key] = $image;
                }

                continue;
            }

            $data[$key] = self::map($value, $change);

            // Card 9.4: pictures per language with none left (their files are gone) are left out, not an empty map.
            if ($key === self::PICTURES_BY_LANGUAGE && $data[$key] === []) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /** The decoded disk path, or null when it is empty or steps out of the disk. */
    private static function safePath(string $encoded): ?string
    {
        $path = rawurldecode($encoded);

        return array_intersect(explode('/', $path), ['', '.', '..']) === [] ? $path : null;
    }

    private static function relative(string $url, bool $relative): string
    {
        $root = rtrim((string) config('app.url'), '/').'/';

        return $relative && $root !== '/' && str_starts_with($url, $root) ? '/'.substr($url, strlen($root)) : $url;
    }

    private static function isImage(array $value): bool
    {
        return is_string($value['url'] ?? null) && is_string($value['ratio'] ?? null);
    }

    private static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
