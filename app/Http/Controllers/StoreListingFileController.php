<?php

namespace App\Http\Controllers;

use App\Models\StoreListingAsset;
use App\Models\Tenant;
use App\Services\StoreListing\StoreListingAssets;
use App\Services\StoreListing\StoreListingExport;
use App\Services\StoreListing\StoreListings;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Card 10.9: the store listing's files. A picture goes to staff and the client's owner and admins
 * (StoreListings::mayView); the zip of every picture and the text per store go to staff. Anyone
 * else, signed in or not, gets 404 as if it didn't exist.
 */
class StoreListingFileController extends Controller
{
    public function asset(StoreListingAsset $asset): StreamedResponse
    {
        $tenant = Tenant::find($asset->tenant_id);

        abort_unless($tenant !== null && StoreListings::mayView(auth()->user(), $tenant), 404);
        abort_unless(Storage::disk(StoreListingAssets::DISK)->exists($asset->path), 404);

        return Storage::disk(StoreListingAssets::DISK)->response(
            $asset->path,
            $asset->name,
            [
                'Content-Type' => $asset->mime,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=3600',
                'Content-Security-Policy' => "default-src 'none'",
            ],
            'inline',
        );
    }

    public function zip(Tenant $tenant, StoreListingExport $export): BinaryFileResponse
    {
        $this->staffOnly();

        $path = $export->zip($tenant);
        abort_if($path === null, 404);

        return response()
            ->download($path, StoreListingExport::fileName($tenant, 'store-pictures.zip'), ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    public function export(Tenant $tenant, string $store, string $format, StoreListingExport $export): Response
    {
        $this->staffOnly();

        [$body, $type] = $format === 'json'
            ? [json_encode($export->fastlane($tenant, $store), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", 'application/json']
            : [$export->text($tenant, $store), 'text/plain; charset=UTF-8'];

        return response($body, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="'.StoreListingExport::fileName($tenant, "{$store}.{$format}").'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function staffOnly(): void
    {
        abort_unless((bool) auth()->user()?->hasRole('super_admin'), 404);
    }
}
