<?php

namespace Tests\Feature\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the shared API <-> app contract in contracts/:
 * section schemas v1, theme schema v1 (v1.1 since card M3.1, v1.3 since card 6.5), the /v1/home v2 response schema
 * (v2.1 since card 8.7: home_layout),
 * and every fixture the mobile app will also be tested against.
 */
class HomeV2ContractTest extends TestCase
{
    private const BASE_URI = 'https://contracts.yottocode.com/';

    /** Section types of sections v1.0 (card 2.2). The Fashion fixture covers all of them. */
    private const SECTION_TYPES_V1_0 = [
        'announcement_bar', 'hero', 'shop_by_category', 'shop_by_brand', 'product_rail', 'promo_banner', 'banner_pair',
    ];

    /** Section types added in sections v1.1 (card M3.1, Grocery). */
    private const SECTION_TYPES_V1_1 = ['tile_rail', 'banner_grid'];

    private const SECTION_TYPES = [...self::SECTION_TYPES_V1_0, ...self::SECTION_TYPES_V1_1];

    private const THEME_SCHEMA = self::BASE_URI.'themes/v1/theme.schema.json';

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
        foreach (['fashion-default', 'grocery-default', 'unknown-section', 'french-client', 'arabic-only'] as $case) {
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

    public static function sourceFixtures(): array
    {
        return collect(glob(self::contractsDir().'/fixtures/sections-v1-sources/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/sections-v1-sources/'.basename($f)]])
            ->all();
    }

    /**
     * Sections v1.2: stored grids with a source (editor-side, never served) match their type's schema.
     */
    #[DataProvider('sourceFixtures')]
    public function test_grid_source_fixture_matches_its_schema(string $relative): void
    {
        $section = self::read($relative);

        $this->assertSame($section->type, strtok(basename($relative), '.'), 'Source fixtures are named <type>.<source>.json.');
        $this->assertSame([], $this->validator->validate($section, self::BASE_URI."sections/v1/{$section->type}.schema.json"));
    }

    public function test_grid_sources_need_items_or_an_automatic_source(): void
    {
        $schema = self::BASE_URI.'sections/v1/shop_by_category.schema.json';
        $grid = self::read('fixtures/sections-v1-sources/shop_by_category.menu.json');

        $grid->props->source = (object) ['type' => 'manual'];
        $this->assertNotSame([], $this->validator->validate($grid, $schema), 'manual source with no items');

        $grid->props->source = (object) ['type' => 'mixed'];
        $this->assertNotSame([], $this->validator->validate($grid, $schema), 'mixed source without limit');

        $grid->props->source = (object) ['type' => 'brands'];
        $this->assertNotSame([], $this->validator->validate($grid, $schema), 'brand source on a category grid');

        unset($grid->props->source);
        $this->assertNotSame([], $this->validator->validate($grid, $schema), 'no source and no items');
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

    /** Card 8.7 (home v2.1): each fixture carries its industry's default Home layout, and both values are covered. */
    public function test_fixtures_carry_their_industrys_default_home_layout(): void
    {
        $expected = ['fashion' => 'per_category', 'grocery' => 'single'];
        $seen = [];

        foreach (self::homeFixtures() as [$relative]) {
            $home = self::read($relative);
            $this->assertSame($expected[$home->theme->key], $home->home_layout, "{$relative} home_layout");
            $seen[] = $home->home_layout;
        }

        $this->assertEqualsCanonicalizing(['single', 'per_category'], array_values(array_unique($seen)));
    }

    public function test_fashion_fixture_covers_every_v1_0_section_type(): void
    {
        $types = array_unique(array_map(fn ($s) => $s->type, self::read('fixtures/home-v2/fashion-default.json')->sections));
        $this->assertEqualsCanonicalizing(self::SECTION_TYPES_V1_0, array_values($types));
    }

    public function test_grocery_fixture_covers_the_v1_1_section_types_and_fields(): void
    {
        $home = self::read('fixtures/home-v2/grocery-default.json');
        $types = array_map(fn ($s) => $s->type, $home->sections);
        $props = fn (string $type) => collect($home->sections)->where('type', $type)->map(fn ($s) => get_object_vars($s->props));

        $this->assertSame([], array_diff(self::SECTION_TYPES_V1_1, $types));
        $this->assertEqualsCanonicalizing(['full', 'peek'], $props('hero')->pluck('style')->filter()->unique()->values()->all());
        $this->assertEqualsCanonicalizing(['card', 'compact'], $props('product_rail')->pluck('layout')->filter()->unique()->values()->all());
        $this->assertContains('sale_surface', $props('product_rail')->pluck('background')->all());
        $this->assertNotEmpty($props('product_rail')->pluck('countdown_ends_at')->filter()->all());
        $this->assertSame(['grid', 4, true], $props('shop_by_category')->map(fn ($p) => [$p['layout'] ?? null, $p['columns'] ?? null, $p['show_view_all'] ?? null])->first());

        $tokens = $home->theme->tokens;
        foreach (['sale_surface', 'surface_variant', 'info', 'app_bar', 'on_app_bar'] as $color) {
            $this->assertObjectHasProperty($color, $tokens->colors);
        }
        $this->assertObjectHasProperty('card', $tokens->elevation);
        $this->assertObjectHasProperty('bar', $tokens->elevation);
        $this->assertObjectHasProperty('button', $tokens->typography->scale);
        $this->assertObjectHasProperty('button_small', $tokens->typography->scale);
        foreach (['product', 'product_gallery', 'banner_strip', 'banner_third', 'tile_wide', 'tile_portrait'] as $ratio) {
            $this->assertObjectHasProperty($ratio, $home->theme->image_ratios);
        }
    }

    /** Card 6.5 defaults: Fashion draws selected tabs and prices in its accent; Grocery keeps its 800 weights. */
    public function test_fixtures_carry_each_themes_design_defaults(): void
    {
        $expected = [
            'fashion' => ['md', ['heading' => 600, 'price' => 600, 'button' => 500], ['selected_tab' => 'accent', 'price' => 'accent', 'button' => 'primary']],
            'grocery' => ['xl', ['heading' => 800, 'price' => 800, 'button' => 800], ['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'primary']],
        ];

        foreach (self::homeFixtures() as [$relative]) {
            $theme = json_decode((string) file_get_contents(self::contractsDir().'/'.$relative), true)['theme'];
            $tokens = $theme['tokens'];
            [$gap, $weights, $roles] = $expected[$theme['key']];

            $this->assertSame($gap, $tokens['section_gap'], "{$relative} section_gap");
            $this->assertSame($weights, $tokens['font_weights'], "{$relative} font_weights");
            $this->assertSame($roles, $tokens['color_roles'], "{$relative} color_roles");
            foreach ($roles as $role => $color) {
                $this->assertArrayHasKey($color, $tokens['colors'], "{$relative} color_roles.{$role} names a colour of the theme");
            }
        }
    }

    public function test_v1_0_theme_without_any_v1_1_token_is_still_valid(): void
    {
        $theme = self::read('fixtures/home-v2/grocery-default.json')->theme;
        foreach (['sale_surface', 'surface_variant', 'info', 'app_bar', 'on_app_bar'] as $color) {
            unset($theme->tokens->colors->{$color});
        }
        unset($theme->tokens->elevation, $theme->tokens->typography->scale->button, $theme->tokens->typography->scale->button_small);
        $theme->image_ratios = (object) ['hero' => '16:9', 'custom_name' => '5:4'];

        $this->assertSame([], $this->validator->validate($theme, self::THEME_SCHEMA));
    }

    public function test_v1_0_sections_without_any_v1_1_prop_are_still_valid(): void
    {
        $home = self::read('fixtures/home-v2/grocery-default.json');
        $home->sections = array_values(array_filter($home->sections, fn ($s) => in_array($s->type, self::SECTION_TYPES_V1_0, true)));
        foreach ($home->sections as $section) {
            foreach (['style', 'layout', 'columns', 'show_view_all', 'countdown_ends_at', 'background'] as $prop) {
                unset($section->props->{$prop});
            }
        }

        $this->assertSame([], $this->validator->validate($home, self::HOME_SCHEMA));
    }

    public static function brokenPayloads(): array
    {
        $first = fn (string $type) => fn (stdClass $home) => collect($home->sections)->firstWhere('type', $type);

        return [
            'text with no language' => [function (stdClass $h) use ($first) {
                $first('hero')($h)->props->slides[0]->title = new stdClass;
            }, 'needs at least 1 properties'],
            'untranslated language sent as null' => [function (stdClass $h) use ($first) {
                $first('hero')($h)->props->slides[0]->title->ar = null;
            }, 'expected string'],
            'language name instead of code' => [function (stdClass $h) use ($first) {
                $first('product_rail')($h)->props->title = (object) ['English' => 'New arrivals'];
            }, "'English' does not match"],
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
            'theme without section gap' => [function (stdClass $h) {
                unset($h->theme->tokens->section_gap);
            }, "missing required 'section_gap'"],
            'section gap in pixels' => [function (stdClass $h) {
                $h->theme->tokens->section_gap = 16;
            }, 'expected string'],
            'section gap not a spacing step' => [function (stdClass $h) {
                $h->theme->tokens->section_gap = 'xxl';
            }, 'must be one of'],
            'font weight not a multiple of 100' => [function (stdClass $h) {
                $h->theme->tokens->font_weights->price = 650;
            }, 'not a multiple of 100'],
            'font weight above 900' => [function (stdClass $h) {
                $h->theme->tokens->font_weights->heading = 1000;
            }, 'above maximum 900'],
            'font weight role missing' => [function (stdClass $h) {
                unset($h->theme->tokens->font_weights->button);
            }, "missing required 'button'"],
            'unknown font weight role' => [function (stdClass $h) {
                $h->theme->tokens->font_weights->body = 400;
            }, "unexpected property 'body'"],
            'color role as hex' => [function (stdClass $h) {
                $h->theme->tokens->color_roles->price = '#B98B69';
            }, 'must be one of'],
            'color role naming a non-brand colour' => [function (stdClass $h) {
                $h->theme->tokens->color_roles->selected_tab = 'sale';
            }, 'must be one of'],
            'theme without color roles' => [function (stdClass $h) {
                unset($h->theme->tokens->color_roles);
            }, "missing required 'color_roles'"],
            'no home layout' => [function (stdClass $h) {
                unset($h->home_layout);
            }, "missing required 'home_layout'"],
            'unknown home layout' => [function (stdClass $h) {
                $h->home_layout = 'tabs';
            }, 'must be one of'],
            'home layout as boolean' => [function (stdClass $h) {
                $h->home_layout = true;
            }, 'expected string'],
            'home layout null' => [function (stdClass $h) {
                $h->home_layout = null;
            }, 'expected string'],
        ];
    }

    /** Broken v1.1 fields, applied to the Grocery fixture (which uses all of them). */
    public static function brokenGroceryPayloads(): array
    {
        $first = fn (string $type) => fn (stdClass $home) => collect($home->sections)->firstWhere('type', $type);
        $deals = fn (stdClass $home) => collect($home->sections)->firstWhere('id', 'sec_rail_deals');

        return [
            'unknown hero style' => [function (stdClass $h) use ($first) {
                $first('hero')($h)->props->style = 'fullscreen';
            }, 'must be one of'],
            'unknown rail layout' => [function (stdClass $h) use ($first) {
                $first('product_rail')($h)->props->layout = 'grid';
            }, 'must be one of'],
            'countdown not in UTC' => [function (stdClass $h) use ($deals) {
                $deals($h)->props->countdown_ends_at = '2027-02-28T23:59:00+04:00';
            }, 'does not match Z$'],
            'countdown null' => [function (stdClass $h) use ($deals) {
                $deals($h)->props->countdown_ends_at = null;
            }, 'expected string'],
            'unknown rail background' => [function (stdClass $h) use ($deals) {
                $deals($h)->props->background = '#FFECEC';
            }, 'must be one of'],
            'category grid with 5 columns' => [function (stdClass $h) use ($first) {
                $first('shop_by_category')($h)->props->columns = 5;
            }, 'must be one of'],
            'show_view_all as string' => [function (stdClass $h) use ($first) {
                $first('shop_by_category')($h)->props->show_view_all = 'yes';
            }, 'expected boolean'],
            'tile without link' => [function (stdClass $h) use ($first) {
                unset($first('tile_rail')($h)->props->items[0]->link);
            }, "missing required 'link'"],
            'tile rail without items' => [function (stdClass $h) use ($first) {
                $first('tile_rail')($h)->props->items = [];
            }, 'needs at least 1 items'],
            'unknown tile label style' => [function (stdClass $h) use ($first) {
                $first('tile_rail')($h)->props->label_style = 'overlay';
            }, 'must be one of'],
            'banner grid row with 4 items' => [function (stdClass $h) use ($first) {
                $row = $first('banner_grid')($h)->props->rows[2];
                $row->items[] = clone $row->items[0];
            }, 'allows at most 3 items'],
            'banner grid flex 0' => [function (stdClass $h) use ($first) {
                $first('banner_grid')($h)->props->rows[3]->items[0]->flex = 0;
            }, 'below minimum 1'],
            'banner grid gap in pixels' => [function (stdClass $h) use ($first) {
                $first('banner_grid')($h)->props->gap = 8;
            }, 'expected string'],
            'banner grid item without image' => [function (stdClass $h) use ($first) {
                unset($first('banner_grid')($h)->props->rows[0]->items[0]->image);
            }, "missing required 'image'"],
            'shadow without color' => [function (stdClass $h) {
                unset($h->theme->tokens->elevation->card->color);
            }, "missing required 'color'"],
            'unknown elevation key' => [function (stdClass $h) {
                $h->theme->tokens->elevation->dialog = clone $h->theme->tokens->elevation->card;
            }, "unexpected property 'dialog'"],
            'bad new color token' => [function (stdClass $h) {
                $h->theme->tokens->colors->app_bar = 'black';
            }, 'does not match'],
            'bad new ratio' => [function (stdClass $h) {
                $h->theme->image_ratios->tile_portrait = '0.93';
            }, 'does not match'],
        ];
    }

    #[DataProvider('brokenGroceryPayloads')]
    public function test_schema_rejects_broken_v1_1_payload(Closure $break, string $expectedError): void
    {
        $home = self::read('fixtures/home-v2/grocery-default.json');
        $this->assertSame([], $this->validator->validate($home, self::HOME_SCHEMA));
        $break($home);

        $errors = $this->validator->validate($home, self::HOME_SCHEMA);

        $this->assertNotSame([], $errors);
        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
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
