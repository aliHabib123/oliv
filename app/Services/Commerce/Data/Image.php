<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

final readonly class Image implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $url,
        public ?string $alt = null,
        public ?int $width = null,
        public ?int $height = null,
    ) {}
}
