<?php

namespace App\Models;

use App\Enums\HomeLayoutMode;
use App\Services\Home\HomeTabCache;
use App\Services\LandingPages\LandingPageCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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
        'industry_name',
        'industry_examples',
        'top_category_examples',
        'industry_icon',
        'industry_image',
        'sort_order',
        'default_home_layout_mode',
    ];

    /** Attributes the app reads (toContract); only a change to one of them changes what clients' apps get. */
    private const CONTRACT_ATTRIBUTES = ['key', 'version', 'name', 'tokens', 'image_ratios', 'allowed_sections', 'default_order'];

    /**
     * Card 8.4: icons staff can give an industry (Heroicons outline set, bundled with the portal),
     * shown on the industry cards of the template picker when the industry has no image.
     */
    public const INDUSTRY_ICONS = [
        'heroicon-o-shopping-bag' => 'Shopping bag',
        'heroicon-o-shopping-cart' => 'Shopping cart',
        'heroicon-o-building-storefront' => 'Shop front',
        'heroicon-o-sparkles' => 'Sparkles (beauty)',
        'heroicon-o-heart' => 'Heart (health)',
        'heroicon-o-home-modern' => 'House (home and living)',
        'heroicon-o-device-phone-mobile' => 'Phone (electronics)',
        'heroicon-o-computer-desktop' => 'Computer',
        'heroicon-o-gift' => 'Gift',
        'heroicon-o-cake' => 'Cake (bakery and sweets)',
        'heroicon-o-beaker' => 'Beaker (pharmacy)',
        'heroicon-o-book-open' => 'Book',
        'heroicon-o-puzzle-piece' => 'Puzzle piece (toys)',
        'heroicon-o-face-smile' => 'Smile (kids)',
        'heroicon-o-musical-note' => 'Music',
        'heroicon-o-paint-brush' => 'Paint brush (art)',
        'heroicon-o-wrench-screwdriver' => 'Tools',
        'heroicon-o-truck' => 'Truck',
        'heroicon-o-sun' => 'Sun (outdoor)',
        'heroicon-o-star' => 'Star',
    ];

    public const DEFAULT_INDUSTRY_ICON = 'heroicon-o-building-storefront';

    protected $casts = [
        'version' => 'integer',
        'tokens' => 'array',
        'image_ratios' => 'array',
        'allowed_sections' => 'array',
        'default_order' => 'array',
        'sort_order' => 'integer',
        'top_category_examples' => 'array',
        'default_home_layout_mode' => HomeLayoutMode::class,
    ];

    protected static function booted(): void
    {
        static::updated(function (Theme $theme): void {
            // Card 8.4: the industry name, examples, icon and order are portal-only. Card 8.7: the
            // default Home layout is served as /v1/home home_layout to clients that haven't chosen one.
            if (! $theme->wasChanged([...self::CONTRACT_ATTRIBUTES, 'default_home_layout_mode'])) {
                return;
            }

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

    public function presets(): HasMany
    {
        return $this->hasMany(Preset::class);
    }

    public static function default(): ?self
    {
        return static::where('key', self::DEFAULT_KEY)->first();
    }

    /** Card 8.4: industries in the order staff set on Industries. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /** The industry name clients see (card 8.4: set by staff on Industries); the theme's own name until one is set. */
    public function industryLabel(): string
    {
        return filled($this->industry_name) ? $this->industry_name : $this->name;
    }

    /** Examples of the stores this industry suits ("Clothing, shoes, accessories"). */
    public function industryHint(): ?string
    {
        return filled($this->industry_examples) ? $this->industry_examples : null;
    }

    /**
     * Card 8.7: a few typical top-level categories of this industry, as a client would name them
     * ("Men, Women and Kids"), set by staff on Industries. Null when none are set.
     */
    public function topCategoryExamples(): ?string
    {
        $examples = array_values(array_filter(
            array_map(fn (mixed $example): string => is_string($example) ? trim($example) : '', (array) $this->top_category_examples),
            fn (string $example): bool => $example !== '',
        ));

        return match (count($examples)) {
            0 => null,
            1 => $examples[0],
            default => implode(', ', array_slice($examples, 0, -1)).' and '.end($examples),
        };
    }

    /** The industry's icon (a Heroicon name); a shop front until staff pick one. */
    public function industryIcon(): string
    {
        return array_key_exists((string) $this->industry_icon, self::INDUSTRY_ICONS) ? $this->industry_icon : self::DEFAULT_INDUSTRY_ICON;
    }

    /** The industry's picture, shown instead of the icon when staff uploaded one. */
    public function industryImageUrl(): ?string
    {
        return filled($this->industry_image) ? Storage::disk('public')->url($this->industry_image) : null;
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
