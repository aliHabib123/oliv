<?php

namespace App\Services\Home;

use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Countries\CountryTargeting;
use App\Support\ClientTime;
use App\Support\JsonSchema\JsonSchemaValidator;
use App\Support\LocalizedText;
use App\Support\StoredImage;

/**
 * Checks home sections before they are saved: each one against its contract schema
 * (contracts/sections/v1/<type>.schema.json), plus the client's theme rules (allowed
 * section types, how many of each) and unique ids. With the client given, every text must
 * have the client's default language (card 3.18) and a section's `countries` must be ones the
 * client offers (card 9.3; the list stays on the server, so it isn't part of the contract).
 *
 * Errors come back as a section index, a path inside that section (e.g.
 * ['props', 'slides', 0, 'image', 'url']) and a message written for the client.
 */
class SectionValidator
{
    public const BASE_URI = 'https://contracts.yottocode.com/';

    /** Largest tab accepted, as JSON (all sections together). */
    public const MAX_BYTES = 262144;

    /** Plain names for section types, as clients see them in the editor. */
    public const TYPE_LABELS = [
        'announcement_bar' => 'Announcement bar',
        'hero' => 'Hero banner',
        'shop_by_category' => 'Shop by category',
        'shop_by_brand' => 'Shop by brand',
        'product_rail' => 'Product row',
        'promo_banner' => 'Promo banner',
        'banner_pair' => 'Two banners',
        'tile_rail' => 'Tile row',
        'banner_grid' => 'Banner grid',
    ];

    private JsonSchemaValidator $schemas;

    public function __construct()
    {
        $this->schemas = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
    }

    public static function typeLabel(string $type): string
    {
        return self::TYPE_LABELS[$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<array{section: int, path: list<string|int>, message: string}>
     */
    public function validate(array $sections, Theme $theme, ?Tenant $tenant = null): array
    {
        $default = $tenant?->defaultLanguage();

        // Whole-tab size first: section -1 means "the tab", not one section.
        if (strlen((string) json_encode($sections)) > self::MAX_BYTES) {
            return [$this->error(-1, [], 'This tab is too large to save (over 256 KB). Remove some sections, slides or long text.')];
        }

        $errors = [];
        $caps = [];

        foreach ($theme->toContract()['allowed_sections'] as $allowed) {
            $caps[$allowed['type']] = $allowed['max'];
        }

        $counts = [];
        $ids = [];

        foreach (array_values($sections) as $index => $section) {
            $type = is_array($section) && is_string($section['type'] ?? null) ? $section['type'] : null;

            if ($type === null || ! array_key_exists($type, $caps)) {
                $errors[] = $this->error($index, ['type'], 'Your app doesn’t include this kind of section. Remove it to save.');

                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;

            if ($caps[$type] !== null && $counts[$type] > $caps[$type]) {
                $errors[] = $this->error($index, ['type'], sprintf(
                    'Your app allows %s %s %s on a tab. Remove one to save.',
                    $caps[$type] === 1 ? 'only' : 'up to',
                    $caps[$type],
                    $caps[$type] === 1 ? self::typeLabel($type).' section' : self::typeLabel($type).' sections',
                ));
            }

            $id = $section['id'] ?? null;

            if (is_string($id) && isset($ids[$id])) {
                $errors[] = $this->error($index, ['id'], 'Two sections share the same id. Remove one and add it again.');
            }

            $ids[$id] = true;

            $schema = self::BASE_URI."sections/v1/{$type}.schema.json";

            if (! is_file(base_path("contracts/sections/v1/{$type}.schema.json"))) {
                $errors[] = $this->error($index, ['type'], 'This kind of section can’t be saved yet.');

                continue;
            }

            if ($tenant !== null && ($countryError = CountryTargeting::error($tenant, $section[CountryTargeting::KEY] ?? null)) !== null) {
                $errors[] = $this->error($index, [CountryTargeting::KEY], $countryError);
            }

            unset($section[CountryTargeting::KEY]);

            // Stored images are disk paths; the contract checks the address they are served at.
            foreach ($this->schemas->validate(json_decode(json_encode(StoredImage::toUrls($section))), $schema) as $message) {
                $errors[] = $this->fromSchemaError($index, $message);
            }

            foreach ($default === null ? [] : LocalizedText::missing($section, $default) as $path) {
                $errors[] = $this->error($index, $path, 'Add this text in '.ClientLanguages::nameOf($tenant, $default).'.');
            }

            if (($scheduleError = $this->scheduleError($section['schedule'] ?? null)) !== null) {
                $errors[] = $this->error($index, ['schedule', 'ends_at'], $scheduleError);
            }
        }

        return $errors;
    }

    /**
     * A schedule's end must come after its start (the schema checks each bound on its own).
     */
    private function scheduleError(mixed $schedule): ?string
    {
        if (! is_array($schedule)) {
            return null;
        }

        $startsAt = ClientTime::parse($schedule['starts_at'] ?? null);
        $endsAt = ClientTime::parse($schedule['ends_at'] ?? null);

        return $startsAt !== null && $endsAt !== null && $endsAt->lte($startsAt)
            ? 'The end must be after the start.'
            : null;
    }

    /**
     * @return array{section: int, path: list<string|int>, message: string}
     */
    private function fromSchemaError(int $index, string $error): array
    {
        return ['section' => $index, ...self::describeSchemaError($error)];
    }

    /**
     * Turns "$.props.slides[0].image: missing required 'url'" into a path and a plain message.
     *
     * @return array{path: list<string|int>, message: string}
     */
    public static function describeSchemaError(string $error): array
    {
        [$where, $what] = array_pad(explode(': ', $error, 2), 2, '');

        preg_match_all('/\.([A-Za-z0-9_]+)|\[(\d+)\]/', substr($where, 1), $matches, PREG_SET_ORDER);
        $path = array_map(fn (array $match) => ($match[2] ?? '') !== '' ? (int) $match[2] : $match[1], $matches);

        if (preg_match("/^missing required '([^']+)'$/", $what, $missing)) {
            $path[] = $missing[1];

            return ['path' => $path, 'message' => 'This is required.'];
        }

        if (preg_match("/^'([^']+)' requires '([^']+)'$/", $what, $dependent)) {
            $path[] = $dependent[2];

            return ['path' => $path, 'message' => 'Choose where the button goes, or remove the button label.'];
        }

        $message = match (true) {
            str_starts_with($what, 'shorter than') => 'This can’t be empty.',
            str_contains($what, 'is not a valid uri'), str_contains($what, 'does not match ^https?://') => 'Enter a web address that starts with http:// or https://.',
            (bool) preg_match('/^needs at least (\d+) items$/', $what, $m) => $m[1] === '1' ? 'Add at least one.' : "Add at least {$m[1]}.",
            (bool) preg_match('/^allows at most (\d+) items$/', $what, $m) => "You can add up to {$m[1]}.",
            (bool) preg_match('/^below minimum (\S+)$/', $what, $m) => "Use {$m[1]} or more.",
            (bool) preg_match('/^above maximum (\S+)$/', $what, $m) => "Use {$m[1]} or less.",
            str_starts_with($what, 'must be one of') => 'Pick one of the options.',
            str_starts_with($what, 'items must be unique') => 'Each item can be picked only once.',
            str_starts_with($what, 'unexpected property') => 'This section has a setting it doesn’t support. Remove the section and add it again.',
            default => 'This value isn’t valid.',
        };

        return ['path' => $path, 'message' => $message];
    }

    /**
     * @param  list<string|int>  $path
     * @return array{section: int, path: list<string|int>, message: string}
     */
    private function error(int $index, array $path, string $message): array
    {
        return ['section' => $index, 'path' => $path, 'message' => $message];
    }
}
