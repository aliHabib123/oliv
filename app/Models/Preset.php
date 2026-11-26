<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ready-made home screen tab content a client can start from. Tied to one theme;
 * clients only see presets of their own theme. layout_json holds legacy blocks
 * ({type, data}), converted to sections when a tab starts from one.
 */
class Preset extends Model
{
    protected $fillable = [
        'name',
        'theme_id',
        'style',
        'preview_image',
        'layout_json',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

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
        $themeId = $tenant->theme_id ?? Theme::default()?->id;

        return $query
            ->where('is_active', true)
            ->whereNotNull('layout_json')
            ->where('theme_id', $themeId);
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
