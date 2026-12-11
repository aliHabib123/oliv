<?php

namespace App\Models;

use App\Services\Home\HomeTabCache;
use App\Services\LandingPages\LandingPageCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Theme extends Model
{
    public const DEFAULT_KEY = 'fashion';

    /** Card 6.5 (themes v1.3): steps of tokens.spacing; tokens.section_gap names one of them. */
    public const SPACING_STEPS = ['xs', 'sm', 'md', 'lg', 'xl'];

    /** Keys of tokens.font_weights. */
    public const FONT_WEIGHT_ROLES = ['heading', 'price', 'button'];

    /** Keys of tokens.color_roles; each names one of COLOR_ROLE_KEYS of tokens.colors. */
    public const COLOR_ROLES = ['selected_tab', 'price', 'button'];

    public const COLOR_ROLE_KEYS = ['primary', 'secondary', 'accent', 'text_primary'];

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
            DB::afterCommit(fn () => self::forgetClientCaches($theme->id, $theme->key));
        });
    }

    /**
     * Forget the cached Home and landing pages of every client on this theme (clients with no
     * theme use the default one). Also used by data migrations that write themes directly.
     */
    public static function forgetClientCaches(int $themeId, string $key): void
    {
        $tenantIds = Tenant::where('theme_id', $themeId)
            ->when($key === self::DEFAULT_KEY, fn ($query) => $query->orWhereNull('theme_id'))
            ->pluck('id');

        foreach ($tenantIds as $tenantId) {
            HomeTabCache::forgetTenant($tenantId);
            LandingPageCache::forgetTenant($tenantId);
        }
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class);
    }

    public static function default(): ?self
    {
        return static::where('key', self::DEFAULT_KEY)->first();
    }

    /** Card 6.13: what a client picks at sign-up, by theme key: [industry name, who it suits]. */
    private const INDUSTRIES = [
        'fashion' => ['Fashion and lifestyle', 'Clothing, shoes, accessories, beauty, home and gifts.'],
        'grocery' => ['Food and grocery', 'Supermarkets, fresh food, drinks and everyday essentials.'],
    ];

    /** The industry name the sign-up Template step shows (one per theme); a new theme shows its own name until it is listed above. */
    public function industryLabel(): string
    {
        return self::INDUSTRIES[$this->key][0] ?? $this->name;
    }

    /** One line on the kind of store this industry suits. */
    public function industryHint(): ?string
    {
        return self::INDUSTRIES[$this->key][1] ?? null;
    }

    /**
     * The name clients see (card 3.22): "Template 1", "Template 2", … in the order themes were
     * added. Theme names ("Fashion", "Grocery") are staff-facing only; a client's store isn't
     * labelled by industry. New themes are appended, so existing labels never shift.
     */
    public function clientLabel(): string
    {
        // A theme added since the labels were read this request falls back to its own count.
        return self::clientLabels()[$this->id]
            ?? 'Template '.static::query()->where('id', '<=', $this->id)->count();
    }

    /**
     * Every theme's client label, read once per request.
     *
     * @return array<int, string> theme id => "Template N"
     */
    public static function clientLabels(): array
    {
        return once(fn (): array => static::query()->orderBy('id')->pluck('id')
            ->values()
            ->mapWithKeys(fn (int $id, int $index): array => [$id => 'Template '.($index + 1)])
            ->all());
    }

    /**
     * Card 6.5: the Design system values (spacing scale, section gap, font weights, colour roles)
     * written into the tokens. The three v1.3 keys sit right after spacing, where the contract
     * fixtures have them; every other token is kept as it was.
     *
     * @param  array{spacing: array<string, int|float>, section_gap: string, font_weights: array<string, int>, color_roles: array<string, string>}  $values
     */
    public function applyDesignSystem(array $values): void
    {
        $tokens = $this->tokens ?? [];
        $tokens['spacing'] = [...($tokens['spacing'] ?? []), ...$values['spacing']];
        unset($tokens['section_gap'], $tokens['font_weights'], $tokens['color_roles']);

        $designSystem = [
            'section_gap' => $values['section_gap'],
            'font_weights' => array_map('intval', array_intersect_key(
                array_replace(array_flip(self::FONT_WEIGHT_ROLES), $values['font_weights']),
                array_flip(self::FONT_WEIGHT_ROLES),
            )),
            'color_roles' => array_intersect_key(
                array_replace(array_flip(self::COLOR_ROLES), $values['color_roles']),
                array_flip(self::COLOR_ROLES),
            ),
        ];

        $at = array_search('spacing', array_keys($tokens), true) + 1;

        $this->tokens = array_slice($tokens, 0, $at, true) + $designSystem + array_slice($tokens, $at, null, true);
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
