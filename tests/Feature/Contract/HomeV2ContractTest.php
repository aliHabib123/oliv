<?php

namespace Tests\Feature\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the shared API <-> app contract in contracts/:
 * section schemas v1, theme schema v1, the /v1/home v2 response schema,
 * and every fixture the mobile app will also be tested against.
 */
class HomeV2ContractTest extends TestCase
{
    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const SECTION_TYPES = [
        'announcement_bar', 'hero', 'shop_by_category', 'shop_by_brand', 'product_rail', 'promo_banner', 'banner_pair',
    ];

    private const HOME_SCHEMA = self::BASE_URI.'home/v2/home.schema.json';

    private JsonSchemaValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new JsonSchemaValidator(self::BASE_URI, self::contractsDir());
    }

    private static function contractsDir(): string
    {
        return dirname(__DIR__, 3).'/contracts';
    }

    private static function read(string $relative): mixed
    {
        return json_decode(file_get_contents(self::contractsDir().'/'.$relative), false, 512, JSON_THROW_ON_ERROR);
    }

    public static function schemaFiles(): array
    {
        $files = glob(self::contractsDir().'/{sections,themes,home}/v*/*.schema.json', GLOB_BRACE);

        return collect($files)
            ->mapWithKeys(fn ($f) => [substr($f, strlen(self::contractsDir()) + 1) => [substr($f, strlen(self::contractsDir()) + 1)]])
            ->all();
    }

    public static function sectionFixtures(): array
    {
        return collect(glob(self::contractsDir().'/fixtures/sections-v1/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/sections-v1/'.basename($f)]])
            ->all();
    }

    public static function homeFixtures(): array
    {
        return collect(glob(self::contractsDir().'/fixtures/home-v2/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/home-v2/'.basename($f)]])
            ->all();
    }

    #[DataProvider('schemaFiles')]
    public function test_schema_id_matches_path_and_uses_only_supported_keywords(string $relative): void
    {
        $uri = self::BASE_URI.$relative;
        $this->assertSame($uri, $this->validator->load($uri)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords($uri));
    }

    public function test_required_fixtures_exist(): void
    {
        foreach (self::SECTION_TYPES as $type) {
            $this->assertFileExists(self::contractsDir()."/sections/v1/{$type}.schema.json");
            $this->assertFileExists(self::contractsDir()."/fixtures/sections-v1/{$type}.json");
        }
        foreach (['fashion-default', 'grocery-default', 'unknown-section'] as $case) {
            $this->assertFileExists(self::contractsDir()."/fixtures/home-v2/{$case}.json");
        }
    }

    #[DataProvider('sectionFixtures')]
    public function test_section_fixture_matches_its_schema(string $relative): void
    {
        $section = self::read($relative);
        $type = $section->type;
        $this->assertSame($type, basename($relative, '.json'), 'Section fixtures are named after their type.');

        $this->assertSame([], $this->validator->validate($section, self::BASE_URI."sections/v1/{$type}.schema.json"));
    }

    #[DataProvider('homeFixtures')]
    public function test_home_fixture_matches_home_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::HOME_SCHEMA));
    }

    #[DataProvider('homeFixtures')]
    public function test_home_fixture_is_consistent_with_its_theme(string $relative): void
    {
        $home = self::read($relative);
        $theme = $home->theme;
        $ratios = array_keys(get_object_vars($theme->image_ratios));
        $caps = collect($theme->allowed_sections)->mapWithKeys(fn ($a) => [$a->type => $a->max])->all();

        $this->assertCount(count($theme->allowed_sections), $caps, 'allowed_sections lists each type once');
        $this->assertSame([], array_diff(array_keys($caps), self::SECTION_TYPES), 'Themes only allow known section types');
        $this->assertSame([], array_diff($theme->default_order, array_keys($caps)), 'default_order uses allowed types only');

        $ids = array_map(fn ($s) => $s->id, $home->sections);
        $this->assertSame($ids, array_values(array_unique($ids)), 'Section ids are unique');

        $known = array_filter($home->sections, fn ($s) => in_array($s->type, self::SECTION_TYPES, true));
        $unknown = array_diff_key($home->sections, $known);
        if (basename($relative) === 'unknown-section.json') {
            $this->assertCount(1, $unknown, 'unknown-section fixture carries exactly one unknown type');
        } else {
            $this->assertSame([], $unknown, 'Only known section types in regular fixtures');
        }

        foreach (array_count_values(array_map(fn ($s) => $s->type, $known)) as $type => $count) {
            $this->assertArrayHasKey($type, $caps, "{$type} is allowed by theme {$theme->key}");
            if ($caps[$type] !== null) {
                $this->assertLessThanOrEqual($caps[$type], $count, "{$type} cap in theme {$theme->key}");
            }
        }

        foreach ($this->imageRatios($known) as $ratio) {
            $this->assertContains($ratio, $ratios, "Image ratio '{$ratio}' is defined by theme {$theme->key}");
        }
    }

    public function test_fashion_fixture_covers_every_section_type(): void
    {
        $types = array_unique(array_map(fn ($s) => $s->type, self::read('fixtures/home-v2/fashion-default.json')->sections));
        $this->assertEqualsCanonicalizing(self::SECTION_TYPES, array_values($types));
    }

    public static function brokenPayloads(): array
    {
        $first = fn (string $type) => fn (stdClass $home) => collect($home->sections)->firstWhere('type', $type);

        return [
            'text missing ar key' => [function (stdClass $h) use ($first) {
                unset($first('hero')($h)->props->slides[0]->title->ar);
            }, "missing required 'ar'"],
            'text as plain string' => [function (stdClass $h) use ($first) {
                $first('product_rail')($h)->props->title = 'New arrivals';
            }, 'expected object'],
            'empty english text' => [function (stdClass $h) use ($first) {
                $first('promo_banner')($h)->props->title->en = '';
            }, 'shorter than 1'],
            'relative image url' => [function (stdClass $h) use ($first) {
                $first('hero')($h)->props->slides[0]->image->url = '/storage/home-layout/a.jpg';
            }, 'does not match'],
            'image without ratio' => [function (stdClass $h) use ($first) {
                unset($first('banner_pair')($h)->props->items[0]->image->ratio);
            }, "missing required 'ratio'"],
            'unknown link type' => [function (stdClass $h) use ($first) {
                $first('hero')($h)->props->slides[0]->link->type = 'page';
            }, 'must be one of'],
            'url link with non-url value' => [function (stdClass $h) use ($first) {
                $first('announcement_bar')($h)->props->messages[0]->link = (object) ['type' => 'url', 'value' => 'shipping'];
            }, 'not a valid uri'],
            'brand link in shop_by_category' => [function (stdClass $h) use ($first) {
                $first('shop_by_category')($h)->props->items[0]->link->type = 'brand';
            }, 'must be one of'],
            'banner pair with one item' => [function (stdClass $h) use ($first) {
                array_pop($first('banner_pair')($h)->props->items);
            }, 'needs at least 2 items'],
            'cta label without link' => [function (stdClass $h) use ($first) {
                unset($first('promo_banner')($h)->props->link);
            }, "'cta_label' requires 'link'"],
            'manual rail without product ids' => [function (stdClass $h) use ($first) {
                $first('product_rail')($h)->props->source = (object) ['type' => 'manual'];
            }, "missing required 'product_ids'"],
            'schedule not in UTC' => [function (stdClass $h) use ($first) {
                $first('promo_banner')($h)->schedule->starts_at = '2026-11-27T00:00:00+04:00';
            }, 'starts_at: matches none of anyOf'],
            'envelope missing visible' => [function (stdClass $h) {
                unset($h->sections[0]->visible);
            }, "missing required 'visible'"],
            'legacy data key instead of props' => [function (stdClass $h) {
                $h->sections[0]->data = $h->sections[0]->props;
                unset($h->sections[0]->props);
            }, "unexpected property 'data'"],
            'unknown prop on known type' => [function (stdClass $h) use ($first) {
                $first('hero')($h)->props->background_color = '#000000';
            }, "unexpected property 'background_color'"],
            'bad color token' => [function (stdClass $h) {
                $h->theme->tokens->colors->primary = 'red';
            }, 'does not match'],
            'bad ratio format' => [function (stdClass $h) {
                $h->theme->image_ratios->hero = '1.25';
            }, 'does not match'],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(Closure $break, string $expectedError): void
    {
        $home = self::read('fixtures/home-v2/fashion-default.json');
        $break($home);

        $errors = $this->validator->validate($home, self::HOME_SCHEMA);

        $this->assertNotSame([], $errors);
        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }

    /**
     * @param  array<stdClass>  $sections
     * @return list<string>
     */
    private function imageRatios(array $sections): array
    {
        $found = [];
        $walk = function (mixed $node) use (&$walk, &$found): void {
            if ($node instanceof stdClass) {
                if (isset($node->url, $node->ratio) && is_string($node->ratio)) {
                    $found[] = $node->ratio;
                }
                foreach (get_object_vars($node) as $v) {
                    $walk($v);
                }
            } elseif (is_array($node)) {
                array_map($walk, $node);
            }
        };
        $walk(array_values($sections));

        return array_values(array_unique($found));
    }
}
