<?php

namespace App\Services\Home;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\Theme;

/**
 * The client's brand colours (portal > Branding: basic.primary_color, basic.secondary_color)
 * applied over its theme's colour tokens, for /v1/home, /v1/app-config and the portal preview.
 *
 *  - primary   -> primary, plus app_bar when the theme draws its app bar in its primary colour;
 *  - secondary -> secondary, plus accent when the theme's accent is its secondary colour.
 *
 * Each overridden background gets a readable on-colour (on_primary, on_app_bar, on_secondary):
 * black or white, whichever contrasts more. A colour that is unset, invalid or equal to the
 * theme's own leaves that token and its on-colour as the theme has them.
 */
class ThemeBranding
{
    /** Brand colour => [token it overrides, its on-colour token] for every token it may override. */
    private const OVERRIDES = [
        'primary_color' => [['primary', 'on_primary'], ['app_bar', 'on_app_bar']],
        'secondary_color' => [['secondary', 'on_secondary'], ['accent', null]],
    ];

    public const BLACK = '#000000';

    public const WHITE = '#FFFFFF';

    /**
     * The client's theme in the themes/v1 contract shape with its brand colours applied,
     * or null when there is no theme at all.
     *
     * @return array<string, mixed>|null
     */
    public static function themeFor(Tenant $tenant): ?array
    {
        $theme = $tenant->theme ?? Theme::default();

        return $theme ? self::apply($theme->toContract(), self::brandColors($tenant)) : null;
    }

    /**
     * @return array{primary_color?: string, secondary_color?: string}
     */
    public static function brandColors(Tenant $tenant): array
    {
        $basic = AppConfiguration::where('tenant_id', $tenant->id)->value('config')['basic'] ?? [];

        return self::fromBasic(is_array($basic) ? $basic : []);
    }

    /**
     * Valid brand colours from config.basic, as #RRGGBB.
     *
     * @return array{primary_color?: string, secondary_color?: string}
     */
    public static function fromBasic(array $basic): array
    {
        $colors = [];

        foreach (array_keys(self::OVERRIDES) as $key) {
            $color = self::normalize($basic[$key] ?? null);

            if ($color !== null) {
                $colors[$key] = $color;
            }
        }

        return $colors;
    }

    /**
     * @param  array<string, mixed>  $theme  themes/v1 contract shape
     * @param  array{primary_color?: string, secondary_color?: string}  $brand
     * @return array<string, mixed>
     */
    public static function apply(array $theme, array $brand): array
    {
        $themeColors = $theme['tokens']['colors'] ?? null;

        if (! is_array($themeColors)) {
            return $theme;
        }

        $colors = $themeColors;

        foreach (self::OVERRIDES as $key => $targets) {
            $brandColor = $brand[$key] ?? null;
            [$base] = $targets[0];

            if ($brandColor === null || $brandColor === self::normalize($themeColors[$base] ?? null)) {
                continue;
            }

            foreach ($targets as $index => [$token, $onToken]) {
                // Tokens after the first only follow when the theme ties them to the base colour.
                if ($index > 0 && (! isset($themeColors[$token]) || self::normalize($themeColors[$token]) !== self::normalize($themeColors[$base]))) {
                    continue;
                }

                $colors[$token] = $brandColor;

                if ($onToken !== null) {
                    $colors[$onToken] = self::onColor($brandColor);
                }
            }
        }

        $theme['tokens']['colors'] = $colors;

        return $theme;
    }

    /**
     * Black or white text for a background, whichever has the higher WCAG contrast ratio.
     */
    public static function onColor(string $background): string
    {
        $luminance = self::luminance($background);

        return (1.05 / ($luminance + 0.05)) >= (($luminance + 0.05) / 0.05) ? self::WHITE : self::BLACK;
    }

    /** WCAG 2 relative luminance of a #RRGGBB colour. */
    public static function luminance(string $hex): float
    {
        $channels = array_map(function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1, 6), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /** #RGB or #RRGGBB (any case, # optional) as #RRGGBB; anything else null. */
    public static function normalize(mixed $color): ?string
    {
        if (! is_string($color) || ! preg_match('/^#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', trim($color), $m)) {
            return null;
        }

        $hex = strlen($m[1]) === 3 ? preg_replace('/(.)/', '$1$1', $m[1]) : $m[1];

        return '#'.strtoupper($hex);
    }
}
