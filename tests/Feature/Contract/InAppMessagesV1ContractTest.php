<?php

namespace Tests\Feature\Contract;

use App\Models\InAppMessage;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 8.10: the in-app messages contract (contracts/in-app-messages/v1), its fixtures, and that
 * GET /v1/in-app-messages answers exactly the fixture for the same messages.
 */
class InAppMessagesV1ContractTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const SCHEMA = self::BASE_URI.'in-app-messages/v1/in_app_messages.schema.json';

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
        return collect(glob(self::contractsDir().'/fixtures/in-app-messages-v1/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/in-app-messages-v1/'.basename($f)]])
            ->all();
    }

    public function test_the_schema_id_matches_its_path_and_uses_only_supported_keywords(): void
    {
        $this->assertSame(self::SCHEMA, $this->validator->load(self::SCHEMA)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords(self::SCHEMA));
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_the_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::SCHEMA));
    }

    public function test_messages_the_app_could_not_draw_are_refused(): void
    {
        $fixture = self::read('fixtures/in-app-messages-v1/messages.json');

        // Messages in the fixture: 0 full screen, 1 pop-up, 2 top banner.
        $cases = [
            'banner with a button' => fn (array $m) => $m[2]->button_label = (object) ['en' => 'Go'],
            'full screen without a picture' => fn (array $m) => $m[0]->image = null,
            'picture of another shape' => fn (array $m) => $m[1]->image = (object) ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'portrait'],
            'unknown link type' => fn (array $m) => $m[1]->link = (object) ['type' => 'order', 'value' => '1001'],
            'unknown type' => fn (array $m) => $m[1]->type = 'modal',
            'local time' => fn (array $m) => $m[0]->starts_at = '2026-12-20T09:00:00+04:00',
        ];

        foreach ($cases as $name => $break) {
            $copy = json_decode(json_encode($fixture));
            $break($copy->messages);
            $this->assertNotSame([], $this->validator->validate($copy, self::SCHEMA), $name);
        }
    }

    public function test_the_api_answers_the_fixture(): void
    {
        Carbon::setTestNow('2026-12-22T10:00:00Z');
        config(['filesystems.disks.public.url' => 'https://portal.yottocode.com/storage']);
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en']);
        $base = ['tenant_id' => $tenant->id, 'audience' => InAppMessage::AUDIENCE_EVERYONE, 'active' => true];

        InAppMessage::create($base + [
            'type' => 'top_banner', 'title' => ['en' => 'Free delivery this weekend'], 'message' => ['en' => 'On every order, no minimum.'],
            'image' => ['url' => "in-app-messages/{$tenant->id}/truck.png", 'ratio' => 'square'],
            'link' => ['type' => 'landing_page', 'value' => 'back-to-school'], 'frequency' => 'once',
        ]);
        InAppMessage::create($base + [
            'type' => 'popup', 'title' => ['en' => '20% off everything'], 'button_label' => ['en' => 'See your cart'],
            'link' => ['type' => 'screen', 'value' => 'basket'], 'frequency' => 'every_open',
        ]);
        InAppMessage::create($base + [
            'type' => 'full_screen', 'title' => ['en' => 'The winter edit', 'ar' => 'تشكيلة الشتاء'], 'message' => ['en' => 'Coats, knits and boots, new this week.'],
            'image' => ['url' => "in-app-messages/{$tenant->id}/winter.jpg", 'ratio' => 'portrait'],
            'button_label' => ['en' => 'Shop the edit', 'ar' => 'تسوقي الآن'], 'link' => ['type' => 'collection', 'value' => 'winter-edit'],
            'frequency' => 'once', 'starts_at' => '2026-12-20 05:00:00', 'ends_at' => '2027-01-05 20:00:00',
        ]);

        $response = $this->getJson('/api/v1/in-app-messages', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertEquals(self::read('fixtures/in-app-messages-v1/messages.json'), json_decode($response->getContent(), false));

        $other = Tenant::create(['name' => 'Empty', 'status' => 'active']);
        $empty = $this->getJson('/api/v1/in-app-messages', ['X-App-Key' => $other->app_key])->assertOk();
        $this->assertEquals(self::read('fixtures/in-app-messages-v1/empty.json'), json_decode($empty->getContent(), false));
    }
}
