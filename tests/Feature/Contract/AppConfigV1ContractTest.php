<?php

namespace Tests\Feature\Contract;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\Theme;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\FakesFirebase;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the app config contract (contracts/app-config/v1, card 3.5) and every fixture in
 * contracts/fixtures/app-config-v1, which the mobile app is also tested against. The API's
 * answer for each fixture's client must equal the fixture.
 */
class AppConfigV1ContractTest extends TestCase
{
    use FakesFirebase;
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const SCHEMA = self::BASE_URI.'app-config/v1/app-config.schema.json';

    /** Fixture => [theme key, stored config]. */
    private const CLIENTS = [
        'default' => ['fashion', ['basic' => ['app_name' => 'Maison']]],
        'branded-grocery' => ['grocery', [
            'basic' => ['app_name' => 'Fresh Market', 'primary_color' => '#0b5fff', 'secondary_color' => '#FF6B00'],
            'contact' => ['email' => 'orders@freshmarket.example'],
            'static_pages' => [
                'privacy_policy' => 'https://freshmarket.example/privacy',
                'return_policy' => null,
                'shipping_policy' => 'https://freshmarket.example/shipping',
                'payment_policy' => null,
                'about_us' => 'https://freshmarket.example/about',
                'terms_and_conditions' => 'https://freshmarket.example/terms',
                'faq' => 'https://freshmarket.example/faq',
                'contact_us' => 'https://freshmarket.example/contact',
            ],
            'checkout' => ['currency' => 'AED', 'minimum_order_amount' => 6000, 'free_delivery_threshold' => 15000],
            'store' => ['delivery_eta_text' => ['en' => 'Delivery in 60 minutes', 'ar' => 'التوصيل خلال 60 دقيقة']],
            // Card 8.11: served as analytics {enabled}; the property id stays in the portal.
            'analytics' => ['enabled' => true, 'ga4_property_id' => '123456789'],
        ]],
    ];

    /** Card 8.11: clients whose Firebase project is connected (analytics needs it). */
    private const FIREBASE_CONNECTED = ['branded-grocery'];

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
        return collect(glob(self::contractsDir().'/fixtures/app-config-v1/*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/app-config-v1/'.basename($f)]])
            ->all();
    }

    public function test_schema_id_matches_path_and_uses_only_supported_keywords(): void
    {
        $this->assertSame(self::SCHEMA, $this->validator->load(self::SCHEMA)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords(self::SCHEMA));
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_the_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::SCHEMA));
    }

    public function test_api_answers_each_fixture_for_its_client(): void
    {
        config(['app.url' => 'https://yottocode.com', 'commerce.checkout.guest_email' => 'info@yottocode.com']);

        foreach (self::CLIENTS as $case => [$theme, $config]) {
            $tenant = Tenant::create(['name' => $case, 'status' => 'active', 'theme_id' => Theme::where('key', $theme)->value('id')]);

            if (in_array($case, self::FIREBASE_CONNECTED, true)) {
                $tenant->forceFill([
                    'firebase_service_account' => self::serviceAccount(),
                    'firebase_android_config' => self::googleServicesJson(),
                    'firebase_ios_config' => self::googleServiceInfoPlist(),
                ])->save();
            }
            AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => $config]);

            $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->assertOk();

            $this->assertSame(
                json_decode(file_get_contents(self::contractsDir()."/fixtures/app-config-v1/{$case}.json"), true),
                $response->json(),
                "app-config-v1/{$case}.json",
            );
        }
    }

    public static function brokenPayloads(): array
    {
        return [
            'no guest email' => ['default', function (stdClass $c) {
                unset($c->config->checkout->guest_email);
            }, "missing required 'guest_email'"],
            'guest email not an email' => ['default', function (stdClass $c) {
                $c->config->checkout->guest_email = 'info';
            }, 'does not match'],
            'relative return url' => ['default', function (stdClass $c) {
                $c->config->checkout->return_urls->tamara->success = '/payments/tamara/success';
            }, 'does not match'],
            'return url with a query' => ['default', function (stdClass $c) {
                $c->config->checkout->return_urls->tabby->cancel .= '?session=1';
            }, 'does not match'],
            'tamara without failure' => ['default', function (stdClass $c) {
                unset($c->config->checkout->return_urls->tamara->failure);
            }, "missing required 'failure'"],
            'tap without redirect' => ['default', function (stdClass $c) {
                $c->config->checkout->return_urls->tap = new stdClass;
            }, "missing required 'redirect'"],
            'old olivapp scheme' => ['default', function (stdClass $c) {
                $c->config->checkout->return_urls->tap->redirect = 'olivapp://payment/callback';
            }, 'does not match'],
            'theme colour not hex' => ['branded-grocery', function (stdClass $c) {
                $c->config->theme->colors->primary = 'blue';
            }, 'does not match'],
            'theme without on_primary' => ['branded-grocery', function (stdClass $c) {
                unset($c->config->theme->colors->on_primary);
            }, "missing required 'on_primary'"],
            'minimum order as decimal' => ['branded-grocery', function (stdClass $c) {
                $c->config->checkout->minimum_order_amount = 60.5;
            }, 'expected integer'],
            'terms page over http' => ['branded-grocery', function (stdClass $c) {
                $c->config->static_pages->terms_and_conditions = 'http://freshmarket.example/terms';
            }, 'does not match'],
            'faq page relative' => ['branded-grocery', function (stdClass $c) {
                $c->config->static_pages->faq = '/faq';
            }, 'does not match'],
            'privacy page over http' => ['branded-grocery', function (stdClass $c) {
                $c->config->static_pages->privacy_policy = 'http://freshmarket.example/privacy';
            }, 'privacy_policy'],
            'about us page relative' => ['branded-grocery', function (stdClass $c) {
                $c->config->static_pages->about_us = '/about';
            }, 'about_us'],
            'delivery text with a null language' => ['branded-grocery', function (stdClass $c) {
                $c->config->store->delivery_eta_text->ar = null;
            }, 'delivery_eta_text'],
            'delivery text as a plain string' => ['branded-grocery', function (stdClass $c) {
                $c->config->store->delivery_eta_text = 'Delivery in 60 minutes';
            }, 'delivery_eta_text'],
            'contact us page null' => ['branded-grocery', function (stdClass $c) {
                $c->config->static_pages->contact_us = null;
            }, 'expected string'],
            'no checkout' => ['default', function (stdClass $c) {
                unset($c->config->checkout);
            }, "missing required 'checkout'"],
            'no analytics' => ['default', function (stdClass $c) {
                unset($c->config->analytics);
            }, "missing required 'analytics'"],
            'analytics enabled as a string' => ['branded-grocery', function (stdClass $c) {
                $c->config->analytics->enabled = 'true';
            }, 'expected boolean'],
            'analytics with the property id' => ['branded-grocery', function (stdClass $c) {
                $c->config->analytics->ga4_property_id = '123456789';
            }, 'ga4_property_id'],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(string $fixture, Closure $break, string $expectedError): void
    {
        $payload = self::read("fixtures/app-config-v1/{$fixture}.json");
        $this->assertSame([], $this->validator->validate($payload, self::SCHEMA));
        $break($payload);

        $errors = $this->validator->validate($payload, self::SCHEMA);

        $this->assertNotSame([], $errors);
        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }
}
