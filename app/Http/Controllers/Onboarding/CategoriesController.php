<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Collection;
use App\Services\Onboarding\WizardPreview;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class CategoriesController extends Controller
{
    public function __construct(
        private CommerceManager $commerce,
        private WizardPreview $preview,
    ) {}

    /**
     * Step 3 of onboarding — pick which store collections become the app's
     * main categories. On save the store's category menu is built from the selection.
     */
    public function show(Tenant $tenant): View|RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $collections = [];
        $error = null;

        try {
            $collections = array_map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'title' => $collection->title,
                'handle' => $collection->slug,
                'image_url' => $collection->image?->url,
            ], $this->commerce->forTenant($tenant)->allCollections());
        } catch (\Throwable $e) {
            Log::error('Onboarding categories: failed to load collections', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);
            $error = 'We could not load your collections from Shopify. Please try again.';
        }

        $selectedIds = old('selected_ids', $this->savedSelection($tenant));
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
            'selected_ids.required' => 'Pick at least one collection to use as a main category.',
        ]);

        try {
            // Re-fetch from the store so titles/ids are trusted, ordered by the selection.
            $store = $this->commerce->forTenant($tenant);
            $all = collect($store->allCollections())->keyBy('id');
            $chosen = collect($validated['selected_ids'])
                ->map(fn (string $id): ?Collection => $all->get($id))
                ->filter()
                ->values()
                ->all();

            if (empty($chosen)) {
                return back()->withErrors(['selected_ids' => 'Those collections could not be found in your store.']);
            }

            $store->replaceCategories($chosen);
        } catch (\Throwable $e) {
            Log::error('Onboarding categories: failed to build the category menu', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors(['selected_ids' => 'We could not save your categories to Shopify. Please try again.']);
        }

        $this->persistSelection($tenant, $validated['selected_ids']);

        return redirect()->to(StoreInfoController::signedShowUrl($tenant))
            ->with('status', 'Your categories have been set up.');
    }

    private function persistSelection(Tenant $tenant, array $collectionIds): void
    {
        $config = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
        $full = $config->config ?? [];
        $full['categories'] = ['collection_ids' => array_values($collectionIds)];
        // Surfacing main-category tabs depends on this sync flag elsewhere in the app.
        $full['basic'] = array_merge($full['basic'] ?? [], ['sync_level_0_categories' => true]);
        $config->config = $full;
        $config->save();
    }

    /**
     * @return array<int, string>
     */
    private function savedSelection(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->first();

        return $config?->config['categories']['collection_ids'] ?? [];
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
