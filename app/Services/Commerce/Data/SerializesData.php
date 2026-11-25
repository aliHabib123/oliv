<?php

namespace App\Services\Commerce\Data;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;

/**
 * Recursive toArray() for DTOs: snake_case keys, nested DTOs and enums flattened.
 * Properties named in mapProperties() become objects when they'd otherwise
 * encode as a JSON list (empty or 0-indexed), so they're always `{}`-shaped.
 */
trait SerializesData
{
    public function toArray(): array
    {
        $data = [];
        $maps = $this->mapProperties();

        foreach (get_object_vars($this) as $key => $value) {
            $value = self::serializeValue($value);
            $data[Str::snake($key)] = in_array($key, $maps, true) && is_array($value) && array_is_list($value) ? (object) $value : $value;
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function mapProperties(): array
    {
        return [];
    }

    private static function serializeValue(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Arrayable => $value->toArray(),
            $value instanceof BackedEnum => $value->value,
            is_array($value) => array_map(self::serializeValue(...), $value),
            default => $value,
        };
    }
}
