<?php

namespace App\Services\StoreListing;

use App\Enums\StoreAssetKind;
use App\Models\StoreListingAsset;
use App\Models\Tenant;
use App\Support\PngImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Card 10.9: the store listing's pictures. PNG or JPEG only, checked by their contents (not their
 * name or the browser's claim), at the size the store takes (StoreAssetKind), without transparency
 * (Apple and Google refuse it), up to StoreAssetKind::MAX_KB. Stored on the private disk under the
 * client's folder with a random name; served by StoreListingFileController.
 */
final class StoreListingAssets
{
    public const DISK = 'local';

    public const DIRECTORY = 'store-listings';

    /** Sniffed type => stored extension. */
    public const TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
    ];

    /**
     * What is wrong with a file for this kind, in plain words, or null when it fits.
     *
     * @return array{0: ?string, 1: ?array{mime: string, width: int, height: int}} [problem, what the file is]
     */
    public static function inspect(UploadedFile $file, StoreAssetKind $kind): array
    {
        $name = '"'.Str::limit(basename($file->getClientOriginalName()), 80).'"';
        $path = $file->getRealPath();

        if ($path === false || ! is_file($path)) {
            return ["{$name} couldn't be read. Upload it again.", null];
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;

        if (! isset(self::TYPES[$mime])) {
            return ["{$name} isn't a PNG or JPEG picture.", null];
        }

        if ($file->getSize() > StoreAssetKind::MAX_KB * 1024) {
            return ["{$name} is larger than ".(StoreAssetKind::MAX_KB / 1024).' MB.', null];
        }

        $size = @getimagesize($path);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return ["{$name} couldn't be read as a picture. Save it again as PNG or JPEG.", null];
        }

        [$width, $height] = [(int) $size[0], (int) $size[1]];

        if ($problem = $kind->sizeProblem($width, $height)) {
            return ["{$name}: {$problem}", null];
        }

        if ($mime === 'image/png' && (PngImage::fromFile($path)?->hasTransparency ?? true)) {
            return ["{$name} has transparency. Save it without it (or as JPEG): the stores refuse see-through pictures.", null];
        }

        return [null, ['mime' => $mime, 'width' => $width, 'height' => $height]];
    }

    /** How many more of this kind the client's listing takes. */
    public static function room(Tenant $tenant, StoreAssetKind $kind): int
    {
        return max(0, $kind->maxFiles() - StoreListingAsset::where('tenant_id', $tenant->id)->where('kind', $kind->value)->count());
    }

    /**
     * Stores the files as the client's pictures of this kind, after the last one, all or nothing:
     * one that doesn't fit, or more than there is room for, and none is kept.
     *
     * @param  list<UploadedFile>  $files
     * @return list<StoreListingAsset>
     *
     * @throws InvalidArgumentException with a message for the person uploading
     */
    public static function add(Tenant $tenant, StoreAssetKind $kind, array $files): array
    {
        if ($files === []) {
            return [];
        }

        $checked = [];

        foreach ($files as $file) {
            [$problem, $info] = self::inspect($file, $kind);

            if ($problem !== null) {
                throw new InvalidArgumentException($problem);
            }

            $checked[] = [$file, $info];
        }

        $written = [];

        try {
            return DB::transaction(function () use ($tenant, $kind, $checked, &$written): array {
                // One upload at a time per client, so two at once can't pass the limit together.
                Tenant::whereKey($tenant->id)->lockForUpdate()->first();

                $existing = StoreListingAsset::where('tenant_id', $tenant->id)->where('kind', $kind->value);

                if ($existing->count() + count($checked) > $kind->maxFiles()) {
                    $room = self::room($tenant, $kind);

                    throw new InvalidArgumentException(sprintf(
                        '%s: up to %d. %s',
                        $kind->label(),
                        $kind->maxFiles(),
                        $room === 0 ? 'Remove one to add another.' : "You can add {$room} more.",
                    ));
                }

                $position = (int) $existing->max('position');
                $assets = [];

                foreach ($checked as [$file, $info]) {
                    $path = self::DIRECTORY.'/'.$tenant->id.'/'.Str::uuid().'.'.self::TYPES[$info['mime']];
                    Storage::disk(self::DISK)->put($path, (string) file_get_contents($file->getRealPath()));
                    $written[] = $path;

                    $assets[] = StoreListingAsset::create([
                        'tenant_id' => $tenant->id,
                        'kind' => $kind,
                        'path' => $path,
                        'name' => Str::limit(basename($file->getClientOriginalName()), 200, ''),
                        'mime' => $info['mime'],
                        'width' => $info['width'],
                        'height' => $info['height'],
                        'size' => (int) $file->getSize(),
                        'position' => ++$position,
                    ]);
                }

                return $assets;
            });
        } catch (\Throwable $e) {
            // No row, no file.
            Storage::disk(self::DISK)->delete($written);

            throw $e;
        }
    }

    public static function remove(StoreListingAsset $asset): void
    {
        $asset->delete();
        Storage::disk(self::DISK)->delete($asset->path);
    }

    /**
     * The client's pictures, by kind, in order.
     *
     * @return array<string, list<StoreListingAsset>> kind value => assets
     */
    public static function byKind(Tenant $tenant): array
    {
        $assets = StoreListingAsset::where('tenant_id', $tenant->id)->orderBy('position')->orderBy('id')->get();
        $byKind = [];

        foreach (StoreAssetKind::cases() as $kind) {
            $byKind[$kind->value] = $assets->filter(fn (StoreListingAsset $asset): bool => $asset->kind === $kind)->values()->all();
        }

        return $byKind;
    }
}
