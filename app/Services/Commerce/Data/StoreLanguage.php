<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * `code` is a lowercase ISO 639-1 code with an optional region ("en", "pt-BR");
 * `name` is the language's name in itself ("العربية").
 */
final readonly class StoreLanguage implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $code,
        public string $name,
    ) {}
}
