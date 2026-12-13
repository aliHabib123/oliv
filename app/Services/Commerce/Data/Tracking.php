<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

final readonly class Tracking implements Arrayable
{
    use SerializesData;

    public function __construct(
        public ?string $company = null,
        public ?string $number = null,
        public ?string $url = null,
    ) {}
}
