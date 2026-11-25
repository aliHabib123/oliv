<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomePreview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Step 2 of onboarding (card 3.2): the client picks the theme their app uses (Fashion or
 * Grocery). Each theme shows its colors, fonts and a sample home screen. Saving sets
 * tenants.theme_id; the client can switch later in Branding.
 *
 * Both routes are signed, so a client can only set the theme of the account in their link.
 */
class ThemeController extends Controller
{
    public function __construct(private HomePreview $preview) {}

    public function show(Tenant $tenant): View|RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $themes = Theme::query()->orderBy('id')->get();

        return view('onboarding.theme', [
            'tenant' => $tenant,
            'themes' => $themes,
            'screens' => $themes->mapWithKeys(fn (Theme $theme): array => [$theme->key => $this->preview->themeScreen($theme)])->all(),
            'selected' => old('theme', ($tenant->theme ?? Theme::default())?->key),
            'saveUrl' => self::signedSaveUrl($tenant),
        ]);
    }

    public function save(Request $request, Tenant $tenant): RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $validated = $request->validate([
            'theme' => ['required', 'string', Rule::exists('themes', 'key')],
        ], [
            'theme.required' => 'Pick the theme that fits your store.',
            'theme.exists' => 'Pick one of the themes shown.',
        ]);

        // The Tenant updated hook clears the client's home cache after commit.
        $tenant->update(['theme_id' => Theme::where('key', $validated['theme'])->value('id')]);

        return redirect()->to(BrandingController::signedShowUrl($tenant))
            ->with('status', 'Your theme has been saved.');
    }

    private function isShopifyConnected(Tenant $tenant): bool
    {
        return filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token);
    }

    public static function signedShowUrl(Tenant $tenant): string
    {
        return URL::signedRoute('onboarding.theme.show', ['tenant' => $tenant->id]);
    }

    public static function signedSaveUrl(Tenant $tenant): string
    {
        return URL::signedRoute('onboarding.theme.save', ['tenant' => $tenant->id]);
    }
}
