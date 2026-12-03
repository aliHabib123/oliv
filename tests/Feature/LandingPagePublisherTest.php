<?php

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\LandingPages\InvalidLandingPageException;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\LandingPages\LandingPageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 3.21: what the portal saves for a landing page (LandingPagePublisher, LandingPageValidator).
 */
class LandingPagePublisherTest extends TestCase
{
    use LandingPageFixtures;
    use RefreshDatabase;

    private Tenant $tenant;

    private LandingPagePublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->landingClient();
        $this->publisher = app(LandingPagePublisher::class);
    }

    private function content(array $overrides = []): array
    {
        return array_replace(self::contentOf(self::landingFixture('landing_page.back-to-school')), $overrides);
    }

    /**
     * @return array<string, string> "path.to.field" => message
     */
    private function errors(array $content, ?string $handle = 'back-to-school'): array
    {
        $errors = app(LandingPageValidator::class)->validate($this->publisher->normalize($content, $this->tenant), $this->tenant, $handle);

        return collect($errors)->mapWithKeys(fn (array $error) => [implode('.', $error['path']) => $error['message']])->all();
    }

    public function test_the_fixture_pages_are_valid(): void
    {
        $this->assertSame([], $this->errors($this->content()));
        $this->assertSame([], $this->errors(self::contentOf(self::landingFixture('landing_page.brands-sale')), 'brands-sale'));
    }

    public function test_handle_rules(): void
    {
        $this->publisher->create($this->tenant, 'taken', $this->content());

        $this->assertSame('Another landing page already uses this link. Pick another one.', $this->errors($this->content(), 'taken')['handle']);
        $this->assertArrayHasKey('handle', $this->errors($this->content(), 'Back To School'));
        $this->assertArrayHasKey('handle', $this->errors($this->content(), 'double--dash'));
        $this->assertArrayHasKey('handle', $this->errors($this->content(), str_repeat('a', 65)));
        $this->assertArrayHasKey('handle', $this->errors($this->content(), ''));

        // Handles are per client.
        $other = $this->landingClient('Other');
        $this->assertSame([], app(LandingPageValidator::class)->handleErrors('taken', $other));
    }

    public function test_title_and_texts_need_the_default_language(): void
    {
        $banner = $this->content()['banner'];
        $banner['cta']['label'] = ['ar' => 'تسوق'];
        unset($banner['title']['en']);

        $errors = $this->errors($this->content(['title' => ['ar' => 'العودة'], 'banner' => $banner]));

        $this->assertSame('Add the page title in English.', $errors['title.en']);
        $this->assertSame('Add this text in English.', $errors['banner.title.en']);
        $this->assertSame('Add this text in English.', $errors['banner.cta.label.en']);
    }

    public function test_banner_rules(): void
    {
        $banner = $this->content()['banner'];

        $this->assertSame('This is required.', $this->errors($this->content(['banner' => ['title' => ['en' => 'No image']]]))['banner.image']);
        $this->assertArrayHasKey('banner.cta.link.value', $this->errors($this->content(['banner' => ['cta' => ['label' => ['en' => 'Go'], 'link' => ['type' => 'landing_page', 'value' => 'Not a handle']]] + $banner])));
        $this->assertSame([], $this->errors($this->content(['banner' => null])));
        $this->assertSame([], $this->errors($this->content(['banner' => ['cta' => ['label' => null, 'link' => null]] + $banner])), 'An empty button is no button');
    }

    public function test_widgets_rules(): void
    {
        $sections = $this->content()['sections'];
        $hero = ['id' => 'lp_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => [[
            'image' => ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'hero'],
            'link' => ['type' => 'landing_page', 'value' => 'back-to-school'],
        ]]]];

        $this->assertSame('Landing pages can’t use a Hero banner. Remove it to save.', $this->errors($this->content(['sections' => [...$sections, $hero]]))['sections.3.type']);

        $promos = array_map(fn (int $i) => ['id' => "promo_{$i}"] + $sections[2], range(1, 7));
        $this->assertSame('A landing page can have up to 6 sections. Remove one to save.', $this->errors($this->content(['sections' => $promos]))['sections']);

        $broken = $sections;
        unset($broken[1]['props']['items']);
        $this->assertSame('This is required.', $this->errors($this->content(['sections' => $broken]))['sections.1.props.items']);
    }

    public function test_scope_and_dates(): void
    {
        $this->assertSame('Pick at least one category or brand for the products.', $this->errors($this->content(['product_scope' => ['categories' => [], 'brands' => ['', ' ']]]))['product_scope']);
        $this->assertSame('You can pick up to 20.', $this->errors($this->content(['product_scope' => ['categories' => [], 'brands' => array_map(fn ($i) => "Brand {$i}", range(1, 21))]]))['product_scope.brands']);
        $this->assertSame('The end must be after the start.', $this->errors($this->content(['starts_at' => '2026-09-01 10:00', 'ends_at' => '2026-09-01 10:00']))['ends_at']);
    }

    public function test_normalize_stores_paths_utc_dates_and_clean_text(): void
    {
        $this->tenant->forceFill(['timezone' => 'Europe/London'])->save();

        $content = $this->publisher->normalize($this->content([
            'title' => ['en' => '  Back to school ', 'ar' => ''],
            'banner' => ['image' => ['url' => 'https://portal.old/storage/landing-pages/5/a.jpg', 'ratio' => 'hero'], 'text' => ['en' => 'Hi']],
            'product_scope' => ['categories' => ['c1', 'c1', ''], 'brands' => null],
            'starts_at' => '2026-07-01 09:00',
            'ends_at' => '2026-07-02T09:00:00Z',
        ]), $this->tenant->refresh());

        $this->assertSame(['en' => 'Back to school'], $content['title']);
        $this->assertSame(['image' => ['url' => 'landing-pages/5/a.jpg', 'ratio' => 'banner'], 'text' => ['en' => 'Hi']], $content['banner']);
        $this->assertSame(['categories' => ['c1'], 'brands' => []], $content['product_scope']);
        $this->assertSame('2026-07-01T08:00:00Z', $content['starts_at'], 'London summer time');
        $this->assertSame('2026-07-02T09:00:00Z', $content['ends_at']);
    }

    public function test_draft_publish_discard_unpublish(): void
    {
        $page = $this->publisher->create($this->tenant, 'back-to-school', $this->content());

        $this->assertSame(LandingPage::STATUS_DRAFT, $page->status);
        $this->assertTrue($page->hasDraft());
        $this->assertNull($page->title);
        $this->assertFalse($this->publisher->discard($page), 'Nothing to go back to');

        $this->assertTrue($this->publisher->publish($page));
        $page->refresh();
        $this->assertTrue($page->isPublished());
        $this->assertFalse($page->hasDraft());
        $this->assertSame('Back to school', $page->title['en']);
        $this->assertFalse($this->publisher->publish($page), 'Nothing new to publish');

        $this->publisher->saveDraft($page, $this->content(['title' => ['en' => 'New title']]));
        $this->assertSame('New title', $page->editorContent()['title']['en']);
        $this->assertSame('Back to school', $page->publishedContent()['title']['en']);

        // Saving what is published drops the draft.
        $this->publisher->saveDraft($page, $this->content());
        $this->assertFalse($page->refresh()->hasDraft());

        $this->publisher->saveDraft($page, $this->content(['title' => ['en' => 'New title']]));
        $this->assertTrue($this->publisher->discard($page));
        $this->assertSame('Back to school', $page->refresh()->editorContent()['title']['en']);

        $this->publisher->unpublish($page);
        $this->assertSame(LandingPage::STATUS_UNPUBLISHED, $page->refresh()->status);
        $this->assertTrue($this->publisher->publish($page), 'Published again');
        $this->assertTrue($page->refresh()->isPublished());
    }

    public function test_invalid_content_is_not_saved(): void
    {
        $page = $this->publisher->create($this->tenant, 'back-to-school', $this->content());

        try {
            $this->publisher->saveDraft($page, $this->content(['product_scope' => ['categories' => [], 'brands' => []]]));
            $this->fail('Saved an invalid page');
        } catch (InvalidLandingPageException $e) {
            $this->assertSame(['product_scope'], $e->errors[0]['path']);
        }

        $this->expectException(InvalidLandingPageException::class);
        $this->publisher->create($this->tenant, 'back-to-school', $this->content());
    }

    public function test_rename_checks_the_handle(): void
    {
        $page = $this->publisher->create($this->tenant, 'back-to-school', $this->content());
        $this->publisher->create($this->tenant, 'taken', $this->content());

        $this->publisher->rename($page, 'school-2026');
        $this->assertSame('school-2026', $page->refresh()->handle);

        $this->expectException(InvalidLandingPageException::class);
        $this->publisher->rename($page, 'taken');
    }
}
