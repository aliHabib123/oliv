<?php

namespace App\Models;

use App\Services\LandingPages\LandingPageCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An event landing page (card 3.21), served at GET /v1/landing-pages/{handle} and opened from
 * links {type: landing_page, value: handle}.
 *
 * Content (title, banner, sections, product_scope, starts_at, ends_at, countries) has two copies: the
 * published columns shoppers see, and `draft`, the editor's unpublished copy with the same keys
 * (LandingPagePublisher). Text is a language map (LocalizedText), images are disk paths
 * (StoredImage), dates are UTC.
 *
 * product_scope is {categories: [category collection ids], brands: [brand ids]}, as stored in
 * category and brand links; it stays on the server (the API serves only the chips).
 *
 * countries (card 9.3, CountryTargeting) limits the page to some of the client's countries; empty
 * is all countries. It stays on the server too: other countries get the page's 404.
 */
class LandingPage extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_UNPUBLISHED = 'unpublished';

    public const HANDLE_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    public const HANDLE_MAX = 64;

    /** Keys of the content document (draft and published). */
    public const CONTENT_KEYS = ['title', 'banner', 'sections', 'product_scope', 'starts_at', 'ends_at', 'countries'];

    protected $fillable = [
        'tenant_id',
        'handle',
        'title',
        'banner',
        'sections',
        'product_scope',
        'starts_at',
        'ends_at',
        'countries',
        'status',
        'published_at',
        'draft',
        'draft_updated_at',
    ];

    protected $casts = [
        'title' => 'array',
        'banner' => 'array',
        'sections' => 'array',
        'product_scope' => 'array',
        'countries' => 'array',
        'draft' => 'array',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'published_at' => 'datetime',
        'draft_updated_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
    ];

    /** Columns shoppers never see: saving only these leaves the app's cache alone. */
    private const DRAFT_COLUMNS = ['draft', 'draft_updated_at', 'updated_at'];

    protected static function booted(): void
    {
        static::created(fn (LandingPage $page) => $page->clearCache());

        static::updated(function (LandingPage $page) {
            if (array_diff(array_keys($page->getChanges()), self::DRAFT_COLUMNS) !== []) {
                $page->clearCache();
            }
        });

        static::deleted(fn (LandingPage $page) => $page->clearCache());
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function hasDraft(): bool
    {
        return $this->draft !== null;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function wasEverPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * Published and inside its dates: what GET /v1/landing-pages/{handle} serves.
     */
    public function isLive(?Carbon $at = null): bool
    {
        $at ??= Carbon::now();

        return $this->isPublished()
            && ($this->starts_at === null || $this->starts_at->lte($at))
            && ($this->ends_at === null || $this->ends_at->gt($at));
    }

    /**
     * The published content as a document: dates as the contract's UTC strings.
     *
     * @return array{title: ?array, banner: ?array, sections: list<array>, product_scope: array{categories: list<string>, brands: list<string>}, starts_at: ?string, ends_at: ?string, countries: list<string>}
     */
    public function publishedContent(): array
    {
        return [
            'title' => $this->title,
            'banner' => $this->banner,
            'sections' => array_values($this->sections ?? []),
            'product_scope' => self::productScope($this->product_scope),
            'starts_at' => $this->starts_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'ends_at' => $this->ends_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'countries' => array_values($this->countries ?? []),
        ];
    }

    /**
     * What the editor opens: the draft when there is one, else the published content.
     *
     * @return array<string, mixed>
     */
    public function editorContent(): array
    {
        if (! $this->hasDraft()) {
            return $this->publishedContent();
        }

        $draft = array_intersect_key($this->draft, array_flip(self::CONTENT_KEYS)) + array_fill_keys(self::CONTENT_KEYS, null);
        $draft['sections'] = array_values($draft['sections'] ?? []);
        $draft['product_scope'] = self::productScope($draft['product_scope']);
        $draft['countries'] = is_array($draft['countries']) ? $draft['countries'] : [];

        return $draft;
    }

    /**
     * @return array{categories: list<string>, brands: list<string>}
     */
    public static function productScope(mixed $scope): array
    {
        $list = fn (mixed $ids): array => array_values(array_unique(array_filter(
            is_array($ids) ? array_map(fn ($id) => is_string($id) ? trim($id) : '', $ids) : [],
            fn (string $id) => $id !== '',
        )));

        return [
            'categories' => $list(is_array($scope) ? ($scope['categories'] ?? []) : []),
            'brands' => $list(is_array($scope) ? ($scope['brands'] ?? []) : []),
        ];
    }

    public function scopeForTenant($query, Tenant|int $tenant)
    {
        return $query->where('tenant_id', $tenant instanceof Tenant ? $tenant->id : $tenant);
    }

    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    protected function clearCache(): void
    {
        // After commit, so a request in between cannot cache the old page under the new generation.
        DB::afterCommit(fn () => LandingPageCache::forgetTenant($this->tenant_id));
    }
}
