<?php

namespace App\Models;

use App\Services\Home\HomeLayoutCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Theme extends Model
{
    public const DEFAULT_KEY = 'fashion';

    protected $fillable = [
        'key',
        'version',
        'name',
        'tokens',
        'image_ratios',
        'allowed_sections',
        'default_order',
    ];

    protected $casts = [
        'version' => 'integer',
        'tokens' => 'array',
        'image_ratios' => 'array',
        'allowed_sections' => 'array',
        'default_order' => 'array',
    ];

    protected static function booted(): void
    {
        static::updated(function (Theme $theme): void {
            DB::afterCommit(function () use ($theme): void {
                $tenantIds = Tenant::where('theme_id', $theme->id)
                    ->when($theme->key === self::DEFAULT_KEY, fn ($query) => $query->orWhereNull('theme_id'))
                    ->pluck('id');

                foreach ($tenantIds as $tenantId) {
                    HomeLayoutCache::forgetTenant($tenantId);
                }
            });
        });
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class);
    }

    public static function default(): ?self
    {
        return static::where('key', self::DEFAULT_KEY)->first();
    }

    /**
     * Serialize to the themes/v1 contract shape (contracts/themes/v1/theme.schema.json).
     *
     * @return array<string, mixed>
     */
    public function toContract(): array
    {
        return [
            'key' => $this->key,
            'version' => $this->version,
            'name' => $this->name,
            'tokens' => $this->tokens,
            'image_ratios' => $this->image_ratios,
            'allowed_sections' => array_map(fn (array $section) => [
                'type' => $section['type'],
                'max' => $section['max'] ?? null,
            ], $this->allowed_sections),
            'default_order' => array_values($this->default_order),
        ];
    }
}
