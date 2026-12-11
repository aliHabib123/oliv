<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Onboarding\WizardPreview;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StoreInfoController extends Controller
{
    public function __construct(private WizardPreview $preview) {}

    /**
     * Step 5 of onboarding — contact details, social links and policy URLs.
     * All fields are optional; the merchant can finish without them.
     */
    public function show(Tenant $tenant): View|RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $config = AppConfiguration::where('tenant_id', $tenant->id)->first()?->config ?? [];

        $contact = old('contact', $config['contact'] ?? []);
        $social = old('social_media', $config['social_media'] ?? []);
        $pages = old('static_pages', $config['static_pages'] ?? []);

        return view('onboarding.store-info', [
            'tenant' => $tenant,
            'saveUrl' => self::signedSaveUrl($tenant),
            'screen' => $this->preview->screen($tenant, $config['basic'] ?? []),
            'appName' => $config['basic']['app_name'] ?? $tenant->name,
            'info' => $this->preview->storeInfo($contact, $social, $pages),
            'contact' => $contact,
            'social' => $social,
            'pages' => $pages,
        ]);
    }

    /**
     * Persist store info, mark onboarding complete, and advance to Finish.
     */
    public function save(Request $request, Tenant $tenant): RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $validated = $request->validate([
            'contact.email' => ['nullable', 'email', 'max:255'],
            'contact.phone' => ['nullable', 'string', 'max:255'],
            'contact.address' => ['nullable', 'string', 'max:500'],
            'social_media.facebook' => ['nullable', 'url', 'max:255'],
            'social_media.instagram' => ['nullable', 'url', 'max:255'],
            'social_media.twitter' => ['nullable', 'url', 'max:255'],
            'social_media.tiktok' => ['nullable', 'url', 'max:255'],
            'static_pages.privacy_policy' => ['nullable', 'url:https', 'max:255'],
            'static_pages.return_policy' => ['nullable', 'url:https', 'max:255'],
            'static_pages.shipping_policy' => ['nullable', 'url:https', 'max:255'],
            'static_pages.about_us' => ['nullable', 'url:https', 'max:255'],
        ], [
            'static_pages.*.url' => 'Use a secure link that starts with https://.',
        ]);

        $config = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
        $full = $config->config ?? [];

        $full['contact'] = array_filter($validated['contact'] ?? [], fn ($v) => filled($v));
        $full['social_media'] = array_filter($validated['social_media'] ?? [], fn ($v) => filled($v));
        $full['static_pages'] = array_filter($validated['static_pages'] ?? [], fn ($v) => filled($v));
        // Keeps what earlier steps saved there (the chosen template, card 6.13).
        $full['onboarding'] = [...($full['onboarding'] ?? []), 'completed_at' => now()->toIso8601String()];

        $config->config = $full;
        $config->save();

        return redirect()->to(FinishController::signedShowUrl($tenant));
    }

    private function isShopifyConnected(Tenant $tenant): bool
    {
        return filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token);
    }

    public static function signedShowUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.store-info.show', $tenant);
    }

    public static function signedSaveUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.store-info.save', $tenant);
    }
}
