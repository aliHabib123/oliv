<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\SendNotification;
use App\Models\DeviceToken;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\Push\PushAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\FakesFirebase;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 3.21: landing pages as a link target in home sections (LinkPicker) and push notifications.
 */
class LandingPageLinksTest extends TestCase
{
    use FakesFirebase;
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $tab;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeFirebase();
        $this->setUpPortal();
        $this->tenant = $this->landingClient();

        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        app(LandingPagePublisher::class)->create($this->tenant, 'winter-sale', array_replace(self::contentOf(self::landingFixture('landing_page.brands-sale')), ['title' => ['en' => 'Winter sale']]));
        $this->publishedFixture($this->landingClient('Other'), 'landing_page.brands-sale');

        $this->tab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
                'title' => ['en' => 'Sale'],
            ]]],
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    private function promoKey(Testable $page): string
    {
        return collect($page->get('data.sections'))->search(fn ($item) => ($item['data']['id'] ?? null) === 'sec_promo');
    }

    public function test_link_picker_offers_the_clients_landing_pages_and_stores_the_handle(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $promo = $this->promoKey($page);

        $page->set("data.sections.{$promo}.data.props.link.type", 'landing_page');

        $select = collect($page->instance()->form->getFlatFields())
            ->first(fn ($field) => $field->getStatePath() === "data.sections.{$promo}.data.props.link.value");

        $this->assertSame([
            'back-to-school' => 'Back to school (back-to-school)',
            'winter-sale' => 'Winter sale (winter-sale) · not published yet',
        ], $select->getOptions(), 'Only this client\'s pages');

        $page->set("data.sections.{$promo}.data.props.link.value", 'back-to-school')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame(
            ['type' => 'landing_page', 'value' => 'back-to-school'],
            collect($this->tab->fresh()->sections)->firstWhere('id', 'sec_promo')['props']['link'],
        );

        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('sections.0.props.link', ['type' => 'landing_page', 'value' => 'back-to-school']);
    }

    public function test_a_deleted_page_shows_as_gone_in_the_picker(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $promo = $this->promoKey($page);
        $page->set("data.sections.{$promo}.data.props.link", ['type' => 'landing_page', 'value' => 'old-page']);

        $select = collect($page->instance()->form->getFlatFields())
            ->first(fn ($field) => $field->getStatePath() === "data.sections.{$promo}.data.props.link.value");

        $this->assertSame('This landing page no longer exists', $select->getOptionLabel());
    }

    public function test_push_can_open_a_landing_page(): void
    {
        $this->withFirebase($this->tenant);
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'fcm-token-1');

        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::ALL_DEVICES, 'title' => 'Back to school', 'message' => 'New term deals', 'landing_page' => 'back-to-school', 'custom_data' => '{"campaign":"bts"}'])
            ->call('send')
            ->assertHasNoErrors();

        $data = $this->fcmSent[0]['message']['data'];
        $this->assertSame('{"type":"landing_page","value":"back-to-school"}', $data['link']);
        $this->assertSame('bts', $data['campaign']);

        // Another client's page can't be picked.
        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::ALL_DEVICES, 'title' => 'Sale', 'message' => 'Now on', 'landing_page' => 'brands-sale'])
            ->call('send')
            ->assertHasErrors(['data.landing_page']);
        $this->assertCount(1, $this->fcmSent);
    }
}
