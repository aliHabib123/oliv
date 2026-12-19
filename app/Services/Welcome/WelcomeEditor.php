<?php

namespace App\Services\Welcome;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use Illuminate\Support\Str;

/**
 * Moves welcome screens between the welcome/v1 document (contracts/welcome/v1) and the
 * Welcome screens editor, and works out what a preset switch keeps and drops.
 *
 * Editor screens use the document's field names (image, title, text, button_label, items),
 * so the form's state paths are data.screens.{n}.{field}. Images in the editor are the
 * raw file-upload state ({url: [key => file]}); they are moved as-is, never read, so an
 * image uploaded but not saved yet survives a switch too.
 */
class WelcomeEditor
{
    public const SLIDES = 3;

    public const MIN_BENEFITS = 3;

    public const MAX_BENEFITS = 6;

    /** Client-facing preset names. */
    public const PRESET_LABELS = [
        'single_hero' => 'Single screen',
        'carousel' => 'Three slides',
        'benefits' => 'Benefits list',
    ];

    /**
     * Editor state (screens) for a stored document. Optional fields missing from the
     * document come back empty (the button label with its built-in text in the client's languages).
     *
     * @param  array<string, mixed>  $welcome
     * @return list<array<string, mixed>>
     */
    public static function toEditor(array $welcome, ?Tenant $tenant = null): array
    {
        $preset = $welcome['preset'] ?? null;

        if (! in_array($preset, WelcomeScreens::PRESETS, true)) {
            return [];
        }

        $stored = array_values(array_filter(is_array($welcome['screens'] ?? null) ? $welcome['screens'] : [], 'is_array'));
        $screens = [];

        foreach (range(0, self::screenCount($preset) - 1) as $index) {
            $screen = self::blankScreen($preset, $tenant);
            $from = $stored[$index] ?? [];

            foreach (['title', 'text', 'button_label'] as $key) {
                if (array_key_exists($key, $screen) && is_array($from[$key] ?? null)) {
                    $screen[$key] = $from[$key];
                }
            }

            if (is_array($from['image'] ?? null)) {
                $screen['image'] = $from['image'];
            }

            // Card 9.4: pictures per language stay with the screen.
            if (is_array($from[StoredImage::PICTURES_BY_LANGUAGE] ?? null)) {
                $screen[StoredImage::PICTURES_BY_LANGUAGE] = $from[StoredImage::PICTURES_BY_LANGUAGE];
            }

            if ($preset === 'benefits') {
                $items = array_values(array_filter(is_array($from['items'] ?? null) ? $from['items'] : [], 'is_array'));
                $screen['items'] = self::padItems(array_map(fn (array $item): array => [
                    'icon' => in_array($item['icon'] ?? null, WelcomeScreens::ICONS, true) ? $item['icon'] : WelcomeScreens::DEFAULT_ICON,
                    'title' => is_array($item['title'] ?? null) ? $item['title'] : null,
                    'text' => is_array($item['text'] ?? null) ? $item['text'] : null,
                ], array_slice($items, 0, self::MAX_BENEFITS)));
            }

            $screens[] = $screen;
        }

        return $screens;
    }

    /**
     * The welcome/v1 document for the editor's validated (dehydrated) state. Optional
     * fields left empty are left out; required ones stay null so validation names them.
     *
     * @param  array<int|string, mixed>  $screens
     * @return array<string, mixed>
     */
    public static function toDocument(bool $enabled, string $preset, array $screens): array
    {
        $document = [];

        foreach (array_slice(array_values(array_filter($screens, 'is_array')), 0, self::screenCount($preset)) as $screen) {
            // Card 9.4 QA: pictures per language only next to the screen's image (the editor asks for it first).
            $pictures = is_array($screen[StoredImage::PICTURES_BY_LANGUAGE] ?? null) && $screen[StoredImage::PICTURES_BY_LANGUAGE] !== [] && is_array($screen['image'] ?? null)
                ? [StoredImage::PICTURES_BY_LANGUAGE => $screen[StoredImage::PICTURES_BY_LANGUAGE]]
                : [];

            $document[] = $pictures + match ($preset) {
                'single_hero' => [
                    'image' => $screen['image'] ?? null,
                    'title' => $screen['title'] ?? null,
                    'text' => $screen['text'] ?? null,
                    'button_label' => $screen['button_label'] ?? null,
                ],
                'carousel' => [
                    'image' => $screen['image'] ?? null,
                    'title' => $screen['title'] ?? null,
                    'text' => $screen['text'] ?? null,
                ],
                'benefits' => array_filter([
                    'image' => $screen['image'] ?? null,
                    'title' => $screen['title'] ?? null,
                    'text' => $screen['text'] ?? null,
                    'items' => array_map(fn (array $item): array => array_filter([
                        'icon' => $item['icon'] ?? WelcomeScreens::DEFAULT_ICON,
                        'title' => $item['title'] ?? null,
                        'text' => $item['text'] ?? null,
                    ], fn ($value, string $key) => $value !== null || $key === 'title', ARRAY_FILTER_USE_BOTH), array_values(array_filter(is_array($screen['items'] ?? null) ? $screen['items'] : [], 'is_array'))),
                ], fn ($value, string $key) => $value !== null || $key !== 'image', ARRAY_FILTER_USE_BOTH),
            };
        }

        return ['version' => 1, 'enabled' => $enabled, 'preset' => $preset, 'screens' => $document];
    }

    /**
     * Card 9.4 QA: the keys of the editor screens (validated state) that have pictures per language but no
     * image of their own; shoppers in the other languages would have nothing to fall back to.
     *
     * @param  array<int|string, mixed>  $screens
     * @return list<int|string>
     */
    public static function picturesWithoutImage(array $screens): array
    {
        return array_keys(array_filter($screens, fn (mixed $screen): bool => is_array($screen)
            && is_array($screen[StoredImage::PICTURES_BY_LANGUAGE] ?? null) && $screen[StoredImage::PICTURES_BY_LANGUAGE] !== []
            && ! is_array($screen['image'] ?? null)));
    }

    /**
     * Editor screens for a new preset, built from the current ones: images, titles and texts
     * move to the place that fits them in the new preset. Returns what can't move (and
     * would be lost on save), for the client, in screen order.
     *
     * - Single screen and the benefits screen share image, title and text with slide 1.
     * - Slides 2 and 3 become benefits (title and text; their images can't come along), and
     *   the first two benefits become slides 2 and 3 (without their icons).
     * - The button label exists only on the single screen.
     *
     * @param  list<array<string, mixed>>  $screens  current editor screens (raw state)
     * @return array{screens: list<array<string, mixed>>, dropped: list<string>}
     */
    public static function switchPreset(?string $from, string $to, array $screens, ?Tenant $tenant = null): array
    {
        $screens = array_values(array_filter($screens, 'is_array'));

        if (! in_array($from, WelcomeScreens::PRESETS, true) || $screens === []) {
            return ['screens' => self::blankScreens($to, $tenant), 'dropped' => []];
        }

        if ($from === $to) {
            return ['screens' => $screens, 'dropped' => []];
        }

        $language = $tenant?->defaultLanguage() ?? ClientLanguages::fallback();

        // The content in reading order: the first screen, then the parts after it.
        $first = $screens[0];
        $rest = [];
        $dropped = [];

        if ($from === 'carousel') {
            foreach (array_slice($screens, 1, self::SLIDES - 1) as $offset => $slide) {
                $rest[] = ['label' => 'Slide '.($offset + 2), 'image' => $slide['image'] ?? null, 'title' => $slide['title'] ?? null, 'text' => $slide['text'] ?? null, 'icon' => null];
            }
        }

        if ($from === 'benefits') {
            foreach (array_values(array_filter(is_array($first['items'] ?? null) ? $first['items'] : [], 'is_array')) as $index => $item) {
                $rest[] = ['label' => self::benefitLabel($index, $item, $language), 'image' => null, 'title' => $item['title'] ?? null, 'text' => $item['text'] ?? null, 'icon' => $item['icon'] ?? null];
            }
        }

        $rest = array_values(array_filter($rest, fn (array $part): bool => self::hasImage($part['image']) || self::hasText($part['title']) || self::hasText($part['text'])));

        $target = self::blankScreens($to, $tenant);
        $target[0]['image'] = $first['image'] ?? $target[0]['image'];
        // Card 9.4: the first screen's pictures per language move with its image.
        $target[0][StoredImage::PICTURES_BY_LANGUAGE] = $first[StoredImage::PICTURES_BY_LANGUAGE] ?? null;
        $target[0]['title'] = $first['title'] ?? null;
        $target[0]['text'] = $first['text'] ?? null;

        if ($from === 'single_hero' && $to !== 'single_hero' && self::hasText($first['button_label'] ?? null) && ! self::isDefaultButtonLabel($first['button_label'] ?? null, $tenant)) {
            $dropped[] = 'The button label';
        }

        if ($to === 'single_hero') {
            foreach ($rest as $part) {
                $dropped[] = $part['label'];
            }
        }

        if ($to === 'carousel') {
            $movedIcons = false;

            foreach ($rest as $index => $part) {
                if ($index >= self::SLIDES - 1) {
                    $dropped[] = $part['label'];

                    continue;
                }

                $target[$index + 1]['title'] = $part['title'];
                $target[$index + 1]['text'] = $part['text'];
                $movedIcons = $movedIcons || ($part['icon'] !== null && $part['icon'] !== WelcomeScreens::DEFAULT_ICON);
            }

            if ($movedIcons) {
                $dropped[] = 'The icons of the benefits that become slides 2 and 3';
            }
        }

        if ($to === 'benefits') {
            $items = [];

            foreach ($rest as $part) {
                if (self::hasImage($part['image'])) {
                    $dropped[] = $part['label'].' image';
                }

                $items[] = ['icon' => WelcomeScreens::DEFAULT_ICON, 'title' => $part['title'], 'text' => $part['text']];
            }

            $target[0]['items'] = self::padItems($items);
        }

        return ['screens' => $target, 'dropped' => $dropped];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function blankScreens(string $preset, ?Tenant $tenant = null): array
    {
        return array_map(fn () => self::blankScreen($preset, $tenant), range(1, self::screenCount($preset)));
    }

    /**
     * @return array<string, mixed>
     */
    public static function blankScreen(string $preset, ?Tenant $tenant = null): array
    {
        return match ($preset) {
            'single_hero' => ['image' => null, 'title' => null, 'text' => null, 'button_label' => self::defaultButtonLabel($tenant)],
            'benefits' => ['image' => null, 'title' => null, 'text' => null, 'items' => self::padItems([])],
            default => ['image' => null, 'title' => null, 'text' => null],
        };
    }

    public static function screenCount(string $preset): int
    {
        return $preset === 'carousel' ? self::SLIDES : 1;
    }

    /**
     * The single screen's starting button label ("Get started") in the client's languages
     * (ClientLanguages::builtInText); English only without a client.
     *
     * @return array<string, string>
     */
    public static function defaultButtonLabel(?Tenant $tenant = null): array
    {
        return ClientLanguages::builtInText('storefront.welcome.button_label', $tenant ?? new Tenant);
    }

    /** Whether a button label is the starting one (in any order of languages). */
    public static function isDefaultButtonLabel(mixed $label, ?Tenant $tenant = null): bool
    {
        $label = LocalizedText::clean($label) ?? [];
        $default = self::defaultButtonLabel($tenant);
        ksort($label);
        ksort($default);

        return $label === $default;
    }

    public static function hasText(mixed $text): bool
    {
        if (is_string($text)) {
            return trim($text) !== '';
        }

        return LocalizedText::clean($text) !== null;
    }

    public static function hasImage(mixed $image): bool
    {
        $url = is_array($image) ? ($image['url'] ?? null) : $image;

        if (is_array($url)) {
            return collect($url)->contains(fn ($file): bool => is_object($file) || (is_string($file) && trim($file) !== ''));
        }

        return is_object($url) || (is_string($url) && trim($url) !== '');
    }

    /**
     * At least MIN_BENEFITS items, keyed like a repeater's items.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, mixed>>
     */
    private static function padItems(array $items): array
    {
        while (count($items) < self::MIN_BENEFITS) {
            $items[] = ['icon' => WelcomeScreens::DEFAULT_ICON, 'title' => null, 'text' => null];
        }

        $keyed = [];

        foreach (array_slice($items, 0, self::MAX_BENEFITS) as $item) {
            $keyed[(string) Str::uuid()] = $item;
        }

        return $keyed;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function benefitLabel(int $index, array $item, string $language): string
    {
        $title = LocalizedText::pick($item['title'] ?? null, $language);

        return 'Benefit '.($index + 1).(is_string($title) && trim($title) !== '' ? ' ('.Str::limit(trim($title), 40).')' : '');
    }
}
