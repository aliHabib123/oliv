<?php

namespace App\Models;

use App\Services\Home\LegacyBlockConverter;
use App\Services\Home\StarterHome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ready-made home screen tab content a client can start from (shown to clients as a "template").
 * Tied to one theme; clients only see presets of their own theme. Content is either
 * layout_json, legacy blocks ({type, data}) converted to sections when a tab starts from one
 * (what staff build in the preset editor), or `sections`, the starter content of card 6.13:
 * sections v1 whose lists fill from the client's own store (App\Services\Home\StarterHome).
 * layout_json wins when both are set.
 */
class Preset extends Model
{
    /** Card 8.4: the most active templates an industry may have (the picker shows them side by side). */
    public const MAX_ACTIVE_PER_THEME = 3;

    protected $fillable = [
        'name',
        'description',
        'best_for',
        'theme_id',
        'style',
        'preview_image',
        'layout_json',
        'sections',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sections' => 'array',
    ];

    /** Active templates of a theme, other than $except (the one being edited). */
    public static function activeCountForTheme(int $themeId, ?int $except = null): int
    {
        return static::query()
            ->where('theme_id', $themeId)
            ->where('is_active', true)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->count();
    }

    public function theme(): BelongsTo
    {
        return $this->belongsTo(Theme::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Active presets with content for the given theme (the default theme when the client has none).
     */
    public function scopeAvailableFor(Builder $query, Tenant $tenant): Builder
    {
        return $query->availableForTheme($tenant->theme_id ?? Theme::default()?->id);
    }

    /** Active presets with content for a theme (sign-up lists them for every theme). */
    public function scopeAvailableForTheme(Builder $query, ?int $themeId): Builder
    {
        return $query->availableForThemes([$themeId]);
    }

    /**
     * The same for several themes at once (card 8.2: the Branding picker, in one query).
     *
     * @param  list<int|null>  $themeIds
     */
    public function scopeAvailableForThemes(Builder $query, array $themeIds): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $content) => $content->whereNotNull('layout_json')->orWhereNotNull('sections'))
            ->whereIn('theme_id', array_values(array_filter($themeIds, fn ($id) => $id !== null)));
    }

    /**
     * Sections a tab starts from: the legacy blocks converted, else the starter sections as stored
     * (still carrying their collection placeholders; StarterHome fills them).
     *
     * @return list<array<string, mixed>>|null null when the preset has no content
     */
    public function startingSections(Tenant $tenant): ?array
    {
        if (($blocks = $this->blocks()) !== null && ($blocks !== [] || empty($this->sections))) {
            return array_values(app(LegacyBlockConverter::class)->convert($blocks, ['tenant_id' => $tenant->id], $tenant->defaultLanguage()));
        }

        return is_array($this->sections) && $this->sections !== [] ? app(StarterHome::class)->sectionsFor($tenant, $this) : null;
    }

    /**
     * @return array<int|string, mixed>|null Legacy blocks, or null when layout_json is not a JSON array.
     */
    public function blocks(): ?array
    {
        $decoded = json_decode((string) $this->layout_json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
