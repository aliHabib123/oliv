<?php

namespace App\Services;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Home\LegacyBlockConverter;
use Illuminate\Support\Facades\Log;

class CategorySyncService
{
    public function __construct(
        private CommerceManager $commerce
    ) {}

    /**
     * The store's top-level categories that list a collection, as home screen tabs see them.
     * Read from the (cached) store; pass $fresh to drop the client's store cache first.
     *
     * @return list<array{handle: string, title: string, gid: string}>
     *
     * @throws CommerceException
     */
    public function menuCategories(Tenant $tenant, bool $fresh = false): array
    {
        if ($fresh) {
            CachingCommerceProvider::forget($tenant);
        }

        $categories = array_filter(
            $this->commerce->forTenant($tenant)->categories(),
            fn (Category $category) => $category->type === CategoryType::Collection && $category->collectionId && $category->slug,
        );

        return array_values(array_map(fn (Category $category) => [
            'handle' => $category->slug,
            'title' => $category->title,
            'gid' => $category->collectionId,
        ], $categories));
    }

    /**
     * Sync categories from the store's category menu. Does not auto-create layouts.
     * User should assign layouts via the Home Layout Assignments page.
     *
     * @return array{success: bool, message: string, categories: array, empty?: bool}
     */
    public function syncCategories(Tenant $tenant): array
    {
        try {
            $categories = $this->menuCategories($tenant, fresh: true);

            if (empty($categories)) {
                return [
                    'success' => false,
                    'message' => 'No collection categories found in the store\'s category menu',
                    'categories' => [],
                    'empty' => true,
                ];
            }

            // Update existing layout metadata for synced categories
            foreach ($categories as $category) {
                $existingTab = HomeTab::where('tenant_id', $tenant->id)
                    ->where('category_handle', $category['handle'])
                    ->first();

                if ($existingTab) {
                    // Update metadata only (keep the tab's sections intact)
                    $existingTab->update([
                        'category_gid' => $category['gid'],
                        'category_title' => $category['title'],
                    ]);
                }
            }

            // Ensure there's a default layout if none exists
            $defaultTab = HomeTab::where('tenant_id', $tenant->id)
                ->where('is_default', true)
                ->first();

            if (! $defaultTab) {
                // Load template for default layout
                $templatePath = storage_path('app/templates/tenant_1_home_layout.json');
                $templateLayout = [];

                if (file_exists($templatePath)) {
                    $templateLayout = json_decode(file_get_contents($templatePath), true);
                }

                // Tenant's existing home_layout or the template, as sections
                $defaultBlocks = $tenant->home_layout ?: $templateLayout ?: [];

                HomeTab::create([
                    'tenant_id' => $tenant->id,
                    'category_handle' => null,
                    'category_gid' => null,
                    'category_title' => null,
                    'is_default' => true,
                    'sections' => app(LegacyBlockConverter::class)->convert($defaultBlocks, ['tenant_id' => $tenant->id], $tenant->defaultLanguage()),
                    'name' => 'Default tab',
                    'status' => 'active',
                ]);
            }

            Log::info('Categories synced successfully', [
                'tenant_id' => $tenant->id,
                'categories_found' => count($categories),
            ]);

            return [
                'success' => true,
                'message' => 'Successfully synced '.count($categories).' categories from the store\'s category menu',
                'categories' => $categories,
            ];

        } catch (\Throwable $e) {
            Log::error('Category sync failed', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'message' => 'Failed to sync categories: '.$e->getMessage(),
                'categories' => [],
            ];
        }
    }
}
