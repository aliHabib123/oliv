<?php

namespace App\Models;

use App\Services\Home\HomeTabCache;
use App\Services\Home\ThemeBranding;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class AppConfiguration extends Model
{
    protected $fillable = [
        'tenant_id',
        'config',
    ];

    protected $casts = [
        'config' => 'array',
    ];

    protected static function booted(): void
    {
        // /v1/home caches the theme with the client's brand colours applied.
        static::saved(function (AppConfiguration $configuration): void {
            $before = json_decode((string) $configuration->getRawOriginal('config'), true);
            $before = is_array($before['basic'] ?? null) ? $before['basic'] : [];
            $after = $configuration->getBasicSettings();

            if (ThemeBranding::fromBasic($before) !== ThemeBranding::fromBasic(is_array($after) ? $after : [])) {
                DB::afterCommit(fn () => HomeTabCache::forgetTenant($configuration->tenant_id));
            }
        });

        static::deleted(function (AppConfiguration $configuration): void {
            DB::afterCommit(fn () => HomeTabCache::forgetTenant($configuration->tenant_id));
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function getBasicSettings(): array
    {
        return $this->config['basic'] ?? [];
    }

    public function getContactSettings(): array
    {
        return $this->config['contact'] ?? [];
    }

    public function getSocialMediaSettings(): array
    {
        return $this->config['social_media'] ?? [];
    }

    public function getFeatureSettings(): array
    {
        return $this->config['features'] ?? [];
    }

    public function getPolicySettings(): array
    {
        return $this->config['policies'] ?? [];
    }

    public function getEcommerceSettings(): array
    {
        return $this->config['ecommerce'] ?? [];
    }

    public function getAddonsSettings(): array
    {
        return $this->config['addons'] ?? [];
    }
}
