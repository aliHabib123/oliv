<?php

namespace Tests\Feature\Push;

use App\Filament\Pages\SendNotification;
use App\Models\DeviceToken;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Push\Firebase\FirebaseNotConfigured;
use App\Services\Push\PushAudience;
use App\Services\Push\PushSender;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\FakesFirebase;
use Tests\TestCase;

/**
 * Card 3.20: pushes go through FCM HTTP v1 with each client's own service account; tokens FCM
 * reports as gone are removed; a client without Firebase keys gets a clear refusal.
 */
class FirebaseMessagingTest extends TestCase
{
    use FakesFirebase;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeFirebase();
        $this->setUpPortal();
        $this->tenant = $this->withFirebase(Tenant::create(['name' => 'Acme', 'status' => 'active']));
    }

    private function devices(Tenant $tenant, string ...$tokens): void
    {
        foreach ($tokens as $token) {
            DeviceToken::registerToken(tenantId: $tenant->id, pushToken: $token);
        }
    }

    private function send(array $tokens, ?array $data = null, ?Tenant $tenant = null): array
    {
        return app(FirebaseMessaging::class)->send($tenant ?? $this->tenant, $tokens, 'Sale', 'Half price today', $data);
    }

    public function test_the_access_token_comes_from_the_service_account_and_is_cached_per_client(): void
    {
        $other = $this->withFirebase(Tenant::create(['name' => 'Other', 'status' => 'active']), 'other-app');

        $this->send(['a']);
        $this->send(['b']);
        $this->send(['c'], tenant: $other);

        $this->assertSame(2, $this->oauthCalls, 'One token per client, reused until it expires.');
        $this->assertSame(['Bearer ya29.test-1', 'Bearer ya29.test-1', 'Bearer ya29.test-2'], array_column($this->fcmSent, 'authorization'));
        $this->assertSame(['acme-app', 'acme-app', 'other-app'], array_column($this->fcmSent, 'project'));

        $cached = Cache::get(FirebaseMessaging::tokenCacheKey($this->tenant->id, $this->tenant->firebase_service_account));
        $this->assertIsString($cached);
        $this->assertStringNotContainsString('ya29', $cached, 'Cached encrypted.');
    }

    public function test_the_token_request_is_a_signed_jwt_to_googles_endpoint_only(): void
    {
        $this->tenant->forceFill(['firebase_service_account' => self::serviceAccount(overrides: ['token_uri' => 'https://attacker.example/token'])])->save();

        $this->send(['a']);

        $request = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->first(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com'));
        $this->assertNotNull($request);
        $this->assertSame('https://oauth2.googleapis.com/token', $request->url());
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $request['grant_type']);

        [, $claims] = explode('.', $request['assertion']);
        $claims = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);
        $this->assertSame('firebase-adminsdk@acme-app.iam.gserviceaccount.com', $claims['iss']);
        $this->assertSame(FirebaseMessaging::SCOPE, $claims['scope']);
    }

    public function test_the_message_keeps_the_deep_link_data_as_fcm_strings(): void
    {
        $result = $this->send(['device-1'], [
            'link' => ['type' => 'product', 'value' => '123'],
            'campaign' => 'winter',
            'count' => 3,
            'flag' => true,
            'empty' => null,
            'from' => 'reserved',
            'google.c.a' => 'reserved',
        ]);

        $this->assertSame(['sent' => 1, 'failed' => 0, 'removed' => [], 'error' => null], $result);
        $this->assertSame([
            'token' => 'device-1',
            'notification' => ['title' => 'Sale', 'body' => 'Half price today'],
            'android' => ['priority' => 'high', 'notification' => ['sound' => 'default']],
            'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
            'data' => [
                'link' => '{"type":"product","value":"123"}',
                'campaign' => 'winter',
                'count' => '3',
                'flag' => 'true',
            ],
        ], $this->fcmSent[0]['message']);
    }

    public function test_unregistered_and_invalid_tokens_are_removed(): void
    {
        $this->devices($this->tenant, 'good', 'gone', 'invalid', 'payload-problem');
        $this->devices($otherTenant = Tenant::create(['name' => 'Other', 'status' => 'active']), 'gone');
        $this->fcmRespond = fn (string $token) => match ($token) {
            'gone' => self::unregistered(),
            'invalid' => self::invalidToken(),
            'payload-problem' => self::fcmError(400, 'INVALID_ARGUMENT', 'Invalid value at \'message.data[0].value\'', [
                ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.data[0].value']]],
            ]),
            default => null,
        };

        $result = $this->send(['good', 'gone', 'invalid', 'payload-problem']);

        $this->assertSame([1, 3, ['gone', 'invalid']], [$result['sent'], $result['failed'], $result['removed']]);
        $this->assertStringStartsWith('INVALID_ARGUMENT: Invalid value at', $result['error'], 'An error about the message is reported before device errors.');
        $this->assertSame(['good', 'payload-problem'], DeviceToken::where('tenant_id', $this->tenant->id)->orderBy('push_token')->pluck('push_token')->all());
        $this->assertSame(['gone'], DeviceToken::where('tenant_id', $otherTenant->id)->pluck('push_token')->all(), 'Another client\'s device is kept.');
    }

    public function test_many_devices_are_sent_concurrently_in_chunks(): void
    {
        $tokens = array_map(fn (int $i) => "device-{$i}", range(1, FirebaseMessaging::CONCURRENCY * 2 + 3));

        $result = $this->send($tokens);

        $this->assertSame(count($tokens), $result['sent']);
        $this->assertSame(count($tokens), count(array_unique($this->fcmTokens())));
        $this->assertSame(1, $this->oauthCalls);
    }

    public function test_a_refused_server_key_fails_the_send_without_crashing(): void
    {
        $this->oauthRespond = fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400);

        $result = $this->send(['a', 'b']);

        $this->assertSame(['sent' => 0, 'failed' => 2, 'removed' => [], 'error' => 'Google refused the Firebase server key: Invalid JWT Signature.'], $result);
        $this->assertSame([], $this->fcmSent);
    }

    public function test_an_unauthenticated_answer_drops_the_cached_access_token(): void
    {
        $this->send(['a']);
        $this->fcmRespond = fn () => self::fcmError(401, 'THIRD_PARTY_AUTH_ERROR', 'Request had invalid authentication credentials.');

        $result = $this->send(['a']);
        $this->fcmRespond = null;
        $this->send(['a']);

        $this->assertSame(1, $result['failed']);
        $this->assertSame([], $result['removed']);
        $this->assertSame(2, $this->oauthCalls);
    }

    public function test_a_client_without_firebase_keys_is_refused_with_a_clear_message(): void
    {
        Log::spy();
        $bare = Tenant::create(['name' => 'Bare', 'status' => 'active']);
        $this->devices($bare, 'device-1');

        try {
            $this->send(['device-1'], tenant: $bare);
            $this->fail('Sent without keys.');
        } catch (FirebaseNotConfigured $e) {
            $this->assertSame('Push notifications aren\'t set up for this app yet. Contact YottoCode support.', $e->getMessage());
        }

        $this->actingAs($this->makeClient($bare));
        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::ALL_DEVICES, 'title' => ['en' => 'Hello'], 'message' => ['en' => 'Sale today']])
            ->call('send')
            ->assertNotified(Notification::make()->title('Failed to send notification')->body('Push notifications aren\'t set up for this app yet. Contact YottoCode support.')->danger());

        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_FAILED, 0, 1], [$send->status, $send->recipients, $send->failed_count]);
        $this->assertSame([], $this->fcmSent);
        $this->assertSame(0, $this->oauthCalls);
        Log::shouldHaveReceived('warning')->with('Push refused: the client has no Firebase server key', ['tenant_id' => $bare->id])->atLeast()->once();
    }

    public function test_staff_extra_data_must_be_a_json_object(): void
    {
        $this->devices($this->tenant, 'device-1');
        $this->actingAs($this->makeStaff());

        foreach (['not json', '["a"]'] as $data) {
            Livewire::withQueryParams(['client' => $this->tenant->id])->test(SendNotification::class)
                ->fillForm(['target' => PushAudience::ALL_DEVICES, 'title' => ['en' => 'Hello'], 'message' => ['en' => 'Sale'], 'custom_data' => $data])
                ->call('send')
                ->assertHasFormErrors(['custom_data']);
        }

        Livewire::withQueryParams(['client' => $this->tenant->id])->test(SendNotification::class)
            ->fillForm(['target' => PushAudience::ALL_DEVICES, 'title' => ['en' => 'Hello'], 'message' => ['en' => 'Sale'], 'custom_data' => '{"link": {"type": "category", "value": "shoes"}}'])
            ->call('send')
            ->assertHasNoFormErrors()
            ->assertNotified('Notification sent successfully');

        $this->assertSame(['link' => '{"type":"category","value":"shoes"}'], $this->fcmSent[0]['message']['data']);
    }

    public function test_a_large_send_reports_that_it_is_going_out_in_the_background(): void
    {
        config(['queue.default' => 'database']);
        foreach (array_chunk(range(1, PushSender::INLINE_LIMIT + 1), 500) as $numbers) {
            DeviceToken::insert(array_map(fn (int $i) => [
                'tenant_id' => $this->tenant->id, 'push_token' => "device-{$i}", 'provider' => 'firebase', 'created_at' => now(), 'updated_at' => now(),
            ], $numbers));
        }
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::ALL_DEVICES, 'title' => ['en' => 'Hello'], 'message' => ['en' => 'Sale']])
            ->call('send')
            ->assertNotified(Notification::make()->title('Notification is being sent')->body('Sending to '.(PushSender::INLINE_LIMIT + 1).' device(s) in the background.')->success());

        $this->assertSame(PushSend::STATUS_SENDING, PushSend::sole()->status);
        $this->assertSame([], $this->fcmSent);

        // The suite's process is past the worker's default 128 MB, which would stop it after one job.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);

        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_SENT, PushSender::INLINE_LIMIT + 1, 0], [$send->status, $send->recipients, $send->failed_count]);
    }
}
