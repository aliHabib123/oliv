<?php

namespace App\Services\Home;

use App\Support\LocalizedText;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Maps legacy home blocks ({type, data}; presets and tenants.home_layout) to sections v1
 * (contracts/sections/v1). Blocks that cannot be mapped are skipped and logged.
 * Every theme allows one hero, so consecutive banners become slides of one hero and
 * any other banner becomes a promo_banner.
 */
class LegacyBlockConverter
{
    public const SECTION_VERSION = 1;

    /** The client's default language: plain old text is in it, and every text has it (card 3.18). */
    private string $language = 'en';

    private const LINK_TYPES = ['product', 'category', 'brand'];

    private const MAX_HERO_SLIDES = 10;

    /**
     * @param  array<int|string, mixed>  $blocks
     * @param  array<string, mixed>  $context  Added to log entries (tenant_id, home_tab_id).
     * @param  string  $language  the client's default language (Tenant::defaultLanguage())
     * @return list<array<string, mixed>>
     */
    public function convert(array $blocks, array $context = [], string $language = 'en'): array
    {
        $this->language = $language;
        $sections = [];
        $usedIds = [];
        $position = 0;
        $hasHero = false;
        $openHero = null;

        foreach ($blocks as $key => $block) {
            $position++;
            $type = is_array($block) && is_string($block['type'] ?? null) ? $block['type'] : null;

            if ($type === null || ! is_array($block['data'] ?? null)) {
                $this->skip($context, $position, $type, 'not a {type, data} block');

                continue;
            }

            if ($type === 'banner' && $openHero !== null && count($sections[$openHero]['props']['slides']) < self::MAX_HERO_SLIDES) {
                [$slide, $reason] = $this->heroSlide($block['data']);

                if ($slide === null) {
                    $this->skip($context, $position, $type, $reason);
                } else {
                    $sections[$openHero]['props']['slides'][] = $slide;
                }

                continue;
            }

            [$sectionType, $props, $reason] = $type === 'banner' && $hasHero
                ? ['promo_banner', ...$this->bannerAsPromo($block['data'])]
                : $this->map($type, $block['data']);

            if ($props === null) {
                $this->skip($context, $position, $type, $reason);

                continue;
            }

            $id = $this->sectionId($key, $position, $usedIds);
            $usedIds[$id] = true;

            $sections[] = [
                'id' => $id,
                'type' => $sectionType,
                'version' => self::SECTION_VERSION,
                'visible' => true,
                'props' => $props,
            ];

            $hasHero = $hasHero || $sectionType === 'hero';
            $openHero = $sectionType === 'hero' ? array_key_last($sections) : null;
        }

        return $sections;
    }

    /**
     * @return array{0: ?string, 1: ?array<string, mixed>, 2: ?string}
     */
    private function map(string $type, array $data): array
    {
        return match ($type) {
            'banner' => ['hero', ...$this->hero($data)],
            'category_grid' => ['shop_by_category', ...$this->shopByCategory($data)],
            'product_list' => ['product_rail', ...$this->manualRail($data)],
            'new_releases' => ['product_rail', ...$this->newestRail($data)],
            'promo_card', 'mini_banner' => ['promo_banner', ...$this->promoBanner($data)],
            default => [null, null, 'unknown block type'],
        };
    }

    private function hero(array $data): array
    {
        [$slide, $reason] = $this->heroSlide($data);

        return [$slide === null ? null : ['slides' => [$slide]], $reason];
    }

    private function heroSlide(array $data): array
    {
        $image = $this->image($data['image_url'] ?? null, 'hero');

        if ($image === null) {
            return [null, 'banner has no image'];
        }

        $slide = $this->filled([
            'image' => $image,
            'badge' => $this->text($data['title'] ?? null),
            'subtitle' => $this->text($data['subtitle'] ?? null),
            'link' => $this->link($data),
        ]);

        if (isset($slide['link']) && ($label = $this->text($data['cta_label'] ?? null))) {
            $slide['cta_label'] = $label;
        }

        return [$slide, null];
    }

    private function bannerAsPromo(array $data): array
    {
        return $this->promoBanner(['text' => $data['subtitle'] ?? null, ...array_diff_key($data, ['text' => true, 'url' => true])]);
    }

    private function shopByCategory(array $data): array
    {
        $items = [];

        foreach (is_array($data['categories'] ?? null) ? $data['categories'] : [] as $category) {
            $id = is_array($category) ? $this->string($category['category_id'] ?? $category['category_select_id'] ?? null) : null;
            $title = is_array($category) ? $this->text($category['title'] ?? null) : null;

            if ($id === null || $title === null) {
                continue;
            }

            $items[] = $this->filled([
                'link' => ['type' => 'category', 'value' => $id],
                'title' => $title,
                'image' => $this->image($category['image_url'] ?? null, 'tile'),
            ]);
        }

        if ($items === []) {
            return [null, 'category grid has no category with an id and title'];
        }

        return [$this->filled([
            'title' => $this->text($data['title'] ?? null),
            'items' => array_slice($items, 0, 24),
        ]), null];
    }

    private function manualRail(array $data): array
    {
        $ids = [];

        foreach (is_array($data['products'] ?? null) ? $data['products'] : [] as $product) {
            $id = is_array($product) ? $this->string($product['product_id'] ?? $product['product_select_id'] ?? null) : null;

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        if ($ids === []) {
            return [null, 'product list has no products'];
        }

        $ids = array_slice(array_values($ids), 0, 50);

        return [$this->filled([
            'title' => $this->text($data['title'] ?? null),
            'source' => ['type' => 'manual', 'product_ids' => $ids],
            'limit' => count($ids),
        ]), null];
    }

    private function newestRail(array $data): array
    {
        $limit = is_numeric($data['limit'] ?? null) ? (int) $data['limit'] : 10;

        return [$this->filled([
            'title' => $this->text($data['title'] ?? null),
            'source' => ['type' => 'newest'],
            'limit' => max(1, min(50, $limit)),
        ]), null];
    }

    private function promoBanner(array $data): array
    {
        $image = $this->image($data['image_url'] ?? null, 'banner');

        if ($image === null) {
            return [null, 'promo has no image'];
        }

        $link = $this->link($data) ?? $this->urlLink($data['url'] ?? null);

        $props = $this->filled([
            'image' => $image,
            'title' => $this->text($data['title'] ?? null),
            'text' => $this->text($data['text'] ?? null),
            'link' => $link,
        ]);

        if ($link !== null && ($label = $this->text($data['cta_label'] ?? null))) {
            $props['cta_label'] = $label;
        }

        return [$props, null];
    }

    private function link(array $data): ?array
    {
        $type = $data['cta_target_type'] ?? null;

        if ($type === 'url') {
            return $this->urlLink($data['cta_target_url'] ?? null);
        }

        if (! in_array($type, self::LINK_TYPES, true)) {
            return null;
        }

        $value = $this->string($data['cta_target_id'] ?? $data["cta_target_{$type}_id"] ?? null);

        return $value === null ? null : ['type' => $type, 'value' => $value];
    }

    private function urlLink(mixed $url): ?array
    {
        $url = $this->string($url);

        return $url !== null && preg_match('#^https?://#i', $url) ? ['type' => 'url', 'value' => $url] : null;
    }

    private function image(mixed $value, string $ratio): ?array
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        $path = $this->string($value);

        if ($path === null) {
            return null;
        }

        $url = preg_match('#^https?://#i', $path) ? $path : url(Storage::disk('public')->url($path));

        return ['url' => $url, 'ratio' => $ratio];
    }

    /**
     * Old text is a plain string or {en, ar}; it becomes localized_text. A plain string is in the
     * client's default language; a map without it gets its first text under the default language,
     * so the default language is always there (as the contract requires).
     *
     * @return array<string, string>|null
     */
    private function text(mixed $value): ?array
    {
        $text = LocalizedText::from(is_int($value) ? (string) $value : $value, $this->language);

        if ($text !== null && ! isset($text[$this->language])) {
            $text = [$this->language => reset($text)] + $text;
        }

        return $text;
    }

    private function string(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function filled(array $values): array
    {
        return array_filter($values, fn ($value) => $value !== null);
    }

    private function sectionId(int|string $key, int $position, array $usedIds): string
    {
        $slug = is_string($key) ? Str::limit(preg_replace('/[^a-z0-9]/', '', strtolower($key)), 40, '') : '';
        $id = $slug !== '' ? "sec_{$slug}" : "sec_{$position}";

        return isset($usedIds[$id]) ? "{$id}_{$position}" : $id;
    }

    private function skip(array $context, int $position, ?string $type, ?string $reason): void
    {
        Log::warning('Home layout block skipped in v2 section conversion', [
            ...$context,
            'position' => $position,
            'block_type' => $type,
            'reason' => $reason,
        ]);
    }
}
