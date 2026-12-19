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
     * (changes not published yet, never published, or published but not shown: publishing shows it), Not
     * started (nothing made yet). "Published" is isLive(), the rule HomeLayoutSwitch counts by.
     */
    public function editorState(): string
    {
        return match (true) {
            $this->hasDraft() => self::STATE_DRAFT,
            $this->isLive() => self::STATE_PUBLISHED,
            $this->isPublished() => self::STATE_DRAFT,
            default => self::STATE_NOT_STARTED,
        };
    }

    /** Card 8.8 QA: shoppers see this tab: it is published and shown (status active). */
    public function isLive(): bool
    {
        return $this->isPublished() && $this->status === 'active';
    }

    /** Tabs shoppers see: published and shown. */
    public function scopeLive($query)
    {
        return $query->where('status', 'active')->whereNotNull('published_at');
    }

    /**
     * Card 8.8 QA: the client's tab for each of these top-level categories, matched by collection id first
     * (a collection renamed in Shopify keeps its id, its handle changes) and by handle second (a collection
     * deleted and made again keeps its handle, its id changes). Each tab is used once.
     *
     * @param  list<array{handle: string, title?: string, gid: string|null}>  $categories
     * @return array<string, self> category handle => tab
     */
    public static function forTopCategories(int $tenantId, array $categories): array
    {
        if ($categories === []) {
            return [];
        }

        $tabs = self::where('tenant_id', $tenantId)->whereNotNull('category_handle')->get();
        $byGid = $tabs->filter(fn (self $tab): bool => filled($tab->category_gid))->keyBy('category_gid');
        $byHandle = $tabs->keyBy('category_handle');
        $used = [];
        $found = [];

        // Ids first for every category, so a handle can't take a tab another category owns by id.
        foreach ($categories as $category) {
            $tab = filled($category['gid'] ?? null) ? $byGid->get($category['gid']) : null;

            if ($tab !== null && ! isset($used[$tab->id])) {
                $found[$category['handle']] = $tab;
                $used[$tab->id] = true;
            }
        }

        foreach ($categories as $category) {
            $tab = $found[$category['handle']] ?? $byHandle->get($category['handle']);

            if ($tab !== null && ! isset($found[$category['handle']]) && ! isset($used[$tab->id])) {
                $found[$category['handle']] = $tab;
                $used[$tab->id] = true;
            }
        }

        return $found;
    }

    /** @param  array{handle: string, title?: string, gid: string|null}  $category */
    public static function forTopCategory(int $tenantId, array $category): ?self
    {
        return self::forTopCategories($tenantId, [$category])[$category['handle']] ?? null;
    }

    /**
     * Keeps the tab's category details as the store has them now (handle, id, name), so /v1/home?category=
     * finds it. A stale tab still holding the handle gives it up (it keeps its content; staff see it).
     *
     * @param  array{handle: string, title?: string, gid: string|null}  $category
     */
    public function followCategory(array $category): void
    {
        if ($this->category_handle !== $category['handle']) {
            self::where('tenant_id', $this->tenant_id)
                ->where('category_handle', $category['handle'])
                ->whereKeyNot($this->id)
                ->get()
                ->each(fn (self $stale) => $stale->forceFill(['category_handle' => $stale->category_handle.'--'.$stale->id])->save());
        }

        $this->forceFill(array_filter([
            'category_handle' => $category['handle'],
            'category_gid' => $category['gid'] ?? null,
            'category_title' => $category['title'] ?? null,
        ], fn (mixed $value): bool => filled($value)));

        if ($this->isDirty()) {
            $this->save();
        }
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
