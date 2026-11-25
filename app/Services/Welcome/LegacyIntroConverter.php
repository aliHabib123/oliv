<?php

namespace App\Services\Welcome;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Converts the old intro (tenants.intro_config, served by /v1/introduction) into welcome
 * screens (welcome/v1):
 *
 * - a feature section with 3 or more titled items -> benefits: the welcome title and text
 *   become the screen title and intro text, the banner its image, each item an icon key
 *   (guessed from the item title, then the icon file name; `check` when nothing matches);
 * - otherwise banner + welcome title + welcome text -> single_hero with a default button label.
 *
 * The old intro is one screen with a banner, welcome text and (optionally) one feature
 * section, so benefits keeps the most of it. Anything left out is logged with the tenant id.
 */
class LegacyIntroConverter
{
    public const BUTTON_LABEL = ['en' => 'Get started', 'ar' => 'ابدأ الآن'];

    /**
     * Icon key per keyword, checked in this order against the start of words (first match wins),
     * e.g. "Cash on delivery" is wallet, not truck; "Customer care" is support, not heart.
     */
    public const ICON_KEYWORDS = [
        'wallet' => ['cash', 'cod', 'wallet', 'instalment', 'installment', 'pay later', 'tabby', 'tamara'],
        'truck' => ['deliver', 'shipping', 'ship', 'truck', 'courier'],
        'return' => ['return', 'exchange', 'refund'],
        'secure' => ['secur', 'safe', 'payment', 'protect', 'trust', 'checkout'],
        'support' => ['support', 'help', 'service', '24/7', '24x7', 'customer', 'contact', 'chat', 'whatsapp'],
        'gift' => ['gift', 'reward', 'loyalty', 'points', 'voucher', 'wrap'],
        'tag' => ['price', 'deal', 'offer', 'discount', 'sale', 'save', 'saving', 'cheap', 'bargain'],
        'clock' => ['fast', 'quick', 'express', 'minute', 'hour', 'same day', 'same-day', 'instant'],
        'leaf' => ['fresh', 'organic', 'natural', 'eco', 'farm'],
        'star' => ['quality', 'best', 'premium', 'star', 'rated', 'original', 'authentic', 'genuine', 'brand', 'luxury'],
        'heart' => ['love', 'care', 'favourite', 'favorite', 'wishlist', 'handmade'],
    ];

    private const MIN_BENEFITS = 3;

    private const MAX_BENEFITS = 6;

    /**
     * @param  array<string, mixed>  $intro  intro_config as stored
     * @param  array<string, mixed>  $context  added to every log line (e.g. tenant_id)
     * @return array<string, mixed>|null welcome/v1 document, or null when nothing usable is there
     */
    public function convert(array $intro, array $context = []): ?array
    {
        if ($intro === []) {
            return null;
        }

        $image = $this->image($intro['banner_image'] ?? null);
        $title = $this->text($intro['welcome_title'] ?? null);
        $text = $this->text($intro['welcome_text'] ?? null);

        $sections = array_values(array_filter(
            is_array($intro['feature_sections'] ?? null) ? $intro['feature_sections'] : [],
            'is_array',
        ));

        foreach (array_slice($sections, 1, null, true) as $index => $extra) {
            $this->log($context, "feature_sections.{$index}", 'only the first feature section is carried over', $extra['section_title'] ?? null);
        }

        $section = $sections[0] ?? null;
        $items = $section ? $this->benefits($section, $context) : [];

        if (count($items) >= self::MIN_BENEFITS) {
            $sectionTitle = $section ? $this->text($section['section_title'] ?? null) : null;
            $screenTitle = $title ?? $sectionTitle;

            if ($screenTitle !== null && $text !== null) {
                if ($title !== null && $sectionTitle !== null && $sectionTitle['en'] !== $title['en']) {
                    $this->log($context, 'feature_sections.0.section_title', 'benefits have one title; the welcome title is used', $sectionTitle['en']);
                }

                if (count($items) > self::MAX_BENEFITS) {
                    $this->log($context, 'feature_sections.0.items', 'benefits hold at most '.self::MAX_BENEFITS.' items; the rest are left out', count($items));
                    $items = array_slice($items, 0, self::MAX_BENEFITS);
                }

                return $this->checked([
                    'version' => 1,
                    'enabled' => true,
                    'preset' => 'benefits',
                    'screens' => [array_filter([
                        'image' => $image,
                        'title' => $screenTitle,
                        'text' => $text,
                        'items' => $items,
                    ], fn ($value) => $value !== null)],
                ], $context);
            }

            $this->log($context, 'feature_sections.0', 'benefits need a title and the welcome text', null);
        } elseif ($items !== []) {
            $this->log($context, 'feature_sections.0.items', 'benefits need at least '.self::MIN_BENEFITS.' items; features left out', count($items));
        }

        if ($image !== null && $title !== null && $text !== null) {
            return $this->checked([
                'version' => 1,
                'enabled' => true,
                'preset' => 'single_hero',
                'screens' => [[
                    'image' => $image,
                    'title' => $title,
                    'text' => $text,
                    'button_label' => self::BUTTON_LABEL,
                ]],
            ], $context);
        }

        $this->log($context, 'intro_config', 'no welcome screens made: a single hero needs banner_image, welcome_title and welcome_text', array_keys(array_filter([
            'banner_image' => $image === null,
            'welcome_title' => $title === null,
            'welcome_text' => $text === null,
        ])));

        return null;
    }

    /**
     * Icon key for an old feature item, from its title, then its icon file name.
     */
    public function iconFor(string $title, ?string $iconPath = null): ?string
    {
        $candidates = [$title];

        if ($iconPath !== null) {
            $candidates[] = str_replace(['-', '_', '.'], ' ', pathinfo($iconPath, PATHINFO_FILENAME));
        }

        foreach ($candidates as $candidate) {
            $candidate = mb_strtolower($candidate);

            foreach (self::ICON_KEYWORDS as $icon => $keywords) {
                foreach ($keywords as $keyword) {
                    if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($keyword, '/').'/u', $candidate)) {
                        return $icon;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return list<array{icon: string, title: array{en: string, ar: ?string}}>
     */
    private function benefits(array $section, array $context): array
    {
        $items = [];

        foreach (is_array($section['items'] ?? null) ? array_values($section['items']) : [] as $index => $item) {
            $title = is_array($item) ? $this->text($item['title'] ?? null) : null;

            if ($title === null) {
                $this->log($context, "feature_sections.0.items.{$index}", 'feature without a title left out', null);

                continue;
            }

            $path = $this->string(is_array($item['icon'] ?? null) ? reset($item['icon']) : ($item['icon'] ?? null));
            $icon = $this->iconFor($title['en'], $path);

            if ($icon === null) {
                $this->log($context, "feature_sections.0.items.{$index}.icon", 'no icon key matches; using the default '.WelcomeScreens::DEFAULT_ICON, [
                    'title' => $title['en'],
                    'icon' => $path,
                ]);
            }

            $items[] = ['icon' => $icon ?? WelcomeScreens::DEFAULT_ICON, 'title' => $title];
        }

        return $items;
    }

    private function checked(array $welcome, array $context): ?array
    {
        $errors = (new WelcomeScreens)->validate($welcome);

        if ($errors === []) {
            return $welcome;
        }

        $this->log($context, 'intro_config', 'converted welcome screens do not match welcome/v1', array_slice($errors, 0, 10));

        return null;
    }

    /**
     * @return array{url: string, ratio: string}|null
     */
    private function image(mixed $value): ?array
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        $path = $this->string($value);

        if ($path === null) {
            return null;
        }

        $url = preg_match('#^https?://#i', $path) ? $path : url(Storage::disk('public')->url($path));

        return ['url' => $url, 'ratio' => WelcomeScreens::RATIO];
    }

    /**
     * @return array{en: string, ar: ?string}|null
     */
    private function text(mixed $value): ?array
    {
        if (is_array($value)) {
            $en = $this->string($value['en'] ?? null);

            return $en === null ? null : ['en' => $en, 'ar' => $this->string($value['ar'] ?? null)];
        }

        $en = $this->string($value);

        return $en === null ? null : ['en' => $en, 'ar' => null];
    }

    private function string(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function log(array $context, string $field, string $reason, mixed $value): void
    {
        Log::warning('Old intro content not carried over to welcome screens', [
            ...$context,
            'field' => $field,
            'reason' => $reason,
            'value' => $value,
        ]);
    }
}
