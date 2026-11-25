<?php

namespace App\Models;

use App\Services\Home\HomeTabCache;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Overview\ClientOverview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class HomeTab extends Model
{
    /** sections_source value once a tab is saved in the v2 section editor: sections are the source of truth. */
    public const SOURCE_V2 = 'v2';

    protected $fillable = [
        'tenant_id',
        'category_handle',
        'category_gid',
        'category_title',
        'is_default',
        'layout_data',
        'sections',
        'sections_source',
        'draft_sections',
        'draft_updated_at',
        'published_at',
        'name',
        'status',
    ];

    protected $casts = [
        'layout_data' => 'array',
        'sections' => 'array',
        'draft_sections' => 'array',
        'draft_updated_at' => 'datetime',
        'published_at' => 'datetime',
        'is_default' => 'boolean',
    ];

    /** Columns shoppers never see: saving only these leaves the app's cache alone. */
    private const DRAFT_COLUMNS = ['draft_sections', 'draft_updated_at', 'updated_at'];

    protected static function booted(): void
    {
        // Tabs created outside the editor (category sync, scripts, older code) go live straight
        // away, so they count as published. The editor creates tabs hidden and unpublished.
        static::creating(function (HomeTab $tab) {
            if (! array_key_exists('published_at', $tab->getAttributes()) && ($tab->status ?? 'active') === 'active') {
                $tab->published_at = now();
            }
        });

        // Transform storage paths to full URLs before saving
        static::saving(function (HomeTab $layout) {
            if ($layout->isDirty('layout_data') && ! empty($layout->layout_data)) {
                $layout->layout_data = static::transformStoragePathsToUrls($layout->layout_data);
            }

            // Keep v2 sections in step with edits made through the legacy block editor, until the
            // tab is saved in the v2 editor: from then on sections win and legacy saves can't overwrite them.
            if ($layout->isDirty('layout_data') && ! $layout->isDirty('sections') && ! $layout->editedInV2()) {
                $layout->sections = app(LegacyBlockConverter::class)->convert($layout->layout_data ?? [], [
                    'tenant_id' => $layout->tenant_id,
                    'home_tab_id' => $layout->id,
                ]);
            }
        });

        // Clear cache when what shoppers see changes: on create, delete, and updates that touch
        // more than the draft (draft saves leave /v1/home and /v1/home-layout as they are).
        static::created(function (HomeTab $layout) {
            $layout->clearCache();
        });

        static::updated(function (HomeTab $layout) {
            if (array_diff(array_keys($layout->getChanges()), self::DRAFT_COLUMNS) !== []) {
                $layout->clearCache();
            }
        });

        static::deleted(function (HomeTab $layout) {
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

    public function hasDraft(): bool
    {
        return $this->draft_sections !== null;
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * What the editor opens: the draft when there is one, else the published sections.
     *
     * @return list<array<string, mixed>>|null null when neither is stored (legacy tab: convert layout_data)
     */
    public function editorSections(): ?array
    {
        $sections = $this->draft_sections ?? $this->sections;

        return $sections === null ? null : array_values($sections);
    }

    public function editedInV2(): bool
    {
        return $this->sections_source === self::SOURCE_V2;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    protected function clearCache(): void
    {
        // Category layouts may fall back to the default one, so drop all of this tenant's layout keys.
        // After commit, so a request in between cannot cache the old layout under the new generation.
        DB::afterCommit(function (): void {
            HomeTabCache::forgetTenant($this->tenant_id);
            ClientOverview::forgetLiveContent($this->tenant_id);
        });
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
