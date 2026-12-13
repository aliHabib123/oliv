<?php

namespace App\Http\Resources\Commerce;

use App\Services\Commerce\IdCodec;
use Illuminate\Contracts\Support\Arrayable;

/**
 * Serializes commerce DTOs for API responses, passing every id through IdCodec.
 */
class CommercePayload
{
    public function __construct(
        private IdCodec $ids,
        private string $platform,
    ) {}

    /**
     * @param  Arrayable|list<Arrayable>|null  $data
     */
    public function make(Arrayable|array|null $data): ?array
    {
        if ($data === null) {
            return null;
        }

        $array = $data instanceof Arrayable
            ? $data->toArray()
            : array_map(fn (Arrayable $item) => $item->toArray(), $data);

        return $this->ids->encodeArray($this->platform, $array);
    }

    public function decode(string $id): string
    {
        return $this->ids->decode($this->platform, $id);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function decodeMany(array $ids): array
    {
        return array_values(array_map(fn ($id) => $this->decode((string) $id), $ids));
    }
}
