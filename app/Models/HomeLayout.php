<?php

namespace App\Models;

use App\Services\Home\HomeLayoutCache;
use App\Services\Home\LegacyLayoutConverter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class HomeLayout extends Model
{
    protected $fillable = [
        'tenant_id',
        'category_handle',
        'category_gid',
        'category_title',
        'is_default',
        'layout_data',
        'sections',
        'name',
        'status',
    ];

    protected $casts = [
        'layout_data' => 'array',
        'sections' => 'array',
        'is_default' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Transform storage paths to full URLs before saving
        static::saving(function (HomeLayout $layout) {
            if ($layout->isDirty('layout_data') && ! empty($layout->layout_data)) {
                $layout->layout_data = static::transformStoragePathsToUrls($layout->layout_data);
            }

            // Keep v2 sections in step with edits made through the legacy block editor
            if ($layout->isDirty('layout_data') && ! $layout->isDirty('sections')) {
                $layout->sections = app(LegacyLayoutConverter::class)->convert($layout->layout_data ?? [], [
                    'tenant_id' => $layout->tenant_id,
                    'home_layout_id' => $layout->id,
                ]);
            }
        });

        // Clear cache when layout is created, updated, or deleted
        static::saved(function (HomeLayout $layout) {
            $layout->clearCache();
        });

        static::deleted(function (HomeLayout $layout) {
            $layout->clearCache();
        });
    }

    /**
     * Transform storage paths to full URLs in layout data
     */
    protected static function transformStoragePathsToUrls(array $data): array
    {
        // Transform banner image to full URL
        if (! empty($data['banner_image']) && ! filter_var($data['banner_image'], FILTER_VALIDATE_URL)) {
            $data['banner_image'] = url(Storage::url($data['banner_image']));
        }

        // Transform block images to full URLs
        if (! empty($data['blocks']) && is_array($data['blocks'])) {
            foreach ($data['blocks'] as &$block) {
                // Handle different block types that might have images
                if (! empty($block['image']) && ! filter_var($block['image'], FILTER_VALIDATE_URL)) {
                    $block['image'] = url(Storage::url($block['image']));
                }
                if (! empty($block['background_image']) && ! filter_var($block['background_image'], FILTER_VALIDATE_URL)) {
                    $block['background_image'] = url(Storage::url($block['background_image']));
                }
                if (! empty($block['icon']) && ! filter_var($block['icon'], FILTER_VALIDATE_URL)) {
                    $block['icon'] = url(Storage::url($block['icon']));
                }
                if (! empty($block['image_url']) && ! filter_var($block['image_url'], FILTER_VALIDATE_URL)) {
                    $block['image_url'] = url(Storage::url($block['image_url']));
                }

                // Handle items array if present (for grids, lists, etc.)
                if (! empty($block['items']) && is_array($block['items'])) {
                    foreach ($block['items'] as &$item) {
                        if (! empty($item['image']) && ! filter_var($item['image'], FILTER_VALIDATE_URL)) {
                            $item['image'] = url(Storage::url($item['image']));
                        }
                        if (! empty($item['image_url']) && ! filter_var($item['image_url'], FILTER_VALIDATE_URL)) {
                            $item['image_url'] = url(Storage::url($item['image_url']));
                        }
                    }
                    unset($item);
                }
            }
            unset($block);
        }

        return $data;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    protected function clearCache(): void
    {
        // Category layouts may fall back to the default one, so drop all of this tenant's layout keys.
        // After commit, so a request in between cannot cache the old layout under the new generation.
        DB::afterCommit(fn () => HomeLayoutCache::forgetTenant($this->tenant_id));
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeDefault($query)
    {
        return $query->where('is_default', true);
    }

    public function scopeForCategory($query, string $handle)
    {
        return $query->where('category_handle', $handle);
    }
}
