<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A setting staff choose once for the whole platform, by key (e.g. the sign-up page's plan layout,
 * App\Enums\PlanLayout). A key without a row has no value: its reader falls back to its default.
 *
 * @property string $key
 * @property mixed $value
 * @property ?int $updated_by
 */
class PlatformSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    /** The stored value, or null when nobody has set it. */
    public static function value(string $key): mixed
    {
        return static::query()->where('key', $key)->first()?->value;
    }

    /** Stores a value, recording who set it. */
    public static function put(string $key, mixed $value, ?User $by): self
    {
        return static::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by?->id]);
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
