<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Categories\StoreCategories;
use App\Services\Categories\StoreCategoriesException;
use App\Services\Onboarding\WizardPreview;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CategoriesController extends Controller
{
    public function __construct(
        private StoreCategories $categories,
        private WizardPreview $preview,
    ) {}

    /**
     * Step 4 of onboarding — pick which store collections become the app's
     * categories. On save the store's category menu is built from the selection.
     */
    public function show(Tenant $tenant): View|RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $collections = [];
        $error = null;

        try {
            $collections = $this->categories->collections($tenant);
        } catch (StoreCategoriesException $e) {
            $error = $e->getMessage();
        }

        $selectedIds = old('selected_ids', $this->categories->selection($tenant));
        $collections = $this->preview->orderCollections($collections, $selectedIds);

        return view('onboarding.categories', [
            'tenant' => $tenant,
            'saveUrl' => self::signedSaveUrl($tenant),
            'screen' => $this->preview->screen($tenant, $this->basicConfig($tenant)),
            'appName' => $this->basicConfig($tenant)['app_name'] ?? $tenant->name,
            'collections' => $collections,
            'selectedIds' => $selectedIds,
            'categories' => $this->preview->categories($collections, $selectedIds),
            'loadError' => $error,
        ]);
    }

    /**
     * Build/refresh the store's category menu from the selected collections.
     */
    public function save(Request $request, Tenant $tenant): RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $validated = $request->validate([
            'selected_ids' => ['required', 'array', 'min:1'],
            'selected_ids.*' => ['string'],
        ], [
            'selected_ids.required' => 'Pick at least one collection to use as a category.',
        ]);

        try {
            $this->categories->save($tenant, $validated['selected_ids']);
        } catch (StoreCategoriesException $e) {
            return back()->withErrors(['selected_ids' => $e->getMessage()]);
        }

        return redirect()->to(StoreInfoController::signedShowUrl($tenant))
            ->with('status', 'Your categories have been set up.');
    }

    /** @return array<string, mixed> */
    private function basicConfig(Tenant $tenant): array
    {
        return AppConfiguration::where('tenant_id', $tenant->id)->first()?->config['basic'] ?? [];
    }

    private function isShopifyConnected(Tenant $tenant): bool
    {
        return filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token);
    }

    public static function signedShowUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.categories.show', $tenant);
    }

    public static function signedSaveUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.categories.save', $tenant);
    }
}
