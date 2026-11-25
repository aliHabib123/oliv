<?php

namespace App\Services\Commerce;

/**
 * The single place where commerce ids cross the API edge. Ids are currently
 * passed through unchanged (platform-native, opaque). Switching to another public
 * form, e.g. base64("<platform>:<id>"), only changes this class; decode() should then
 * keep accepting native ids so stored home layouts and older app builds still work.
 */
class IdCodec
{
    public function encode(string $platform, string $id): string
    {
        return $id;
    }

    public function decode(string $platform, string $id): string
    {
        return $id;
    }

    /**
     * Encode every id in a serialized DTO: keys named `id` or ending in `_id`/`_ids`.
     */
    public function encodeArray(string $platform, array $data): array
    {
        foreach ($data as $key => $value) {
            $isIdKey = is_string($key) && ($key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_ids'));

            $data[$key] = match (true) {
                $isIdKey && is_string($value) => $this->encode($platform, $value),
                $isIdKey && is_array($value) => array_map(fn ($id) => is_string($id) ? $this->encode($platform, $id) : $id, $value),
                is_array($value) => $this->encodeArray($platform, $value),
                default => $value,
            };
        }

        return $data;
    }
}
