<?php

namespace Tests\Feature;

use App\Enums\AppStatus;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 6.2: the app status (card 5.3) is between the client and YottoCode. The mobile app never
 * receives it, nor the reason staff gave for "Needs your action".
 */
class AppStatusNotInApiTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Send us your App Store account details';

    /** @return array<string, array{string}> */
    public static function endpoints(): array
    {
        return [
            'ping' => ['/api/v1/ping'],
            'home' => ['/api/v1/home'],
            'welcome' => ['/api/v1/welcome'],
            'introduction' => ['/api/v1/introduction'],
            'app config' => ['/api/v1/app-config'],
            'payment settings' => ['/api/v1/payment-settings'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_the_mobile_api_does_not_return_the_app_status(string $uri): void
    {
        $tenant = Tenant::create(['name' => 'Waiting client', 'status' => 'active']);
        $tenant->forceFill([
            'app_status' => AppStatus::NeedsAction,
            'app_status_reason' => self::REASON,
            'app_status_changed_at' => now(),
        ])->save();

        $body = $this->getJson($uri, ['X-App-Key' => $tenant->app_key])->assertOk()->getContent();

        $this->assertStringNotContainsString('app_status', $body);
        $this->assertStringNotContainsString(AppStatus::NeedsAction->value, $body);
        $this->assertStringNotContainsString(self::REASON, $body);
    }
}
