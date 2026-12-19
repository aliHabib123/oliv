<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\HomeLayoutMode;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Categories\StoreCategories;
use App\Services\Categories\StoreCategoriesException;
use App\Services\Home\HomeLayoutChoice;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Onboarding\WizardPreview;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CategoriesController extends Controller
{
    public function __construct(
        private StoreCategories $categories,
        private WizardPreview $preview,
    ) {}

    /**
     * Step 4 of onboarding: Top-level categories. The client picks which store collections shoppers browse
     * first (on save the store's category menu is built from them, in order), then answers one question:
     * one Home screen for everyone, or one for each top-level category (card 8.7).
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

        $selectedIds = array_values(array_filter((array) old('selected_ids', $this->categories->selection($tenant)), 'is_string'));
        $collections = $this->preview->orderCollections($collections, $selectedIds);
        $layout = HomeLayoutChoice::parse(old('home_layout_mode')) ?? HomeLayoutChoice::selected($tenant);
        $theme = HomeLayoutChoice::theme($tenant);

        return view('onboarding.categories', [
            'tenant' => $tenant,
            'saveUrl' => self::signedSaveUrl($tenant),
            'description' => HomeLayoutChoice::description($theme),
            'collections' => $collections,
            'selectedIds' => $selectedIds,
            'layout' => $layout->value,
            'layoutOptions' => HomeLayoutChoice::options($theme),
            'preview' => $this->preview->topCategories($tenant, $this->preview->categories($collections, $selectedIds), $layout),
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
            'home_layout_mode' => ['nullable', Rule::enum(HomeLayoutMode::class)],
        ], [
            'selected_ids.required' => 'Pick at least one collection to use as a top-level category.',
            'home_layout_mode' => 'Choose one Home screen for everyone or one for each top-level category.',
        ]);

        try {
            $this->categories->save($tenant, $validated['selected_ids']);
        } catch (StoreCategoriesException $e) {
            return back()->withInput()->withErrors(['selected_ids' => $e->getMessage()]);
        }

        // Saved only once the categories are: a refused save changes nothing. The industry's default is
        // stored as null, so the client keeps following their industry. At sign-up no shopper has the app
        // yet, so the choice is not a draft (card 8.8).
        if (($layout = HomeLayoutChoice::parse($validated['home_layout_mode'] ?? null)) !== null) {
            app(HomeLayoutSwitch::class)->choose($tenant, $layout, draft: false);
        }

        return redirect()->to(StoreInfoController::signedShowUrl($tenant))
            ->with('status', 'Your top-level categories have been set up.');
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
