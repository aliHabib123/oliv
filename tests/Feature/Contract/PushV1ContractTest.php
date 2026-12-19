<?php

namespace Tests\Feature\Contract;

use App\Filament\Forms\Components\LinkPicker;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 8.10: the push contract (contracts/push/v1): a push's data and the link it opens, with
 * every fixture in contracts/fixtures/push-v1. What the portal sends is checked against the same
 * schemas in SendPushPageTest.
 */
class PushV1ContractTest extends TestCase
{
    private const BASE_URI = 'https://contracts.yottocode.com/';

    public const LINK = self::BASE_URI.'push/v1/push_link.schema.json';

    public const DATA = self::BASE_URI.'push/v1/push_data.schema.json';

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
        return collect(glob(self::contractsDir().'/fixtures/push-v1/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/push-v1/'.basename($f)]])
            ->all();
    }

    public function test_schema_ids_match_paths_and_use_only_supported_keywords(): void
    {
        foreach ([self::LINK, self::DATA] as $schema) {
            $this->assertSame($schema, $this->validator->load($schema)->{'$id'});
            $this->assertSame([], $this->validator->unsupportedKeywords($schema));
        }
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_the_schema(string $relative): void
    {
        $fixture = self::read($relative);

        if (str_contains($relative, '/link.')) {
            $this->assertSame([], $this->validator->validate($fixture, self::LINK));

            return;
        }

        $this->assertSame([], $this->validator->validate($fixture, self::DATA));

        if (isset($fixture->link)) {
            $this->assertSame([], $this->validator->validate(json_decode($fixture->link, false, 512, JSON_THROW_ON_ERROR), self::LINK));
        }
    }

    public function test_there_is_a_link_fixture_for_every_type_the_portal_offers(): void
    {
        foreach (LinkPicker::PUSH_TYPES as $type) {
            $this->assertFileExists(self::contractsDir()."/fixtures/push-v1/link.{$type}.json");
        }
    }

    public function test_the_app_screens_match_the_portals(): void
    {
        $this->assertSame(array_keys(LinkPicker::SCREENS), $this->validator->load(self::LINK)->{'$defs'}->screen->enum);
    }

    public function test_links_the_app_would_not_understand_are_refused(): void
    {
        foreach ([
            ['type' => 'screen', 'value' => 'settings'],
            ['type' => 'url', 'value' => 'javascript:alert(1)'],
            ['type' => 'landing_page', 'value' => 'Not A Handle'],
            ['type' => 'product', 'value' => ''],
            ['type' => 'order', 'value' => '1001'],
            ['type' => 'product', 'value' => '1', 'extra' => true],
        ] as $link) {
            $this->assertNotSame([], $this->validator->validate(json_decode(json_encode($link)), self::LINK), json_encode($link));
        }

        // FCM data values are strings only.
        $this->assertNotSame([], $this->validator->validate(json_decode('{"link": {"type": "screen", "value": "home"}}'), self::DATA));
        $this->assertNotSame([], $this->validator->validate(json_decode('{"count": 3}'), self::DATA));
    }
}
