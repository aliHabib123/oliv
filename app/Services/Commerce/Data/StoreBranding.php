<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * The brand the merchant set up in their store, to suggest during onboarding.
 * Any field may be null. Colors are "#rrggbb".
 */
final readonly class StoreBranding implements Arrayable
{
    use SerializesData;

    public function __construct(
        public ?string $name = null,
        public ?string $logoUrl = null,
        public ?string $primaryColor = null,
        public ?string $secondaryColor = null,
    ) {}
}
