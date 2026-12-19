<?php

namespace Tests\Feature\Filament;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Livewire\HomeScreenPreview;
use App\Livewire\HomeTabPreview;
use App\Livewire\LandingPagePreview;
use App\Livewire\NotificationPreview;
use App\Livewire\WelcomeScreensPreview;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomePreview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\ChoosesTemplate;
use Tests\TestCase;

/**
 * Card 6.14: every preview draws inside the one shared phone frame
 * (resources/views/components/phone-frame.blade.php), never its own device markup.
 * Card 8.5 replaced the frame with a real device (see EditorLayoutTest).
 */
class PhoneFrameTest extends TestCase
{
    use ChoosesTemplate;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->seedConfig($this->tenant);
        $this->actingAs($this->makeClient($this->tenant));
    }

    private function assertSharedFrame(string $html): void
    {
        $this->assertSame(1, substr_count($html, 'class="yc-phone-island"'), 'one Dynamic Island');
        $this->assertSame(1, substr_count($html, 'class="yc-phone-home"'), 'one home indicator');
        $this->assertSame(1, substr_count($html, 'class="yc-phone-status"'), 'one status bar');
        $this->assertSame(1, preg_match_all('/class="yc-phone( [^"]*)?"/', $html), 'one device');
        $this->assertStringContainsString('yc-phone-screen', $html);
        $this->assertStringNotContainsString('iPhone Frame', $html);
        $this->assertStringNotContainsString('border-gray-900', $html);
    }

    public function test_home_screen_preview_uses_the_shared_frame(): void
    {
        $html = Livewire::test(HomeScreenPreview::class, ['sections' => []])->html();

        $this->assertSharedFrame($html);
        $this->assertStringContainsString('yc-app-empty', $html);
    }

    public function test_welcome_screens_preview_uses_the_shared_frame(): void
    {
        $welcome = json_decode((string) file_get_contents(base_path('contracts/fixtures/welcome-v1/carousel.json')), true);
        unset($welcome['ok']);

        $html = Livewire::test(WelcomeScreensPreview::class, ['welcome' => $welcome])->html();

        $this->assertSharedFrame($html);
        $this->assertStringContainsString('yc-welcome', $html);
    }

    public function test_landing_page_preview_uses_the_shared_frame(): void
    {
        $html = Livewire::test(LandingPagePreview::class, ['content' => ['title' => ['en' => 'Sale']], 'followsEditor' => false])->html();

        $this->assertSharedFrame($html);
        $this->assertStringContainsString('yc-landing-appbar', $html);
    }

    public function test_notification_preview_uses_the_shared_frame(): void
    {
        $html = Livewire::test(NotificationPreview::class)->html();

        $this->assertSharedFrame($html);
        $this->assertStringContainsString('notification-scroll', $html);
    }

    public function test_home_tab_preview_uses_the_shared_frame(): void
    {
        $html = Livewire::test(HomeTabPreview::class)->html();

        $this->assertSharedFrame($html);
        $this->assertStringContainsString('phone-scroll', $html);
    }

    public function test_template_sample_and_app_template_use_the_shared_small_frame(): void
    {
        $theme = Theme::where('key', 'fashion')->sole();

        foreach (['filament.components.theme-sample', 'filament.components.app-template'] as $view) {
            $html = Blade::render("@include('{$view}', ['theme' => \$theme])", ['theme' => $theme]);

            $this->assertSharedFrame($html);
            $this->assertStringContainsString('yc-phone-sm', $html);
            $this->assertStringContainsString('yc-phone-sample', $html);
            $this->assertStringContainsString('yc-app-hero', $html);
        }
    }

    public function test_onboarding_branding_page_uses_the_shared_frame_and_loads_its_css(): void
    {
        $this->tenant->update(['shopify_shop_domain' => 'mystore.myshopify.com', 'shopify_admin_token' => 'shpat_x']);

        $response = $this->get(BrandingController::signedShowUrl($this->tenant))->assertOk();

        $this->assertSharedFrame($response->getContent());
        $response->assertSee('css/phone-frame.css', false)->assertSee('data-wizard-preview="branding"', false);
    }

    public function test_the_admin_panel_loads_the_frame_css(): void
    {
        $this->get('/admin')->assertSee('css/phone-frame.css', false);
    }

    public function test_no_view_builds_its_own_phone_frame(): void
    {
        $offenders = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php') || $file->getFilename() === 'phone-frame.blade.php') {
                continue;
            }

            if (preg_match('/yc-phone-(notch|island)|class="yc-phone[ "]|iphone-13|rounded-\[2rem\] border-8/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_preview_carries_the_themes_spacing_gap_weights_and_colour_roles(): void
    {
        $theme = Theme::where('key', 'fashion')->sole();
        $style = app(HomePreview::class)->themeScreen($theme, 'en')['style'];

        $this->assertStringContainsString('--yc-app-space-md: 16px', $style);
        $this->assertStringContainsString('--yc-app-section-gap: 16px', $style);
        $this->assertStringContainsString('--yc-app-weight-price: 600', $style);
        $this->assertStringContainsString('--yc-app-role-price: #B98B69', $style);
        $this->assertStringContainsString('--yc-app-role-button: #252621', $style);
        $this->assertStringContainsString('--yc-app-on-role-button: #FFFFFF', $style);
    }

    public function test_home_preview_matches_the_app_for_announcement_and_category_tiles(): void
    {
        $sections = [
            ['id' => 'a', 'type' => 'announcement_bar', 'enabled' => true, 'props' => ['messages' => [['en' => 'One'], ['en' => 'Two']]]],
            ['id' => 'c', 'type' => 'shop_by_category', 'enabled' => true, 'props' => ['layout' => 'carousel', 'items' => [['title' => ['en' => 'Women'], 'link' => ['type' => 'none']]]]],
        ];

        $html = Livewire::test(HomeScreenPreview::class, ['sections' => $sections])->html();

        $this->assertStringNotContainsString('yc-app-count', $html);
        $this->assertStringNotContainsString('1/2', $html);
        $this->assertStringContainsString('yc-app-tile-category', $html);
        $this->assertStringContainsString('yc-app-shop', $html);
    }

    public function test_the_whole_preview_look_lives_in_phone_frame_css_in_one_cascade(): void
    {
        $theme = file_get_contents(resource_path('css/filament/admin/theme.css'));
        $frame = file_get_contents(public_path('css/phone-frame.css'));

        // Unlayered CSS beats @layer CSS, so a preview rule left in the theme would lose to the base rules.
        $this->assertDoesNotMatchRegularExpression('/\.yc-welcome|\.yc-landing-(appbar|banner|chip|heart|grid)|\.yc-app-(?!template|status)[a-z-]+/', $theme);

        foreach (['.yc-welcome-body', '.yc-landing-banner-text', '.yc-landing-grid', '.yc-app-note'] as $selector) {
            $this->assertGreaterThan(strpos($frame, '.yc-app-card {'), strpos($frame, $selector.' {'), $selector.' must come after the base rules');
        }
    }
}
