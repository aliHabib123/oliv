<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.2, item 2: the announcement bar end to end, in both themes. Added in the Home
 * screen editor, rotating messages in English and Arabic with an optional link, shown in the
 * phone preview, published, and served by /v1/home. A schedule set on a section is kept
 * when the client edits other fields (card 3.4 made schedules editable: HomeSchedulingTest).
 */
class AnnouncementBarTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => []]]])]);
        $this->setUpPortal();
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
    }

    private function client(string $themeKey): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Acme '.$themeKey,
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', $themeKey)->value('id'),
            // Card 8.8: these tests edit the one Home screen.
            'home_layout_mode' => HomeLayoutMode::Single,
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en',
        ]);
        $tenant->forceFill(['shopify_shop_domain' => "acme-{$themeKey}.myshopify.com", 'shopify_storefront_token' => 'token'])->save();

        $this->actingAs($this->makeClient($tenant));

        return $tenant;
    }

    private function home(Tenant $tenant): array
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->json('sections');
    }

    public static function themes(): array
    {
        return ['Fashion' => ['fashion'], 'Grocery' => ['grocery']];
    }

    #[DataProvider('themes')]
    public function test_both_themes_allow_one_announcement_bar(string $themeKey): void
    {
        $allowed = collect(Theme::where('key', $themeKey)->sole()->toContract()['allowed_sections'])->keyBy('type');

        $this->assertSame(1, $allowed['announcement_bar']['max'] ?? null);
    }

    #[DataProvider('themes')]
    public function test_add_edit_preview_publish_and_serve(string $themeKey): void
    {
        $tenant = $this->client($themeKey);

        $page = Livewire::test(HomeScreen::class)
            ->set('data.sections', [])
            ->set('data.sections.new-bar', ['type' => 'announcement_bar', 'data' => ['id' => 'sec_bar', 'visible' => true, 'props' => [
                'messages' => [
                    'm1' => ['text' => ['en' => 'Free delivery over AED 100', 'ar' => 'توصيل مجاني فوق 100 درهم'], 'link' => ['type' => null, 'value' => null]],
                    'm2' => ['text' => ['en' => 'Use code WELCOME'], 'link' => ['type' => 'url', 'value' => 'https://acme.example.com/offers']],
                ],
                'rotate_seconds' => 5,
            ]]]);

        $page->assertSee(['Announcement bar', 'Seconds per message'])
            ->assertDispatched(HomeScreenPreview::EVENT, fn (string $event, array $params) => $params['sections'][0]['type'] === 'announcement_bar'
                && count($params['sections'][0]['props']['messages']) === 2);

        // The preview draws the first message only (the app rotates messages without a counter), in either language.
        Livewire::test(HomeScreenPreview::class, ['sections' => $page->get('previewSections')])
            ->assertSee('Free delivery over AED 100')
            ->assertDontSee('1/2')
            ->call('setLocale', 'ar')
            ->assertSee('توصيل مجاني فوق 100 درهم')
            ->assertSee('dir="rtl"', false);

        $page->call('publish')->assertHasNoErrors()->assertNotified('Home screen published');

        $bar = collect($this->home($tenant))->firstWhere('type', 'announcement_bar');

        $this->assertNotNull($bar, '/v1/home serves the published announcement bar.');
        $this->assertSame([
            ['text' => ['en' => 'Free delivery over AED 100', 'ar' => 'توصيل مجاني فوق 100 درهم']],
            ['text' => ['en' => 'Use code WELCOME'], 'link' => ['type' => 'url', 'value' => 'https://acme.example.com/offers']],
        ], $bar['props']['messages']);
        $this->assertSame(5, $bar['props']['rotate_seconds']);
    }

    public function test_a_message_needs_english_text_and_a_second_bar_is_refused(): void
    {
        $this->client('grocery');

        Livewire::test(HomeScreen::class)
            ->set('data.sections', [])
            ->set('data.sections.bar', ['type' => 'announcement_bar', 'data' => ['id' => 'sec_bar', 'visible' => true, 'props' => [
                'messages' => ['m1' => ['text' => ['en' => null, 'ar' => 'نص'], 'link' => ['type' => null, 'value' => null]]],
            ]]])
            ->call('save')
            ->assertHasErrors(['data.sections.bar.data.props.messages.m1.text.en']);

        Livewire::test(HomeScreen::class)
            ->set('data.sections', [])
            ->set('data.sections.a', ['type' => 'announcement_bar', 'data' => ['id' => 'sec_a', 'visible' => true, 'props' => ['messages' => ['m' => ['text' => ['en' => 'One'], 'link' => ['type' => null, 'value' => null]]]]]])
            ->set('data.sections.b', ['type' => 'announcement_bar', 'data' => ['id' => 'sec_b', 'visible' => true, 'props' => ['messages' => ['m' => ['text' => ['en' => 'Two'], 'link' => ['type' => null, 'value' => null]]]]]])
            ->call('save')
            ->assertHasErrors(['data.sections']);
    }

    public function test_a_stored_schedule_survives_editing_and_is_respected_by_the_app(): void
    {
        $tenant = $this->client('fashion');

        HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [
                ['id' => 'sec_bar', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true,
                    'schedule' => ['starts_at' => now()->addDay()->toIso8601ZuluString(), 'ends_at' => null],
                    'props' => ['messages' => [['text' => ['en' => 'Sale starts tomorrow']]]]],
            ],
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        $this->assertNull(collect($this->home($tenant))->firstWhere('type', 'announcement_bar'), 'Not shown before it starts.');

        $page = Livewire::test(HomeScreen::class);

        // The preview gets the schedule and says when the bar shows.
        Livewire::test(HomeScreenPreview::class, ['sections' => $page->get('previewSections')])
            ->assertSee('Scheduled: shows from');
        $key = array_key_first($page->get('data.sections'));
        $message = array_key_first($page->get("data.sections.{$key}.data.props.messages"));

        $page->set("data.sections.{$key}.data.props.messages.{$message}.text.en", 'Big sale tomorrow')
            ->call('publish')
            ->assertHasNoErrors();

        $stored = HomeTab::where('tenant_id', $tenant->id)->sole()->sections[0];
        $this->assertSame('Big sale tomorrow', $stored['props']['messages'][0]['text']['en']);
        $this->assertArrayHasKey('schedule', $stored);

        $this->travel(2)->days();
        $this->assertSame('Big sale tomorrow', collect($this->home($tenant))->firstWhere('type', 'announcement_bar')['props']['messages'][0]['text']['en']);
    }
}
