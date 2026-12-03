<?php

namespace Tests\Feature\Contract;

use App\Services\Welcome\WelcomeScreens;
use Closure;
use Database\Seeders\ThemeSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the welcome screens contract (contracts/welcome/v1, card 3.2) and every
 * fixture in contracts/fixtures/welcome-v1, which the mobile app is also tested against.
 */
class WelcomeV1ContractTest extends TestCase
{
    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const SCHEMA = self::BASE_URI.'welcome/v1/welcome.schema.json';

    private const FIXTURES = ['single-hero', 'carousel', 'benefits', 'disabled', 'not-set-up', 'french-client', 'arabic-only'];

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

    public static function fixtures(): array
    {
        return collect(glob(self::contractsDir().'/fixtures/welcome-v1/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/welcome-v1/'.basename($f)]])
            ->all();
    }

    public function test_schema_id_matches_path_and_uses_only_supported_keywords(): void
    {
        $this->assertSame(self::SCHEMA, $this->validator->load(self::SCHEMA)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords(self::SCHEMA));
    }

    public function test_required_fixtures_exist(): void
    {
        foreach (self::FIXTURES as $case) {
            $this->assertFileExists(self::contractsDir()."/fixtures/welcome-v1/{$case}.json");
        }
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_the_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::SCHEMA));
    }

    public function test_fixtures_cover_every_preset_and_icons_are_known(): void
    {
        $presets = collect(self::FIXTURES)->map(fn ($case) => self::read("fixtures/welcome-v1/{$case}.json")->preset)->filter()->unique()->values()->all();
        $this->assertEqualsCanonicalizing(WelcomeScreens::PRESETS, $presets);

        $schema = $this->validator->load(self::SCHEMA);
        $this->assertSame(WelcomeScreens::ICONS, $schema->{'$defs'}->icon_key->enum, 'Icon keys match the app-side list');
        $this->assertSame(WelcomeScreens::PRESETS, $schema->{'$defs'}->preset->enum);
        $this->assertContains(WelcomeScreens::DEFAULT_ICON, WelcomeScreens::ICONS);
    }

    public function test_fixture_image_ratios_exist_in_both_themes(): void
    {
        $themes = collect(ThemeSeeder::themes())->mapWithKeys(fn ($t) => [$t['key'] => array_keys($t['image_ratios'])]);

        foreach (self::FIXTURES as $case) {
            foreach (self::read("fixtures/welcome-v1/{$case}.json")->screens as $screen) {
                if (isset($screen->image)) {
                    foreach ($themes as $key => $ratios) {
                        $this->assertContains($screen->image->ratio, $ratios, "{$case}: ratio '{$screen->image->ratio}' in theme {$key}");
                    }
                }
            }
        }
    }

    public static function brokenPayloads(): array
    {
        return [
            'unknown preset' => ['single-hero', function (stdClass $w) {
                $w->preset = 'video';
            }, 'matches none of anyOf'],
            'carousel with 2 slides' => ['carousel', function (stdClass $w) {
                array_pop($w->screens);
            }, 'needs at least 3 items'],
            'carousel with 4 slides' => ['carousel', function (stdClass $w) {
                $w->screens[] = clone $w->screens[0];
            }, 'allows at most 3 items'],
            'two single hero screens' => ['single-hero', function (stdClass $w) {
                $w->screens[] = clone $w->screens[0];
            }, 'allows at most 1 items'],
            'single hero without button label' => ['single-hero', function (stdClass $w) {
                unset($w->screens[0]->button_label);
            }, "missing required 'button_label'"],
            'button label on a carousel slide' => ['carousel', function (stdClass $w) {
                $w->screens[0]->button_label = (object) ['en' => 'Go'];
            }, "unexpected property 'button_label'"],
            'carousel slide without image' => ['carousel', function (stdClass $w) {
                unset($w->screens[1]->image);
            }, "missing required 'image'"],
            'benefits with 2 items' => ['benefits', function (stdClass $w) {
                $w->screens[0]->items = array_slice($w->screens[0]->items, 0, 2);
            }, 'needs at least 3 items'],
            'benefits with 7 items' => ['benefits', function (stdClass $w) {
                $w->screens[0]->items = array_merge($w->screens[0]->items, $w->screens[0]->items);
            }, 'allows at most 6 items'],
            'icon as a url' => ['benefits', function (stdClass $w) {
                $w->screens[0]->items[0]->icon = 'https://cdn.example.com/truck.png';
            }, 'must be one of'],
            'unknown icon key' => ['benefits', function (stdClass $w) {
                $w->screens[0]->items[0]->icon = 'rocket';
            }, 'must be one of'],
            'benefits without intro text' => ['benefits', function (stdClass $w) {
                unset($w->screens[0]->text);
            }, "missing required 'text'"],
            'text as plain string' => ['single-hero', function (stdClass $w) {
                $w->screens[0]->title = 'Welcome';
            }, 'expected object'],
            'text with no language' => ['carousel', function (stdClass $w) {
                $w->screens[0]->text = new stdClass;
            }, 'needs at least 1 properties'],
            'untranslated language sent as null' => ['carousel', function (stdClass $w) {
                $w->screens[1]->text->ar = null;
            }, 'expected string'],
            'uppercase language code' => ['french-client', function (stdClass $w) {
                $w->screens[0]->title = (object) ['FR' => 'Bienvenue'];
            }, "'FR' does not match"],
            'empty english text' => ['benefits', function (stdClass $w) {
                $w->screens[0]->items[1]->title->en = '';
            }, 'shorter than 1'],
            'relative image url' => ['single-hero', function (stdClass $w) {
                $w->screens[0]->image->url = '/storage/introduction/banner.jpg';
            }, 'does not match'],
            'image without ratio' => ['carousel', function (stdClass $w) {
                unset($w->screens[2]->image->ratio);
            }, "missing required 'ratio'"],
            'missing enabled' => ['single-hero', function (stdClass $w) {
                unset($w->enabled);
            }, "missing required 'enabled'"],
            'enabled as string' => ['single-hero', function (stdClass $w) {
                $w->enabled = 'yes';
            }, 'expected boolean'],
            'wrong version' => ['single-hero', function (stdClass $w) {
                $w->version = 2;
            }, 'must equal 1'],
            'no preset but enabled' => ['not-set-up', function (stdClass $w) {
                $w->enabled = true;
            }, 'enabled'],
            'no preset but screens' => ['not-set-up', function (stdClass $w) {
                $w->screens = self::read('fixtures/welcome-v1/single-hero.json')->screens;
            }, 'allows at most 0 items'],
            'old intro keys' => ['single-hero', function (stdClass $w) {
                $w->banner_image = 'https://cdn.example.com/a.jpg';
            }, "unexpected property 'banner_image'"],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(string $fixture, Closure $break, string $expectedError): void
    {
        $welcome = self::read("fixtures/welcome-v1/{$fixture}.json");
        $this->assertSame([], $this->validator->validate($welcome, self::SCHEMA));
        $break($welcome);

        $errors = $this->validator->validate($welcome, self::SCHEMA);

        $this->assertNotSame([], $errors);
        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }
}
