<?php

namespace App\Providers\Filament;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Http\Middleware\RequirePaidSignUp;
use App\Http\Middleware\RequireSetupFirst;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public const THEME = 'resources/css/filament/admin/theme.css';

    /**
     * Brand blues from yottocode.com. 50/100/200/400/500/900/950 are site tokens
     * (--yc-light-blue, price-card gradient, --yc-blue, --yc-blue-strong, title
     * gradient start, --yc-navy). 300/700/800 are in-between steps, and 600 is
     * the title-gradient end (#007ec1) darkened just enough for white text to
     * pass WCAG AA (5.2:1); #007ec1 itself is 4.4:1.
     *
     * @var array<int, string>
     */
    public const PRIMARY = [
        50 => '#f6fcff',
        100 => '#eaf6fc',
        200 => '#b9e3fa',
        300 => '#8bd3f7',
        400 => '#5bc3f5',
        500 => '#2aabee',
        600 => '#0072ae',
        700 => '#005d8f',
        800 => '#004a72',
        900 => '#00334e',
        950 => '#0f1626',
    ];

    /**
     * Navy-tinted greys ending in --yc-navy (#0f1626), so dark mode sits on the
     * same navy as the site's dark sections.
     *
     * @var array<int, string>
     */
    public const GRAY = [
        50 => '#f6f8fb',
        100 => '#eef1f6',
        200 => '#dfe3ea',
        300 => '#c3c9d5',
        400 => '#949db0',
        500 => '#626d84',
        600 => '#4a5670',
        700 => '#334058',
        800 => '#222d45',
        900 => '#172036',
        950 => '#0f1626',
    ];

    public function panel(Panel $panel): Panel
    {
        $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('YottoCode')
            ->brandLogo(asset('img/yottocode-logo.svg'))
            ->darkModeBrandLogo(asset('img/yottocode-logo-white.svg'))
            ->favicon(asset('img/yottocode-favicon.png'))
            ->brandLogoHeight('1.5rem')
            ->font('Inter')
            ->colors([
                'primary' => self::PRIMARY,
                'gray' => self::GRAY,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->navigationGroups(NavigationGroups::ordered())
            ->databaseNotifications()
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                // AccountWidget::class,
                // FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                RequirePaidSignUp::class,
            ])
            // Card 8.2: until the critical setup steps are done, every other page sends the client to
            // Setup. Persistent, so Livewire calls to a locked page's components are refused too.
            ->authMiddleware([RequireSetupFirst::class], isPersistent: true)
            // The shared phone frame, editor layout, template picker and Branding phone (components/phone-frame,
            // components/editor-layout, components/template-picker, components/branding-preview) are plain CSS and JS, also used by the sign-up pages.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '<link rel="stylesheet" href="'.e(asset('css/phone-frame.css')).'?v='.@filemtime(public_path('css/phone-frame.css')).'">'
                    .'<script src="'.e(asset('js/editor-layout.js')).'?v='.@filemtime(public_path('js/editor-layout.js')).'" defer></script>'
                    .'<script src="'.e(asset('js/template-picker.js')).'?v='.@filemtime(public_path('js/template-picker.js')).'" defer></script>'
                    // Card 8.6: the Branding phone's view switch (components/branding-preview).
                    .'<script src="'.e(asset('js/branding-preview.js')).'?v='.@filemtime(public_path('js/branding-preview.js')).'" defer></script>'
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn (): string => Blade::render('<div class="yc-sidebar-footer">
                    &copy; {{ date("Y") }} Powered by <a href="https://yottocode.com" target="_blank">YottoCode</a>
                </div>')
            );

        // The theme is built by Vite into public/build. Without a build (e.g. a
        // server that never ran `npm run build`) fall back to Filament's default
        // look instead of failing every admin page on a missing manifest entry.
        if (self::themeIsBuilt()) {
            $panel->viteTheme(self::THEME);
        }

        return $panel;
    }

    public static function themeIsBuilt(): bool
    {
        if (is_file(public_path('hot'))) {
            return true;
        }

        $manifest = public_path('build/manifest.json');

        if (! is_file($manifest)) {
            return false;
        }

        $entries = json_decode((string) file_get_contents($manifest), true);

        return is_array($entries) && array_key_exists(self::THEME, $entries);
    }
}
