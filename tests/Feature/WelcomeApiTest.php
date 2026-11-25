<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\Welcome\WelcomeScreens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * GET /v1/welcome (card 3.2): the stored welcome/v1 document, per client, cached per client.
 */
class WelcomeApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private static function fixture(string $name): array
    {
        $json = file_get_contents(dirname(__DIR__, 2)."/contracts/fixtures/welcome-v1/{$name}.json");

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** A fixture without `ok`, i.e. the stored document. */
    private static function stored(string $name): array
    {
        $welcome = self::fixture($name);
        unset($welcome['ok']);

        return $welcome;
    }

    private function tenant(?array $welcome = null): Tenant
    {
        $tenant = Tenant::create(['name' => 'Client '.uniqid(), 'status' => 'active']);

        if ($welcome !== null) {
            $tenant->welcome_screens = $welcome;
            $tenant->save();
        }

        return $tenant;
    }

    private function welcome(Tenant $tenant)
    {
        return $this->getJson('/api/v1/welcome', ['X-App-Key' => $tenant->app_key]);
    }

    private function assertValid(array $response): void
    {
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));

        $this->assertSame([], $validator->validate(json_decode(json_encode($response)), WelcomeScreens::SCHEMA));
    }

    public static function fixtureNames(): array
    {
        return collect(['single-hero', 'carousel', 'benefits', 'disabled'])->mapWithKeys(fn ($n) => [$n => [$n]])->all();
    }

    #[DataProvider('fixtureNames')]
    public function test_serves_the_stored_welcome_screens_as_in_the_fixture(string $name): void
    {
        $response = $this->welcome($this->tenant(self::stored($name)))->assertOk();

        $this->assertSame(self::fixture($name), $response->json());
        $this->assertValid($response->json());
    }

    public function test_client_without_welcome_screens_gets_the_not_set_up_answer(): void
    {
        $response = $this->welcome($this->tenant())->assertOk();

        $this->assertSame(self::fixture('not-set-up'), $response->json());
        $this->assertValid($response->json());
    }

    public function test_requires_an_app_key(): void
    {
        $this->getJson('/api/v1/welcome')->assertNotFound()->assertJson(['ok' => false]);
        $this->getJson('/api/v1/welcome', ['X-App-Key' => 'nope'])->assertNotFound();
    }

    public function test_each_client_gets_its_own_welcome_screens(): void
    {
        $hero = $this->tenant(self::stored('single-hero'));
        $carousel = $this->tenant(self::stored('carousel'));
        $none = $this->tenant();

        $this->assertSame('single_hero', $this->welcome($hero)->json('preset'));
        $this->assertSame('carousel', $this->welcome($carousel)->json('preset'));
        $this->assertNull($this->welcome($none)->json('preset'));

        // Cached answers stay per client.
        $this->assertSame('single_hero', $this->welcome($hero)->json('preset'));
        $this->assertSame('carousel', $this->welcome($carousel)->json('preset'));
    }

    public function test_answer_is_cached_per_client_and_dropped_only_for_the_client_that_changed(): void
    {
        $a = $this->tenant(self::stored('single-hero'));
        $b = $this->tenant(self::stored('carousel'));

        $this->welcome($a)->assertOk();
        $this->welcome($b)->assertOk();
        $this->assertTrue(Cache::has(WelcomeScreens::cacheKey($a->id)));
        $this->assertTrue(Cache::has(WelcomeScreens::cacheKey($b->id)));

        // A write that bypasses the model is not seen until the entry expires: the answer is cached.
        DB::table('tenants')->where('id', $a->id)->update(['welcome_screens' => json_encode(self::stored('benefits'))]);
        $this->assertSame('single_hero', $this->welcome($a)->json('preset'));

        // Saving through the model drops only that client's entry.
        $a->refresh();
        $a->welcome_screens = self::stored('disabled');
        $a->save();

        $this->assertFalse(Cache::has(WelcomeScreens::cacheKey($a->id)));
        $this->assertTrue(Cache::has(WelcomeScreens::cacheKey($b->id)));
        $this->assertFalse($this->welcome($a)->json('enabled'));
        $this->assertSame('carousel', $this->welcome($b)->json('preset'));
    }

    public function test_unrelated_tenant_changes_keep_the_cached_answer(): void
    {
        $tenant = $this->tenant(self::stored('single-hero'));
        $this->welcome($tenant)->assertOk();

        $tenant->update(['name' => 'Renamed']);

        $this->assertTrue(Cache::has(WelcomeScreens::cacheKey($tenant->id)));
    }

    public function test_invalid_stored_welcome_screens_are_not_served(): void
    {
        Log::spy();
        $broken = self::stored('benefits');
        $broken['screens'][0]['items'][0]['icon'] = 'https://cdn.example.com/truck.png';

        $response = $this->welcome($this->tenant($broken))->assertOk();

        $this->assertSame(self::fixture('not-set-up'), $response->json());
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'do not match welcome/v1'))->once();
    }

    public function test_old_introduction_endpoint_still_answers(): void
    {
        $tenant = $this->tenant(self::stored('single-hero'));
        $tenant->intro_config = ['welcome_title' => 'Old', 'welcome_text' => 'Text', 'feature_sections' => []];
        $tenant->save();

        $this->getJson('/api/v1/introduction', ['X-App-Key' => $tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'introduction' => ['welcome_title' => 'Old']]);
    }
}
