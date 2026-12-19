<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\LandingPages\LandingPageActions;
use App\Filament\Resources\LandingPages\LandingPageStatus;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Filament\Resources\LandingPages\Pages\ListLandingPages;
use App\Livewire\LandingPagePreview;
use App\Models\HomeTab;
use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\LandingPages\LandingPagePublisher;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\LandingPageStore;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 3.21, portal: Landing pages in the client sidebar, the list (statuses, create, publish,
 * unpublish, delete) and the editor (draft, publish, link change, errors on their fields, preview).
 */
class LandingPagesPortalTest extends TestCase
{
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // Inside the back-to-school fixture's dates (1 Aug – 15 Sep 2026).
        Carbon::setTestNow('2026-08-20 10:00:00');

        $this->setUpPortal();
        $this->tenant = $this->landingClient('Acme', ['timezone' => 'Asia/Dubai']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function signIn(): void
    {
        $this->actingAs($this->makeClient($this->tenant));
    }

    private function draftPage(string $handle = 'winter-sale', array $content = []): LandingPage
    {
        return app(LandingPagePublisher::class)->create($this->tenant, $handle, array_replace([
            'title' => ['en' => 'Winter sale'],
            'banner' => null,
            'sections' => [],
            'product_scope' => ['categories' => [], 'brands' => ['Atelier Noor']],
            'starts_at' => null,
            'ends_at' => null,
        ], $content));
    }

    public function test_sidebar_shows_landing_pages_under_storefront_for_clients_only(): void
    {
        $this->signIn();
        $sidebar = $this->sidebar($this->get('/admin')->assertOk());

        $storefront = array_search('# Storefront', $sidebar, true);
        $this->assertSame(['Home screen', 'Welcome screens', 'Landing pages'], array_slice($sidebar, $storefront + 1, 3));

    }

    public function test_staff_have_no_landing_pages_item_and_are_sent_to_clients(): void
    {
        $page = $this->draftPage();
        $this->actingAs($this->makeStaff());

        $this->assertNotContains('Landing pages', $this->sidebar($this->get('/admin')->assertOk()));
        $this->get('/admin/landing-pages')->assertRedirect('/admin/clients');
        $this->get("/admin/landing-pages/{$page->id}/edit")->assertRedirect('/admin/clients');
    }

    public function test_editor_role_cannot_open_landing_pages(): void
    {
        $user = $this->makeClient($this->tenant);
        $user->syncRoles(['editor']);

        $this->actingAs($user)->get('/admin/landing-pages')->assertForbidden();
    }

    public function test_list_shows_each_status_and_only_this_clients_pages(): void
    {
        $publisher = app(LandingPagePublisher::class);

        $live = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $draft = $this->draftPage();
        $scheduled = $this->publishedPage($this->tenant, 'spring', ['title' => ['en' => 'Spring'], 'product_scope' => ['brands' => ['Atelier Noor']], 'starts_at' => '2027-03-01T00:00:00Z']);
        $ended = $this->publishedPage($this->tenant, 'summer', ['title' => ['en' => 'Summer'], 'product_scope' => ['brands' => ['Atelier Noor']], 'ends_at' => '2026-07-01T00:00:00Z']);
        $unpublished = $this->publishedPage($this->tenant, 'old-sale', ['title' => ['en' => 'Old sale'], 'product_scope' => ['brands' => ['Atelier Noor']]]);
        $publisher->unpublish($unpublished);
        $publisher->saveDraft($live, ['title' => ['en' => 'Back to school!']] + $live->editorContent());
        $other = $this->publishedFixture($this->landingClient('Other'), 'landing_page.brands-sale');

        $this->assertSame(LandingPageStatus::LIVE, LandingPageStatus::of($live->refresh()));
        $this->assertSame(LandingPageStatus::DRAFT, LandingPageStatus::of($draft));
        $this->assertSame(LandingPageStatus::SCHEDULED, LandingPageStatus::of($scheduled));
        $this->assertSame(LandingPageStatus::ENDED, LandingPageStatus::of($ended));
        $this->assertSame(LandingPageStatus::UNPUBLISHED, LandingPageStatus::of($unpublished->refresh()));
        $this->assertSame('From 1 Mar 2027, 04:00', LandingPageStatus::dates($scheduled), 'In the client’s time zone');

        $this->signIn();

        Livewire::test(ListLandingPages::class)
            ->assertCanSeeTableRecords([$live, $draft, $scheduled, $ended, $unpublished])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnStateSet('page_status', 'Live', $live)
            ->assertTableColumnStateSet('page_status', 'Draft', $draft)
            ->assertTableColumnStateSet('page_status', 'Scheduled', $scheduled)
            ->assertTableColumnStateSet('page_status', 'Ended', $ended)
            ->assertTableColumnStateSet('page_status', 'Unpublished', $unpublished)
            ->assertTableColumnStateSet('title', 'Back to school!', $live)
            ->assertSee('Unpublished changes');

        $this->get('/admin/landing-pages')->assertOk()->assertSee('back-to-school')->assertDontSee('brands-sale');
        $this->get("/admin/landing-pages/{$other->id}/edit")->assertNotFound();
    }

    public function test_new_page_from_title_and_link_opens_the_editor(): void
    {
        $this->signIn();

        $page = Livewire::test(ListLandingPages::class)
            ->mountAction('newPage')
            ->fillForm(['title' => 'Back to School!'])
            ->assertSchemaStateSet(['handle' => 'back-to-school'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $created = LandingPage::forTenant($this->tenant)->sole();
        $page->assertRedirect("/admin/landing-pages/{$created->id}/edit");

        $this->assertSame('back-to-school', $created->handle);
        $this->assertSame(['en' => 'Back to School!'], $created->editorContent()['title']);
        $this->assertSame(LandingPage::STATUS_DRAFT, $created->status);

        $this->get("/admin/landing-pages/{$created->id}/edit")->assertOk()->assertSee('Not published yet');

        // The link is checked in the form: taken, or not a link.
        Livewire::test(ListLandingPages::class)
            ->callAction('newPage', ['title' => 'Again', 'handle' => 'back-to-school'])
            ->assertHasActionErrors(['handle']);
        Livewire::test(ListLandingPages::class)
            ->callAction('newPage', ['title' => 'Again', 'handle' => 'Not a link'])
            ->assertHasActionErrors(['handle']);
        $this->assertSame(1, LandingPage::count());
    }

    public function test_save_draft_then_publish(): void
    {
        $page = $this->draftPage();
        $this->signIn();

        $editor = Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->assertOk()
            ->set('data.title.ar', 'تخفيضات الشتاء')
            ->set('data.banner.title.en', 'Warm deals')
            ->set('data.banner.image', ['url' => ['a' => 'https://cdn.example.com/winter.jpg']])
            ->set('data.product_scope.categories', [LandingPageStore::BACKPACKS])
            ->set('data.ends_at', '2026-12-31 23:59')
            ->call('save')
            ->assertHasNoErrors();

        $content = $page->refresh()->editorContent();
        $this->assertSame(['en' => 'Winter sale', 'ar' => 'تخفيضات الشتاء'], $content['title']);
        $this->assertSame(['url' => 'https://cdn.example.com/winter.jpg', 'ratio' => 'banner'], $content['banner']['image']);
        $this->assertSame(['en' => 'Warm deals'], $content['banner']['title']);
        $this->assertSame([LandingPageStore::BACKPACKS], $content['product_scope']['categories']);
        $this->assertSame('2026-12-31T19:59:00Z', $content['ends_at'], 'Typed in Dubai time, stored in UTC');
        $this->assertFalse($page->isPublished());

        $editor->call('publish')->assertHasNoErrors();

        $page->refresh();
        $this->assertTrue($page->isPublished());
        $this->assertFalse($page->hasDraft());
        $this->assertSame(LandingPageStatus::LIVE, LandingPageStatus::of($page));
        $this->getJson('/api/v1/landing-pages/winter-sale', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('banner.title.en', 'Warm deals');

        // A later edit is a draft; shoppers keep the published page until it is published.
        $editor->set('data.banner.title.en', 'Even warmer deals')->call('save')->assertHasNoErrors();
        $this->assertTrue($page->refresh()->hasDraft());
        $this->assertSame(['en' => 'Warm deals'], $page->banner['title']);

        $editor->call('discardDraft')->assertNotified('Draft discarded');
        $this->assertFalse($page->refresh()->hasDraft());
        $editor->assertSet('data.banner.title.en', 'Warm deals');
    }

    public function test_errors_land_on_their_fields(): void
    {
        $page = $this->draftPage();
        $this->signIn();

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->set('data.product_scope.brands', [])
            ->set('data.starts_at', '2026-12-20 10:00')
            ->set('data.ends_at', '2026-12-10 10:00')
            ->set('data.banner.title.en', 'No image')
            ->set('data.banner.cta.label.en', 'Shop')
            ->call('save')
            ->assertHasErrors([
                'data.product_scope.categories',
                'data.ends_at',
                'data.banner.image.url',
                'data.banner.cta.link.type',
            ]);

        $this->assertSame(['Atelier Noor'], $page->refresh()->editorContent()['product_scope']['brands'], 'Nothing saved');

        // Publish checks the same way and publishes nothing.
        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->set('data.product_scope.brands', [])
            ->call('publish')
            ->assertHasErrors(['data.product_scope.categories']);
        $this->assertFalse($page->refresh()->isPublished());

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->set('data.title.en', '')
            ->call('save')
            ->assertHasErrors(['data.title.en']);
    }

    public function test_section_errors_land_on_the_section_field(): void
    {
        $page = $this->draftPage();
        $this->signIn();

        $editor = Livewire::test(EditLandingPage::class, ['record' => $page->id]);
        $editor->set('data.sections', ['item-1' => ['type' => 'promo_banner', 'data' => ['id' => 'sec_promo', 'visible' => true, 'schedule' => ['starts_at' => null, 'ends_at' => null], 'props' => ['title' => ['en' => 'Sale']]]]])
            ->call('save')
            ->assertHasErrors(['data.sections.item-1.data.props.image.url']);
    }

    public function test_widget_list_leaves_out_hero_and_announcement_bar(): void
    {
        $page = $this->draftPage();
        $this->signIn();

        $editor = Livewire::test(EditLandingPage::class, ['record' => $page->id]);
        $builder = collect($editor->instance()->form->getFlatFields())->first(fn ($field) => $field->getStatePath() === 'data.sections');
        $types = collect($builder->getBlocks())->map(fn ($block) => $block->getName())->values()->all();

        $this->assertNotContains('hero', $types);
        $this->assertNotContains('announcement_bar', $types);
        $this->assertContains('promo_banner', $types);
        $this->assertSame(6, $builder->getMaxItems());
    }

    public function test_changing_the_link_of_a_published_page_warns_and_renames(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        HomeTab::create([
            'tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active', 'sections_source' => HomeTab::SOURCE_V2,
            'sections' => [['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
                'link' => ['type' => 'landing_page', 'value' => 'back-to-school'],
            ]]],
        ]);
        $this->signIn();

        $editor = Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->assertDontSee('Old links will stop working')
            ->set('data.handle', 'school-2027')
            ->assertSee('Old links will stop working')
            ->assertSee('Links to “back-to-school” stop working')
            ->assertSee('Home screen: Home');

        $editor->call('save')->assertHasNoErrors();
        $this->assertSame('school-2027', $page->refresh()->handle);

        $this->getJson('/api/v1/landing-pages/school-2027', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->getJson('/api/v1/landing-pages/back-to-school', ['X-App-Key' => $this->tenant->app_key])->assertNotFound();

        $this->draftPage('taken');
        $editor->set('data.handle', 'taken')->call('save')->assertHasErrors(['data.handle']);
        $this->assertSame('school-2027', $page->refresh()->handle);
    }

    public function test_unpublish_publish_and_delete_from_the_list(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $draft = $this->draftPage();
        $this->signIn();

        Livewire::test(ListLandingPages::class)
            ->callAction(TestAction::make('unpublish')->table($page));
        $this->assertSame(LandingPage::STATUS_UNPUBLISHED, $page->refresh()->status);

        Livewire::test(ListLandingPages::class)
            ->callAction(TestAction::make('publish')->table($page));
        $this->assertTrue($page->refresh()->isPublished());

        // A page that can't be published yet stays a draft, with a note to open it.
        $incomplete = app(LandingPagePublisher::class)->start($this->tenant, 'empty', ['en' => 'Empty']);
        Livewire::test(ListLandingPages::class)
            ->callAction(TestAction::make('publish')->table($incomplete))
            ->assertNotified('This page can’t be published yet');
        $this->assertFalse($incomplete->refresh()->isPublished());

        $this->assertSame('Links to it stop working. Check push notifications you sent that open it.', LandingPageActions::linksNote($draft, 'Links to it stop working.'));
        Livewire::test(ListLandingPages::class)
            ->callAction(TestAction::make('delete')->table($draft));
        $this->assertModelMissing($draft);
    }

    public function test_delete_warns_where_the_page_is_linked(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->draftPage('winter-sale', ['banner' => [
            'image' => ['url' => 'https://cdn.example.com/w.jpg', 'ratio' => 'banner'],
            'cta' => ['label' => ['en' => 'Back to school'], 'link' => ['type' => 'landing_page', 'value' => 'back-to-school']],
        ]]);
        $this->signIn();

        $this->assertSame(
            'Linked from Landing page: Winter sale. Links to it stop working. Update those links, and check push notifications you sent that open it.',
            LandingPageActions::linksNote($page, 'Links to it stop working.'),
        );

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->callAction('delete')
            ->assertRedirect('/admin/landing-pages');

        $this->assertModelMissing($page);
    }

    public function test_other_clients_page_cannot_be_edited(): void
    {
        $other = $this->publishedFixture($this->landingClient('Other'), 'landing_page.brands-sale');
        $this->signIn();

        $this->get("/admin/landing-pages/{$other->id}/edit")->assertNotFound();
    }

    public function test_preview_draws_title_banner_sections_and_products(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->signIn();

        $this->get("/admin/landing-pages/{$page->id}/edit")
            ->assertOk()
            ->assertSee('Live since')
            ->assertSee('Preview of your draft');

        $editor = Livewire::test(EditLandingPage::class, ['record' => $page->id]);
        $content = $editor->get('previewContent');

        $this->assertSame('Back to school', $content['title']['en']);

        Livewire::test(LandingPagePreview::class, ['content' => $content])
            ->assertSee('Back to school')
            ->assertSee('Ready for the new term')
            ->assertSee('Shop backpacks')
            ->assertSeeHtml('data-section-type="shop_by_category"')
            ->assertSee('Backpacks')
            ->assertSee('Canvas backpack')
            ->call('setLocale', 'ar')
            ->assertSee('مستعدون للفصل الجديد')
            ->assertSeeHtml('dir="rtl"');

        // Before any category or brand is picked (card 8.9): the store's newest products and a hint.
        Livewire::test(LandingPagePreview::class, ['content' => ['title' => ['en' => 'New']]])
            ->assertSee('Your newest products, until you pick categories or brands for this page.');
    }
}
