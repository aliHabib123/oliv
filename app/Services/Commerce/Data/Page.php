<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * One page of a cursor-paginated list. Pass `endCursor` back as `after` for the
 * next page; cursors are opaque.
 *
 * @template T
 */
readonly class Page implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<T>  $items
     */
    public function __construct(
        public array $items,
        public bool $hasNextPage = false,
        public ?string $endCursor = null,
    ) {}
}
