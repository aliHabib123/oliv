<?php

namespace App\Services\Home;

use Illuminate\Support\Carbon;

/**
 * Best-effort reverse of LegacyBlockConverter: writes v2 sections as legacy
 * /v1/home-layout blocks ({type, data}) so app builds that still read
 * /v1/home-layout keep showing what the client edits in the v2 editor.
 *
 * What old builds can't show is left out: hidden or expired sections, announcement
 * bars, shop by brand, product rows filled from a collection/category/brand, and
 * Arabic text (legacy blocks hold one string, so English is used).
 *
 * Ids go back through $decodeId (IdCodec::decode for the client's platform). Category
 * links already hold the category's collection id, which is what old builds open.
 * Grids with an automatic source must be resolved first (GridSourceResolver).
 */
class LegacyBlockWriter
{
    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  (callable(string): string)|null  $decodeId
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    public function write(array $sections, ?callable $decodeId = null, ?Carbon $now = null): array
    {
        $decodeId ??= fn (string $id) => $id;
        $now ??= Carbon::now();

        $blocks = [];

        foreach ($sections as $section) {
            if (($section['visible'] ?? false) !== true || $this->hasEnded($section['schedule'] ?? null, $now)) {
                continue;
            }

            $props = is_array($section['props'] ?? null) ? $section['props'] : [];

            array_push($blocks, ...match ($section['type'] ?? null) {
                'hero' => array_map(fn (array $slide) => $this->banner($slide, $decodeId), array_values($props['slides'] ?? [])),
                'promo_banner' => [$this->promo($props, $decodeId)],
                'banner_pair' => array_map(fn (array $item) => $this->promo($item, $decodeId), array_values($props['items'] ?? [])),
                'shop_by_category' => [$this->categoryGrid($props, $decodeId)],
                'product_rail' => [$this->productRail($props, $decodeId)],
                default => [],
            });
        }

        return array_values(array_filter($blocks));
    }

    private function banner(array $slide, callable $decodeId): ?array
    {
        if (! isset($slide['image']['url'])) {
            return null;
        }

        return ['type' => 'banner', 'data' => array_filter([
            'title' => $this->text($slide['badge'] ?? $slide['title'] ?? null),
            'subtitle' => $this->text($slide['subtitle'] ?? null),
            'image_url' => $slide['image']['url'],
            'cta_label' => isset($slide['link']) ? $this->text($slide['cta_label'] ?? null) : null,
            ...$this->target($slide['link'] ?? null, $decodeId),
        ], fn ($value) => $value !== null)];
    }

    /**
     * Promo banners and banner pair items: a promo card when there is text, else a mini banner.
     */
    private function promo(array $props, callable $decodeId): ?array
    {
        if (! isset($props['image']['url'])) {
            return null;
        }

        $link = $props['link'] ?? null;
        $title = $this->text($props['title'] ?? null);
        $text = $this->text($props['text'] ?? null);

        if ($title === null && $text === null && ($link === null || $link['type'] === 'url')) {
            return ['type' => 'mini_banner', 'data' => array_filter([
                'image_url' => $props['image']['url'],
                'url' => $link['value'] ?? null,
            ], fn ($value) => $value !== null)];
        }

        return ['type' => 'promo_card', 'data' => array_filter([
            'image_url' => $props['image']['url'],
            'title' => $title,
            'text' => $text,
            'cta_label' => $link !== null ? $this->text($props['cta_label'] ?? null) : null,
            'url' => ($link['type'] ?? null) === 'url' ? $link['value'] : null,
            ...$this->target($link, $decodeId),
        ], fn ($value) => $value !== null)];
    }

    private function categoryGrid(array $props, callable $decodeId): ?array
    {
        $categories = [];

        foreach ($props['items'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $target = $this->target($item['link'] ?? null, $decodeId);

            if (($target['cta_target_id'] ?? null) === null) {
                continue;
            }

            $categories[] = array_filter([
                'title' => $this->text($item['title'] ?? null),
                'category_id' => $target['cta_target_id'],
                'image_url' => $item['image']['url'] ?? null,
            ], fn ($value) => $value !== null);
        }

        return $categories === [] ? null : ['type' => 'category_grid', 'data' => array_filter([
            'title' => $this->text($props['title'] ?? null),
            'categories' => $categories,
        ], fn ($value) => $value !== null)];
    }

    private function productRail(array $props, callable $decodeId): ?array
    {
        $source = $props['source'] ?? [];
        $title = $this->text($props['title'] ?? null);

        return match ($source['type'] ?? null) {
            'newest' => ['type' => 'new_releases', 'data' => array_filter([
                'title' => $title,
                'limit' => (int) ($props['limit'] ?? 10),
            ], fn ($value) => $value !== null)],
            'manual' => ['type' => 'product_list', 'data' => array_filter([
                'title' => $title,
                'products' => array_map(
                    fn (string $id) => ['product_id' => $decodeId($id)],
                    array_slice($source['product_ids'] ?? [], 0, (int) ($props['limit'] ?? 50)),
                ),
            ], fn ($value) => $value !== null)],
            default => null,
        };
    }

    /**
     * Legacy cta_target_* fields for a link. Collections open as categories in old builds.
     *
     * @return array<string, string|null>
     */
    private function target(?array $link, callable $decodeId): array
    {
        if ($link === null || ! isset($link['type'], $link['value'])) {
            return [];
        }

        return match ($link['type']) {
            'url' => ['cta_target_type' => 'url', 'cta_target_url' => $link['value']],
            'product' => ['cta_target_type' => 'product', 'cta_target_id' => $decodeId($link['value'])],
            'brand' => ['cta_target_type' => 'brand', 'cta_target_id' => $decodeId($link['value'])],
            'collection' => ['cta_target_type' => 'category', 'cta_target_id' => $decodeId($link['value'])],
            'category' => ['cta_target_type' => 'category', 'cta_target_id' => $decodeId($link['value'])],
            default => [],
        };
    }

    private function text(mixed $value): ?string
    {
        $en = is_array($value) ? ($value['en'] ?? null) : null;

        return is_string($en) && trim($en) !== '' ? $en : null;
    }

    private function hasEnded(?array $schedule, Carbon $now): bool
    {
        if (! is_string($schedule['ends_at'] ?? null)) {
            return false;
        }

        try {
            return Carbon::parse($schedule['ends_at'])->lte($now);
        } catch (\Throwable) {
            return false;
        }
    }
}
