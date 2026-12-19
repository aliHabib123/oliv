<?php

namespace App\Rules;

use App\Enums\StoreAssetKind;
use App\Services\StoreListing\StoreListingAssets;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Card 10.9: a screenshot or feature graphic for the store listing, checked on upload with the same
 * checks StoreListingAssets runs again when it stores the file (type from the bytes, size, no
 * transparency, the sizes the store takes).
 */
class StoreListingImage implements ValidationRule
{
    public function __construct(private readonly StoreAssetKind $kind) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            $fail('Upload a PNG or JPEG picture.');

            return;
        }

        [$problem] = StoreListingAssets::inspect($value, $this->kind);

        if ($problem !== null) {
            $fail($problem);
        }
    }
}
