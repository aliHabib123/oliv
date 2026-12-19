<?php

namespace App\Models;

use App\Enums\StoreAssetKind;
use Illuminate\Database\Eloquent\Model;

/**
 * Card 10.9: a screenshot or the feature graphic of a client's store listing, on the private disk
 * (StoreListingAssets::DISK). Served only by StoreListingFileController to staff and the client's
 * owner and admins; never a public URL.
 */
class StoreListingAsset extends Model
{
    protected $fillable = ['tenant_id', 'kind', 'path', 'name', 'mime', 'width', 'height', 'size', 'position'];

    protected $casts = [
        'kind' => StoreAssetKind::class,
        'width' => 'integer',
        'height' => 'integer',
        'size' => 'integer',
        'position' => 'integer',
    ];

    public function url(): string
    {
        return route('store-listing.asset', ['asset' => $this->id]);
    }

    /** The extension the file is stored with (png or jpg). */
    public function extension(): string
    {
        return $this->mime === 'image/png' ? 'png' : 'jpg';
    }
}
