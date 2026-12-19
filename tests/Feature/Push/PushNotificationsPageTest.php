<?php

namespace Tests\Feature\Push;

use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Pages\SendNotification;
use App\Filament\Resources\TenantResource;
use App\Models\AppConfiguration;
use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Push\PushAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Contract\PushV1ContractTest;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\FakesFirebase;
use Tests\Support\JsonSchemaValidator;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 8.10: the Push notifications page: audience choices with counts, the "When tapped, open"
 * picker writing data.link (contracts/push/v1), now or scheduled in the client's time zone, the
 * staff-only Advanced data, a test to the sender's phone, the phone preview and the history.
 */
class PushNotificationsPageTest extends TestCase
{
    use FakesFirebase;
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // Firebase's fakes first: setUpPortal() answers every other request.
        $this->fakeFirebase();
        $this->setUpPortal();

        $this->tenant = $this->withFirebase($this->landingClient('Acme', [
            'commerce_platform' => 'fake',
            'timezone' => 'Asia/Dubai',
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']],
            'default_language' => 'en',
        ]));
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        $this->owner = $this->makeClient($this->tenant);
        $this->actingAs($this->owner);
    }

    private function device(string $pushToken, ?string $language = null, ?string $customerId = null, ?Tenant $tenant = null): DeviceToken
    {
        $tenant ??= $this->tenant;
        $token = $customerId === null ? null : CustomerToken::create([
            'tenant_id' => $tenant->id,
            'token_hash' => hash('sha256', Str::random(40)),
            'customer_id' => $customerId,
            'platform_token' => 'store-session',
            'expires_at' => now()->addDays(14),
        ]);

        return DeviceToken::registerToken(tenantId: $tenant->id, pushToken: $pushToken, platform: 'ios', customerToken: $token, language: $language);
    }

    private function page(): Testable
    {
        return Livewire::test(SendNotification::class);
    }

    private function staffPage(?Tenant $tenant = null): Testable
    {
        $this->actingAs($this->makeStaff());

        return Livewire::withQueryParams(['client' => ($tenant ?? $this->tenant)->id])->test(SendNotification::class);
    }

    // ---------- Page, clients and staff ----------

    public function test_the_page_loads_for_a_client_with_plain_choices_and_no_json_field(): void
    {
        $this->get(SendNotification::getUrl())
            ->assertOk()
            ->assertSeeText('Who gets it')
            ->assertSeeText('Everyone')
            ->assertSeeText('Shoppers signed in')
            ->assertSeeText('One customer')
            ->assertSeeText('By language')
            ->assertSeeText('When tapped, open')
            ->assertSeeText('Send a test to my device')
            ->assertDontSeeText('Custom Data')
            ->assertDontSeeText('Advanced');

        $this->page()
            ->assertFormFieldIsHidden('custom_data')
            ->assertFormFieldExists('link.type');
    }

    public function test_a_client_cannot_send_extra_data(): void
    {
        $this->device('phone-1');

        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'link' => ['type' => 'screen', 'value' => 'home']])
            ->set('data.custom_data', '{"campaign": "sneaky"}')
            ->call('send')
            ->assertHasNoFormErrors();

        $this->assertSame(['link' => '{"type":"screen","value":"home"}'], $this->fcmSent[0]['message']['data']);
    }

    public function test_staff_open_it_for_a_client_and_keep_the_advanced_field(): void
    {
        $this->device('phone-1');

        $this->staffPage()
            ->assertSee('Push notifications · Acme')
            ->assertSeeText('Advanced')
            ->assertFormFieldIsVisible('custom_data')
            ->fillForm([
                'title' => ['en' => 'Hi'],
                'message' => ['en' => 'Sale'],
                'link' => ['type' => 'screen', 'value' => 'basket'],
                'custom_data' => '{"campaign": "winter-sale", "link": "overridden"}',
            ])
            ->call('send')
            ->assertHasNoFormErrors();

        $this->assertSame(['link' => '{"type":"screen","value":"basket"}', 'campaign' => 'winter-sale'], $this->fcmSent[0]['message']['data']);
        $this->assertSame($this->tenant->id, PushSend::sole()->tenant_id);
    }

    public function test_staff_without_a_client_go_to_the_client_list(): void
    {
        $this->actingAs($this->makeStaff());

        Livewire::test(SendNotification::class)->assertRedirect();
        $this->get(SendNotification::getUrl())->assertRedirect();
    }

    public function test_staff_reach_it_from_the_client_page(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertSee(SendNotification::getUrl(['client' => $this->tenant->id]), false);
    }

    // ---------- When tapped, open ----------

    /**
     * @return array<string, array{array{type: string, value: string}}>
     */
    public static function links(): array
    {
        return [
            'product' => [['type' => 'product', 'value' => 'fake-product-1']],
            'collection' => [['type' => 'collection', 'value' => 'fake-collection-women']],
            'category' => [['type' => 'category', 'value' => 'fake-collection-women']],
            'landing page' => [['type' => 'landing_page', 'value' => 'back-to-school']],
            'app screen' => [['type' => 'screen', 'value' => 'orders']],
            'web page' => [['type' => 'url', 'value' => 'https://acme.example.com/pages/gift-guide?utm_source=push&utm_campaign=winter']],
        ];
    }

    #[DataProvider('links')]
    public function test_each_link_type_writes_data_link_in_the_contract_shape(array $link): void
    {
        $this->device('phone-1');

        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'link' => $link])
            ->call('send')
            ->assertHasNoFormErrors();

        $data = $this->fcmSent[0]['message']['data'];
        $this->assertSame(['link'], array_keys($data));
        $this->assertSame($link, json_decode($data['link'], true));

        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate((object) $data, PushV1ContractTest::DATA));
        $this->assertSame([], $validator->validate(json_decode($data['link']), PushV1ContractTest::LINK));
    }

    public function test_no_link_only_opens_the_app(): void
    {
        $this->device('phone-1');

        $this->page()->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale']])->call('send')->assertHasNoFormErrors();

        $this->assertArrayNotHasKey('data', $this->fcmSent[0]['message']);
    }

    public function test_links_the_app_cannot_open_are_refused(): void
    {
        $this->device('phone-1');

        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'link' => ['type' => 'screen', 'value' => 'settings']])
            ->call('send')
            ->assertHasFormErrors(['link.value']);

        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'link' => ['type' => 'url', 'value' => 'javascript:alert(1)']])
            ->call('send')
            ->assertHasFormErrors(['link.value']);

        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'link' => ['type' => 'brand', 'value' => 'Maison Nour']])
            ->call('send')
            ->assertHasFormErrors(['link.type']);

        $this->assertSame([], $this->fcmSent);
    }

    // ---------- Audience ----------

    public function test_by_language_counts_and_reaches_the_phones_in_that_language(): void
    {
        $this->device('en-phone', 'en');
        $this->device('en-gb-phone', 'en-GB');
        $this->device('unknown-phone');
        $this->device('ar-phone', 'ar');
        $this->device('other-client', 'ar', tenant: $this->landingClient('Other'));

        $page = $this->page()
            ->assertSee('About 4 devices will get this notification')
            ->fillForm(['target' => PushAudience::LANGUAGE, 'language' => 'ar'])
            ->assertSee('About 1 device will get this notification')
            ->fillForm(['language' => 'en'])
            ->assertSee('About 3 devices will get this notification');

        $page->fillForm(['target' => PushAudience::LANGUAGE, 'language' => 'ar', 'title' => ['ar' => 'مرحبا'], 'message' => ['ar' => 'تخفيضات']])
            ->call('send')
            ->assertHasNoFormErrors();

        $this->assertSame(['ar-phone'], $this->fcmTokens());
        $send = PushSend::sole();
        $this->assertSame([PushAudience::LANGUAGE, ['language' => 'ar'], 1], [$send->target, $send->target_options, $send->device_count]);
    }

    public function test_a_language_the_client_does_not_have_is_refused(): void
    {
        $this->device('fr-phone', 'fr');

        $this->page()
            ->fillForm(['target' => PushAudience::LANGUAGE, 'language' => 'fr', 'title' => ['fr' => 'Salut'], 'message' => ['fr' => 'Soldes']])
            ->call('send')
            ->assertHasFormErrors(['language']);

        $this->assertSame([], $this->fcmSent);
    }

    public function test_by_language_is_not_offered_to_a_one_language_client(): void
    {
        $this->tenant->update(['languages' => [['code' => 'en', 'name' => 'English']], 'default_language' => 'en']);

        $this->get(SendNotification::getUrl())->assertOk()->assertSeeText('Everyone')->assertDontSeeText('By language');

        $this->page()
            ->fillForm(['target' => PushAudience::LANGUAGE, 'language' => 'en', 'title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale']])
            ->call('send')
            ->assertHasFormErrors(['target']);
    }

    public function test_the_device_count_for_signed_in_shoppers_and_one_customer(): void
    {
        KnownCustomer::create(['tenant_id' => $this->tenant->id, 'customer_id' => 'c-sara', 'email' => 'sara@example.com', 'first_name' => 'Sara', 'last_seen_at' => now()]);
        $this->device('sara-phone', 'en', 'c-sara');
        $this->device('sara-tablet', 'en', 'c-sara');
        $this->device('omar-phone', 'ar', 'c-omar');
        $this->device('guest');

        $this->page()
            ->fillForm(['target' => PushAudience::SIGNED_IN])
            ->assertSee('About 2 shoppers on 3 devices will get this notification')
            ->fillForm(['target' => PushAudience::CUSTOMER, 'customer_id' => 'c-sara'])
            ->assertSee('About 1 shopper on 2 devices will get this notification');
    }

    // ---------- Title and message ----------

    public function test_title_and_message_show_counters_against_what_phones_show(): void
    {
        $this->page()
            ->fillForm(['title' => ['en' => str_repeat('a', 12)], 'message' => ['en' => str_repeat('b', 151)]])
            ->assertSee('12 / '.SendNotification::TITLE_VISIBLE)
            ->assertSee('151 / '.SendNotification::MESSAGE_VISIBLE);

        $this->page()
            ->fillForm(['title' => ['en' => str_repeat('a', SendNotification::TITLE_MAX + 1)], 'message' => ['en' => 'Sale']])
            ->call('send')
            ->assertHasFormErrors(['title.en']);
    }

    // ---------- Schedule ----------

    public function test_a_scheduled_push_is_stored_in_utc_from_the_clients_time_zone_and_sent_when_due(): void
    {
        Carbon::setTestNow('2026-12-19 08:00:00');
        $this->device('phone-1');

        // 9:00 in Dubai (GMT+4) is 5:00 UTC.
        $this->page()
            ->fillForm(['title' => ['en' => 'Morning deal'], 'message' => ['en' => 'Today only'], 'link' => ['type' => 'screen', 'value' => 'basket'], 'when' => SendNotification::SEND_LATER, 'send_at' => '2026-12-20 09:00:00'])
            ->call('send')
            ->assertHasNoFormErrors()
            ->assertNotified('Notification scheduled');

        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_SCHEDULED, '2026-12-20 05:00:00', ['link' => '{"type":"screen","value":"basket"}'], 1], [
            $send->status, $send->scheduled_at->utc()->toDateTimeString(), $send->data, $send->device_count,
        ]);
        $this->assertSame([], $this->fcmSent);

        Carbon::setTestNow('2026-12-20 04:59:00');
        $this->artisan('push:send-scheduled')->assertSuccessful();
        $this->assertSame([], $this->fcmSent);

        $this->device('phone-2');
        Carbon::setTestNow('2026-12-20 05:00:30');
        $this->artisan('push:send-scheduled')->assertSuccessful();
        $this->artisan('push:send-scheduled')->assertSuccessful();

        $this->assertSame(['phone-1', 'phone-2'], $this->fcmTokens(), 'The audience is counted when it goes out, and it goes out once.');
        $this->assertSame('{"type":"screen","value":"basket"}', $this->fcmSent[0]['message']['data']['link']);
        $this->assertSame('Morning deal', $this->fcmSent[0]['message']['notification']['title']);
        $send->refresh();
        $this->assertSame([PushSend::STATUS_SENT, 2, '2026-12-20 05:00:30'], [$send->status, $send->recipients, $send->sent_at->utc()->toDateTimeString()]);
    }

    public function test_a_time_in_the_past_cannot_be_scheduled(): void
    {
        Carbon::setTestNow('2026-12-19 08:00:00');

        // 11:30 in Dubai is 7:30 UTC: already past.
        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'when' => SendNotification::SEND_LATER, 'send_at' => '2026-12-19 11:30:00'])
            ->call('send')
            ->assertHasFormErrors(['send_at']);

        $this->assertSame(0, PushSend::count());
    }

    public function test_a_scheduled_push_can_be_cancelled_only_by_its_client(): void
    {
        Carbon::setTestNow('2026-12-19 08:00:00');
        $this->device('phone-1');
        $this->page()
            ->fillForm(['title' => ['en' => 'Hi'], 'message' => ['en' => 'Sale'], 'when' => SendNotification::SEND_LATER, 'send_at' => '2026-12-20 09:00:00'])
            ->call('send');
        $send = PushSend::sole();

        $this->actingAs($this->makeClient($this->landingClient('Other')));
        Livewire::test(SendNotification::class)->call('cancelScheduled', $send->id)->assertNotified('Too late to cancel');
        $this->assertSame(PushSend::STATUS_SCHEDULED, $send->refresh()->status);

        $this->actingAs($this->owner);
        $this->page()
            ->assertSeeText('Scheduled')
            ->assertSee('20 Dec 2026, 09:00')
            ->call('cancelScheduled', $send->id)
            ->assertNotified('Scheduled notification cancelled');

        Carbon::setTestNow('2026-12-21 00:00:00');
        $this->artisan('push:send-scheduled')->assertSuccessful();
        $this->assertSame([PushSend::STATUS_CANCELLED, []], [$send->refresh()->status, $this->fcmSent]);
    }

    // ---------- Test to my device ----------

    public function test_a_test_goes_to_the_senders_own_phone_and_is_not_recorded(): void
    {
        KnownCustomer::create(['tenant_id' => $this->tenant->id, 'customer_id' => 'c-owner', 'email' => Str::upper($this->owner->email), 'last_seen_at' => now()]);
        $this->device('someone-else');
        $mine = $this->device('owner-phone', 'en', 'c-owner');
        $this->device('other-client', tenant: $this->landingClient('Other'));

        $page = $this->page()->fillForm(['title' => ['en' => 'Test title'], 'message' => ['en' => 'Test message'], 'link' => ['type' => 'landing_page', 'value' => 'back-to-school']]);

        $options = $page->instance()->testDeviceOptions();
        $this->assertSame($mine->id, array_key_first($options));
        $this->assertStringStartsWith('Your phone · iPhone', $options[$mine->id]);
        $this->assertCount(2, $options);

        $page->callAction('sendTest', ['device_id' => $mine->id])->assertNotified('Test sent');

        $this->assertSame(['owner-phone'], $this->fcmTokens());
        $this->assertSame(['title' => 'Test title', 'body' => 'Test message'], $this->fcmSent[0]['message']['notification']);
        $this->assertSame(['link' => '{"type":"landing_page","value":"back-to-school"}'], $this->fcmSent[0]['message']['data']);
        $this->assertSame(0, PushSend::count());
    }

    public function test_a_test_cannot_go_to_another_clients_phone(): void
    {
        $foreign = $this->device('other-client', tenant: $this->landingClient('Other'));

        $this->page()
            ->fillForm(['title' => ['en' => 'Test'], 'message' => ['en' => 'Test']])
            ->callAction('sendTest', ['device_id' => $foreign->id]);

        $this->assertSame([], $this->fcmSent);
    }

    // ---------- Preview ----------

    public function test_the_preview_shows_the_message_with_the_clients_app_name_on_both_phones(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme Style', 'primary_color' => '#112233']]]);

        $this->page()
            ->assertSee('data-yc-push-device="ios"', false)
            ->assertSee('Your title')
            ->fillForm(['title' => ['en' => 'Winter sale'], 'message' => ['en' => 'Up to 50% off coats']])
            ->assertSee('Winter sale')
            ->assertSee('Up to 50% off coats')
            ->assertSee('--yc-app-primary: #112233', false)
            ->assertDontSee('Acme Style')
            ->call('showPreviewOn', 'android')
            ->assertSet('previewDevice', 'android')
            ->assertSee('data-yc-push-device="android"', false)
            ->assertSee('Acme Style')
            ->assertSee('Winter sale')
            ->call('showPreviewOn', 'symbian')
            ->assertSet('previewDevice', 'ios');
    }

    // ---------- History ----------

    public function test_the_history_lists_sends_with_firebase_counts_only(): void
    {
        $this->device('phone-1');
        $this->device('phone-2');
        $this->fcmRespond = fn (string $token) => $token === 'phone-2' ? self::fcmError(500, 'INTERNAL', 'Internal error') : null;

        $page = $this->page()->fillForm(['title' => ['en' => 'Flash sale'], 'message' => ['en' => 'Two hours only']])->call('send');
        $send = PushSend::sole();

        $this->assertSame('yc-push-'.$send->id, $this->fcmSent[0]['message']['fcm_options']['analytics_label']);
        $page->assertSeeText('Flash sale')
            ->assertSeeText('Partly sent')
            ->assertSeeText('Sent: 1 of 2 devices')
            ->assertSee('yc-push-'.$send->id)
            ->assertDontSeeText('Opened: ')
            ->assertDontSeeText('Delivered: ');
    }

    // ---------- Device language (API) ----------

    public function test_devices_register_their_language_and_keep_it_when_it_is_left_out(): void
    {
        $headers = ['X-App-Key' => $this->tenant->app_key];

        $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'tok-1', 'language' => 'ar'], $headers)->assertCreated();
        $this->assertSame('ar', DeviceToken::sole()->language);

        $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'tok-1', 'platform' => 'ios'], $headers)->assertCreated();
        $this->assertSame('ar', DeviceToken::sole()->language);

        $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'tok-1', 'language' => 'pt-BR'], $headers)->assertCreated();
        $this->assertSame('pt-BR', DeviceToken::sole()->language);

        $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'tok-1', 'language' => 'English'], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('language', 'errors');
    }

    // ---------- QA follow-up ----------

    public function test_more_due_pushes_than_one_page_are_all_sent(): void
    {
        $this->device('phone-1');

        foreach (range(1, 5) as $i) {
            PushSend::create([
                'tenant_id' => $this->tenant->id, 'target' => PushAudience::ALL_DEVICES, 'title' => "Due {$i}", 'message' => 'Sale',
                'device_count' => 1, 'customer_count' => 0, 'failed_count' => 0, 'status' => PushSend::STATUS_SCHEDULED,
                'scheduled_at' => now()->subMinutes(10 - $i),
            ]);
        }

        // Pages of two: each sent push leaves the filter, which an offset would skip over.
        $this->artisan('push:send-scheduled', ['--chunk' => 2])->assertSuccessful();

        $this->assertSame(0, PushSend::where('status', PushSend::STATUS_SCHEDULED)->count());
        $this->assertSame(['Due 1', 'Due 2', 'Due 3', 'Due 4', 'Due 5'], collect($this->fcmSent)->pluck('message.notification.title')->sort()->values()->all());
    }

    public function test_a_web_link_must_be_http_or_https_even_from_raw_state(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html,hi', 'myapp://home', 'https://', '//evil.example.com'] as $bad) {
            $this->assertNull(LinkPicker::toContract(['type' => 'url', 'value' => $bad], LinkPicker::PUSH_TYPES), $bad);
        }
        $this->assertSame(['type' => 'url', 'value' => 'https://acme.example.com/a'], LinkPicker::toContract(['type' => 'url', 'value' => 'https://acme.example.com/a'], LinkPicker::PUSH_TYPES));

        // The test send reads the form's raw state: a javascript: link is left out.
        $mine = $this->device('owner-phone');
        $this->page()
            ->fillForm(['title' => ['en' => 'Test'], 'message' => ['en' => 'Test']])
            ->set('data.link', ['type' => 'url', 'value' => 'javascript:alert(1)'])
            ->callAction('sendTest', ['device_id' => $mine->id]);

        $this->assertArrayNotHasKey('data', $this->fcmSent[0]['message']);
    }

    public function test_a_phone_language_the_client_no_longer_offers_counts_as_the_default(): void
    {
        $this->device('en-phone', 'en');
        $this->device('ar-phone', 'ar');
        $this->device('fr-phone', 'fr');
        $this->device('fr-ca-phone', 'fr-CA');

        $audience = app(PushAudience::class);

        $this->assertSame(3, $audience->count($this->tenant, PushAudience::LANGUAGE, ['language' => 'en'])['devices'], 'en plus the two French phones');
        $this->assertSame(1, $audience->count($this->tenant, PushAudience::LANGUAGE, ['language' => 'ar'])['devices']);
        $this->assertSame(['en-phone', 'fr-ca-phone', 'fr-phone'], $audience->pushTokens($this->tenant, PushAudience::LANGUAGE, ['language' => 'en'])->sort()->values()->all());
    }
}
