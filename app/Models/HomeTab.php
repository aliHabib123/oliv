<?php

namespace App\Models;

use App\Services\Home\HomeTabCache;
use App\Services\Overview\ClientOverview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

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
        'sections',
        'sections_source',
        'draft_sections',
        'draft_updated_at',
        'published_at',
        'name',
        'status',
    ];

    protected $casts = [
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

        // Clear cache when what shoppers see changes: on create, delete, and updates that touch
        // more than the draft (draft saves leave /v1/home as it is).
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
     * @return list<array<string, mixed>>|null null when neither is stored
     */
    public function editorSections(): ?array
    {
        $sections = $this->draft_sections ?? $this->sections;

        return $sections === null ? null : array_values($sections);
    }

    /** Card 8.8 badge states: what shoppers see now, unpublished changes, or nothing made yet. */
    public const STATE_PUBLISHED = 'published';

    public const STATE_DRAFT = 'draft';

    public const STATE_NOT_STARTED = 'not_started';

    /**
     * The tab's badge state in the editor: Published (shoppers see it, no changes waiting), Draft changes
     * (changes not published yet, or never published), Not started (nothing made yet).
     */
    public function editorState(): string
    {
        return match (true) {
            $this->hasDraft() => self::STATE_DRAFT,
            $this->isPublished() => self::STATE_PUBLISHED,
            default => self::STATE_NOT_STARTED,
        };
    }

    /** Whether the tab has anything to show or copy (its draft, else its published sections). */
    public function hasContent(): bool
    {
        return ! empty($this->editorSections());
    }

    /** The name clients know it by: "Home" for the one Home screen, else the category's name. */
    public function label(): string
    {
        return $this->category_handle === null ? 'Home' : ($this->category_title ?: 'Untitled category');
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
