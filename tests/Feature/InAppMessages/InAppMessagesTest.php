<?php

namespace Tests\Feature\InAppMessages;

use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Pages\Notifications;
use App\Models\AppConfiguration;
use App\Models\CustomerToken;
use App\Models\InAppMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 8.10: the In-app messages page (types, fields, picture shape, "When tapped, open", audience,
 * dates, preview in the client's branding) and GET /v1/in-app-messages (contracts/in-app-messages/v1).
 */
class InAppMessagesTest extends TestCase
{
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private const SCHEMA = 'https://contracts.yottocode.com/in-app-messages/v1/in_app_messages.schema.json';

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Carbon::setTestNow('2026-12-19 08:00:00');

        $this->tenant = $this->landingClient('Acme', [
            'commerce_platform' => 'fake',
            'timezone' => 'Asia/Dubai',
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']],
            'default_language' => 'en',
        ]);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        $this->owner = $this->makeClient($this->tenant);
        $this->actingAs($this->owner);
    }

    private function page(): Testable
    {
        return Livewire::test(Notifications::class);
    }

    private function fill(array $form): Testable
    {
        return $this->page()->fillForm($form + ['title' => ['en' => 'Winter sale']]);
    }

    private function feed(array $headers = [], ?Tenant $tenant = null): TestResponse
    {
        $response = $this->getJson('/api/v1/in-app-messages', ['X-App-Key' => ($tenant ?? $this->tenant)->app_key] + $headers)->assertOk();
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), self::SCHEMA));

        return $response;
    }

    private function message(array $attributes = []): InAppMessage
    {
        return InAppMessage::create($attributes + [
            'tenant_id' => $this->tenant->id,
            'type' => InAppMessage::TYPE_POPUP,
            'title' => ['en' => 'Hello'],
            'audience' => InAppMessage::AUDIENCE_EVERYONE,
            'frequency' => InAppMessage::FREQUENCY_ONCE,
            'active' => true,
        ]);
    }

    private function signedInToken(): string
    {
        $token = Str::random(40);
        CustomerToken::create([
            'tenant_id' => $this->tenant->id,
            'token_hash' => hash('sha256', $token),
            'customer_id' => 'c-sara',
            'platform_token' => 'store-session',
            'expires_at' => now()->addDays(14),
            'last_used_at' => now(),
        ]);

        return $token;
    }

    // ---------- Page ----------

    public function test_the_page_shows_plain_type_cards_and_no_colour_pickers(): void
    {
        $this->get(Notifications::getUrl())
            ->assertOk()
            ->assertSee('<h1', false)
            ->assertSeeText('In-app messages')
            ->assertSeeText('Top banner')
            ->assertSeeText('A small card at the top. Shoppers tap it or swipe it away.')
            ->assertSeeText('Pop-up')
            ->assertSeeText('Bottom sheet')
            ->assertSeeText('Full screen')
            ->assertSeeText('When tapped, open')
            ->assertSeeText('Who sees it')
            ->assertDontSeeText('Message type selector')
            ->assertDontSee('type="color"', false)
            ->assertDontSeeText('Background color');
    }

    public function test_fields_follow_the_screen_order(): void
    {
        $html = $this->page()->html();
        $positions = array_map(fn (string $path): int|false => strpos($html, $path), ['data.image.url', 'data.title.en', 'data.message.en', 'data.button_label.en', 'data.link.type']);

        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'picture, title, message, button, link');

        // A top banner has no button: the whole card is tapped.
        $this->page()->call('chooseType', InAppMessage::TYPE_TOP_BANNER)->assertFormFieldIsHidden('button_label.en');
    }

    public function test_the_picture_is_cropped_to_the_types_shape(): void
    {
        $page = $this->page();

        foreach (InAppMessage::RATIO_NAMES as $type => $name) {
            $page->call('chooseType', $type);
            $upload = collect($page->instance()->form->getFlatFields())->first(fn ($field) => $field->getStatePath() === 'data.image.url');

            $this->assertInstanceOf(FileUpload::class, $upload);
            $this->assertSame(InAppMessage::RATIOS[$name], $upload->getImageAspectRatio(), $type);
        }
    }

    public function test_changing_type_drops_a_picture_cropped_for_another_shape(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put("in-app-messages/{$this->tenant->id}/a.jpg", 'jpeg');
        $message = $this->message(['image' => ['url' => "in-app-messages/{$this->tenant->id}/a.jpg", 'ratio' => 'landscape']]);

        Livewire::withQueryParams(['message' => $message->id])->test(Notifications::class)
            ->call('chooseType', InAppMessage::TYPE_BOTTOM_SHEET)
            ->assertNotified('Upload the picture again')
            ->assertSet('data.image', null)
            ->assertSet('data.type', InAppMessage::TYPE_BOTTOM_SHEET);
    }

    public function test_a_full_screen_message_needs_a_picture(): void
    {
        $this->page()
            ->call('chooseType', InAppMessage::TYPE_FULL_SCREEN)
            ->fillForm(['title' => ['en' => 'Winter']])
            ->call('save')
            ->assertHasFormErrors(['image.url']);

        $this->assertSame(0, InAppMessage::count());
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
            'app screen' => [['type' => 'screen', 'value' => 'wishlist']],
            'web page' => [['type' => 'url', 'value' => 'https://acme.example.com/pages/gift-guide']],
        ];
    }

    #[DataProvider('links')]
    public function test_the_button_link_is_saved_and_served_as_a_push_link(array $link): void
    {
        $this->fill(['button_label' => ['en' => 'Shop now'], 'link' => $link])->call('save')->assertHasNoFormErrors()->assertNotified('Message saved');

        $this->assertSame($link, InAppMessage::sole()->link);
        $served = $this->feed()->json('messages.0');
        $this->assertSame([$link, ['en' => 'Shop now']], [$served['link'], $served['button_label']]);

        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode(json_encode($served['link'])), 'https://contracts.yottocode.com/push/v1/push_link.schema.json'));
    }

    public function test_the_picker_offers_the_same_destinations_as_push(): void
    {
        $type = collect($this->page()->instance()->form->getFlatFields())->first(fn ($field) => $field->getStatePath() === 'data.link.type');

        $this->assertSame(LinkPicker::PUSH_TYPES, array_keys($type->getOptions()));
    }

    public function test_a_link_needs_a_button_label_except_on_a_top_banner(): void
    {
        $this->fill(['link' => ['type' => 'screen', 'value' => 'basket']])->call('save')->assertHasErrors(['data.button_label.en']);
        $this->assertSame(0, InAppMessage::count());

        $this->page()
            ->call('chooseType', InAppMessage::TYPE_TOP_BANNER)
            ->fillForm(['title' => ['en' => 'Free delivery'], 'button_label' => ['en' => 'Ignored'], 'link' => ['type' => 'screen', 'value' => 'basket']])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(InAppMessage::sole()->button_label);
        $this->assertNull($this->feed()->json('messages.0.button_label'));
    }

    public function test_links_the_app_cannot_open_are_refused(): void
    {
        $this->fill(['button_label' => ['en' => 'Go'], 'link' => ['type' => 'screen', 'value' => 'settings']])->call('save')->assertHasFormErrors(['link.value']);
        $this->fill(['button_label' => ['en' => 'Go'], 'link' => ['type' => 'landing_page', 'value' => 'brands-sale']])->call('save')->assertHasErrors(['data.link.value']);

        $this->assertSame(0, InAppMessage::count());
    }

    // ---------- Audience ----------

    public function test_the_audience_decides_who_gets_each_message(): void
    {
        $everyone = $this->message(['title' => ['en' => 'Everyone']]);
        $signedIn = $this->message(['title' => ['en' => 'Signed in'], 'audience' => InAppMessage::AUDIENCE_SIGNED_IN]);
        $guests = $this->message(['title' => ['en' => 'Guests'], 'audience' => InAppMessage::AUDIENCE_GUESTS]);
        $arabic = $this->message(['title' => ['ar' => 'عربي', 'en' => 'Arabic'], 'audience' => InAppMessage::AUDIENCE_LANGUAGE, 'audience_language' => 'ar']);
        $this->message(['tenant_id' => $this->landingClient('Other')->id, 'title' => ['en' => 'Other client']]);

        $ids = fn (TestResponse $response): array => array_column($response->json('messages'), 'id');

        $this->assertSame([$guests->id, $everyone->id], $ids($this->feed()));
        $this->assertSame([$guests->id, $everyone->id], $ids($this->feed(['X-Customer-Token' => Str::random(40)])), 'an invalid token is a guest');
        $this->assertSame([$signedIn->id, $everyone->id], $ids($this->feed(['X-Customer-Token' => $this->signedInToken()])));
        $this->assertSame([$arabic->id, $guests->id, $everyone->id], $ids($this->feed(['Accept-Language' => 'ar-AE,en;q=0.8'])));
        $this->assertSame([$guests->id, $everyone->id], $ids($this->feed(['Accept-Language' => 'fr'])), 'unknown language: the default');
    }

    public function test_the_audience_is_saved_from_the_page_and_by_language_needs_two_languages(): void
    {
        $this->fill(['audience' => InAppMessage::AUDIENCE_LANGUAGE, 'audience_language' => 'ar'])->call('save')->assertHasNoFormErrors();
        $this->assertSame([InAppMessage::AUDIENCE_LANGUAGE, 'ar'], [InAppMessage::sole()->audience, InAppMessage::sole()->audience_language]);

        $this->fill(['audience' => InAppMessage::AUDIENCE_LANGUAGE, 'audience_language' => 'fr'])->call('save')->assertHasFormErrors(['audience_language']);

        $this->tenant->update(['languages' => [['code' => 'en', 'name' => 'English']], 'default_language' => 'en']);
        $this->owner->unsetRelation('tenant');
        $this->get(Notifications::getUrl())->assertOk()->assertSeeText('Shoppers not signed in')->assertDontSee('value="language"', false);
    }

    // ---------- Dates ----------

    public function test_dates_are_typed_in_the_clients_time_zone_and_decide_when_it_shows(): void
    {
        // 9:00 and 20:00 in Dubai (GMT+4) are 5:00 and 16:00 UTC.
        $this->fill(['starts_at' => '2026-12-20 09:00:00', 'ends_at' => '2026-12-21 20:00:00'])->call('save')->assertHasNoFormErrors()
            ->assertNotified('Message saved');

        $message = InAppMessage::sole();
        $this->assertSame(['2026-12-20 05:00:00', '2026-12-21 16:00:00'], [$message->starts_at->utc()->toDateTimeString(), $message->ends_at->utc()->toDateTimeString()]);

        $this->assertSame([], $this->feed()->json('messages'));
        Carbon::setTestNow('2026-12-20 05:00:00');
        $this->assertSame(['2026-12-20T05:00:00Z', '2026-12-21T16:00:00Z'], [$this->feed()->json('messages.0.starts_at'), $this->feed()->json('messages.0.ends_at')]);
        Carbon::setTestNow('2026-12-21 16:00:00');
        $this->assertSame([], $this->feed()->json('messages'));

        // Opening it again shows the times as typed.
        Livewire::withQueryParams(['message' => $message->id])->test(Notifications::class)
            ->assertSet('data.starts_at', '2026-12-20 09:00:00')
            ->assertSet('data.ends_at', '2026-12-21 20:00:00')
            ->assertSee('20 Dec 2026, 09:00 to 21 Dec 2026, 20:00');
    }

    public function test_the_end_must_be_after_the_start_and_off_hides_it(): void
    {
        $this->fill(['starts_at' => '2026-12-20 09:00:00', 'ends_at' => '2026-12-20 08:00:00'])->call('save')->assertHasErrors(['data.ends_at']);
        $this->assertSame(0, InAppMessage::count());

        $this->fill(['active' => false])->call('save')->assertHasNoFormErrors();
        $this->assertSame([], $this->feed()->json('messages'));
        $this->page()->assertSeeText('Off');
    }

    // ---------- Preview ----------

    public function test_the_preview_draws_the_message_with_the_clients_branding(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme', 'primary_color' => '#112233']]]);

        $page = $this->fill(['title' => ['en' => 'Winter sale', 'ar' => 'تخفيضات'], 'message' => ['en' => 'Up to 50% off'], 'button_label' => ['en' => 'Shop now']]);
        $html = $page->html();

        $this->assertStringContainsString('data-inapp-preview="popup"', $html);
        $this->assertStringContainsString('--yc-app-primary: #112233', $html, 'the brand colour');
        $this->assertMatchesRegularExpression('/--yc-app-radius-lg: \d+px/', $html, 'the theme radius');
        $this->assertStringContainsString('--yc-app-font:', $html, 'the theme font');
        $this->assertStringContainsString('yc-welcome-button yc-inapp-button', $html, 'the theme button');
        $this->assertStringNotContainsStringIgnoringCase('purple', $html);
        $page->assertSee('Winter sale')->assertSee('Up to 50% off')->assertSee('Shop now');

        $page->call('setEditingLanguage', 'ar')->assertSee('تخفيضات')->assertSee('dir="rtl"', false);

        foreach (array_reverse(array_keys(InAppMessage::TYPES)) as $type) {
            $page->call('chooseType', $type)->assertSee('data-inapp-preview="'.$type.'"', false);
        }

        // A top banner has no button.
        $page->assertDontSee('yc-inapp-button', false);
    }

    // ---------- List ----------

    public function test_the_list_edits_and_deletes_only_the_clients_own_messages(): void
    {
        $mine = $this->message(['title' => ['en' => 'Mine'], 'starts_at' => now()->addDay()]);
        $other = $this->message(['tenant_id' => $this->landingClient('Other')->id, 'title' => ['en' => 'Theirs']]);

        $this->page()
            ->assertSeeText('Mine')
            ->assertSeeText('From 20 Dec 2026, 12:00')
            ->assertDontSeeText('Theirs')
            ->call('edit', $mine->id)
            ->assertSet('editingId', $mine->id)
            ->assertSet('data.title.en', 'Mine')
            ->fillForm(['title' => ['en' => 'Mine, edited']])
            ->call('save')
            ->call('delete', $other->id)
            ->assertNotified('That message no longer exists')
            ->call('edit', $other->id)
            ->assertSet('editingId', $mine->id);

        $this->assertSame(['en' => 'Mine, edited'], $mine->refresh()->title);
        $this->assertTrue(InAppMessage::whereKey($other->id)->exists());

        $this->page()->call('delete', $mine->id)->assertNotified('Message deleted');
        $this->assertFalse(InAppMessage::whereKey($mine->id)->exists());
    }

    public function test_staff_are_sent_to_the_client_list(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(Notifications::getUrl())->assertRedirect();
    }

    // ---------- QA follow-up ----------

    private function storedPicture(string $name, int $width, int $height): string
    {
        $path = InAppMessage::IMAGE_DIRECTORY."/{$this->tenant->id}/{$name}.jpg";
        Storage::disk('public')->put($path, UploadedFile::fake()->image("{$name}.jpg", $width, $height)->getContent());

        return $path;
    }

    public function test_a_picture_of_another_shape_is_not_saved_under_a_hand_edited_type(): void
    {
        Storage::fake('public');
        $landscape = $this->storedPicture('landscape', 400, 300);
        $message = $this->message(['image' => ['url' => $landscape, 'ratio' => 'landscape']]);

        // The type changed without chooseType(): the 4:3 picture would be labelled 16:9.
        Livewire::withQueryParams(['message' => $message->id])->test(Notifications::class)
            ->set('data.type', InAppMessage::TYPE_BOTTOM_SHEET)
            ->call('save')
            ->assertHasErrors(['data.image.url'])
            ->assertSet('data.image', null);

        $message->refresh();
        $this->assertSame([InAppMessage::TYPE_POPUP, 'landscape'], [$message->type, $message->image['ratio']]);
        Storage::disk('public')->assertExists($landscape);

        // The right shape saves.
        Livewire::withQueryParams(['message' => $message->id])->test(Notifications::class)
            ->fillForm(['title' => ['en' => 'Still a pop-up']])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['en' => 'Still a pop-up'], $message->refresh()->title);
    }

    public function test_a_replaced_or_deleted_picture_file_is_removed_unless_another_message_uses_it(): void
    {
        Storage::fake('public');
        $old = $this->storedPicture('old', 400, 300);
        $new = $this->storedPicture('new', 400, 300);
        $shared = $this->storedPicture('shared', 400, 300);
        $message = $this->message(['image' => ['url' => $old, 'ratio' => 'landscape']]);

        $message->update(['image' => ['url' => $new, 'ratio' => 'landscape']]);
        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists($new);

        $this->page()->call('delete', $message->id)->assertNotified('Message deleted');
        Storage::disk('public')->assertMissing($new);

        $first = $this->message(['image' => ['url' => $shared, 'ratio' => 'landscape']]);
        $second = $this->message(['image' => ['url' => $shared, 'ratio' => 'landscape']]);
        $this->page()->call('delete', $first->id);
        Storage::disk('public')->assertExists($shared);
        $second->update(['image' => null]);
        Storage::disk('public')->assertMissing($shared);
    }
}
