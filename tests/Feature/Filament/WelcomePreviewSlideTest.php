<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\WelcomeScreens;
use App\Livewire\WelcomeScreensPreview;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 6.15: the welcome screens preview shows the slide the client is working on.
 */
class WelcomePreviewSlideTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Storage::fake('public');

        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en']);
        $this->actingAs($this->makeClient($tenant));
    }

    private static function fixture(string $name): array
    {
        $welcome = json_decode((string) file_get_contents(base_path("contracts/fixtures/welcome-v1/{$name}.json")), true);
        unset($welcome['ok']);

        return $welcome;
    }

    public function test_editing_a_slide_shows_that_slide(): void
    {
        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->assertSee('data-slide="1"', false)
            ->dispatch(WelcomeScreensPreview::SLIDE_EVENT, slide: 2)
            ->assertSet('slide', 2)
            ->assertSee('data-slide="3"', false)
            ->dispatch(WelcomeScreensPreview::SLIDE_EVENT, slide: 1)
            ->assertSet('slide', 1);
    }

    public function test_every_slide_section_tells_the_preview_which_slide_it_is(): void
    {
        Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'carousel')
            ->assertSeeHtml('data-welcome-slide="0"')
            ->assertSeeHtml('data-welcome-slide="2"')
            // Card 8.9: one handler on the slide list sends the panel's place to the preview.
            ->assertSeeHtml("window.Livewire.dispatch('welcome-slide-focused', { slide: Number(marker.dataset.welcomeSlide) })");
    }

    public function test_dots_next_and_skip_switch_the_slide(): void
    {
        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->call('nextSlide')->assertSet('slide', 1)
            ->call('nextSlide')->assertSet('slide', 2)
            ->call('nextSlide')->assertSet('slide', 2)
            ->call('showSlide', 0)->assertSet('slide', 0)
            ->call('skipSlides')->assertSet('slide', 2)
            ->call('showSlide', -4)->assertSet('slide', 0);
    }

    public function test_a_draft_update_keeps_the_slide(): void
    {
        $welcome = self::fixture('carousel');
        $welcome['screens'][1]['title']['en'] = 'Typed now';

        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->call('showSlide', 1)
            ->dispatch(WelcomeScreensPreview::EVENT, welcome: $welcome)
            ->assertSet('slide', 1)
            ->assertSee('Typed now');
    }

    public function test_a_slide_that_no_longer_exists_falls_back_to_the_last_one(): void
    {
        $oneScreen = self::fixture('single-hero');
        $oneScreen['preset'] = 'single_hero';

        $component = Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->call('showSlide', 2);

        $component->dispatch(WelcomeScreensPreview::EVENT, welcome: $oneScreen)->assertSet('slide', 0);

        // Back to three slides: it stays at the first, not the old third.
        $component->dispatch(WelcomeScreensPreview::EVENT, welcome: self::fixture('carousel'))->assertSet('slide', 0);

        $twoSlides = self::fixture('carousel');
        $twoSlides['screens'] = array_slice($twoSlides['screens'], 0, 2);
        $component->call('showSlide', 2)->assertSet('slide', 2)
            ->dispatch(WelcomeScreensPreview::EVENT, welcome: $twoSlides)->assertSet('slide', 1)
            ->assertSee('data-slide="2"', false);
    }

    public function test_switching_the_layout_resets_to_a_valid_slide(): void
    {
        $component = Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->call('showSlide', 2);

        $component->dispatch(WelcomeScreensPreview::EVENT, welcome: self::fixture('benefits'))
            ->assertSet('slide', 0)
            ->assertSee('yc-welcome-benefit-icon', false);
    }

    public function test_the_language_switch_keeps_the_slide(): void
    {
        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->dispatch(WelcomeScreensPreview::SLIDE_EVENT, slide: 2)
            ->call('setLocale', 'ar')
            ->assertSet('slide', 2)
            ->assertSet('locale', 'ar')
            ->assertSee('data-slide="3"', false);
    }
}
