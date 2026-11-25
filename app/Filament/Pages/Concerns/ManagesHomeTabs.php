<?php

namespace App\Filament\Pages\Concerns;

use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Services\Shopify\ShopifyStorefrontService;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;

/**
 * Tabs of the Home screen page: the default tab plus one per top category
 * (from the Shopify "flutter-menu"). A category without a tab is set up from a
 * preset of the client's theme, by copying another tab, or empty.
 *
 * Used by HomeScreen, which owns the section editor for the selected tab.
 */
trait ManagesHomeTabs
{
    /** Category handle of the open tab; null = the default tab. Changed only through selectTab(). */
    #[Locked]
    public ?string $activeTab = null;

    /** @var list<array{handle: string, title: string, gid: string|null}> */
    #[Locked]
    public array $categories = [];

    /** Whether the Shopify category menu exists and has items. */
    #[Locked]
    public bool $categoryMenuReady = false;

    public bool $previewOpen = false;

    public string $previewTitle = '';

    /** @var array<int|string, mixed> */
    public array $previewBlocks = [];

    protected function loadCategories(Tenant $tenant): void
    {
        $categories = [];

        try {
            $menu = (new ShopifyStorefrontService)->getMenuByHandle($tenant, 'flutter-menu');
        } catch (\Throwable) {
            $menu = null;
        }

        $this->categoryMenuReady = is_array($menu) && ! empty($menu['items']);

        foreach (($menu['items'] ?? []) as $item) {
            if (! isset($item['resourceId'], $item['title'], $item['url'])) {
                continue;
            }

            $handle = basename((string) parse_url($item['url'], PHP_URL_PATH));
            $categories[$handle] = ['handle' => $handle, 'title' => $item['title'], 'gid' => $item['resourceId']];
        }

        // Tabs already set up stay reachable even if the menu changed or Shopify is down.
        HomeTab::where('tenant_id', $tenant->id)
            ->whereNotNull('category_handle')
            ->orderBy('category_title')
            ->get(['category_handle', 'category_title', 'category_gid'])
            ->each(function (HomeTab $tab) use (&$categories): void {
                $categories[$tab->category_handle] ??= [
                    'handle' => $tab->category_handle,
                    'title' => $tab->category_title ?: $tab->category_handle,
                    'gid' => $tab->category_gid,
                ];
            });

        $this->categories = array_values($categories);
    }

    protected function tabFor(?string $handle): ?HomeTab
    {
        $query = HomeTab::where('tenant_id', $this->resolveTenant()->id);

        return $handle === null
            ? $query->default()->first()
            : $query->forCategory($handle)->first();
    }

    /**
     * @return array{handle: string, title: string, gid: string|null}|null
     */
    protected function category(?string $handle): ?array
    {
        return collect($this->categories)->firstWhere('handle', $handle);
    }

    public function activeTabTitle(): string
    {
        return $this->activeTab === null ? 'Default tab' : ($this->category($this->activeTab)['title'] ?? $this->activeTab);
    }

    public function selectTab(?string $handle = null): void
    {
        $handle = $handle === '' ? null : $handle;

        if ($handle !== null && $this->category($handle) === null) {
            return;
        }

        $this->activeTab = $handle;
        $this->openActiveTab();
    }

    /**
     * Points the editor at the active tab (or clears it when the tab is not set up yet).
     */
    protected function openActiveTab(): void
    {
        $tab = $this->tabFor($this->activeTab);

        $this->selectedTabId = $tab?->id;
        $this->fillForm();

        $this->dispatch('preview-updated', data: $this->liveBlocks);
    }

    /**
     * Data for the tab bar and setup views.
     *
     * @return array<string, mixed>
     */
    public function tabsViewData(): array
    {
        $tenant = $this->resolveTenant();
        $tabs = HomeTab::where('tenant_id', $tenant->id)->get()->keyBy(fn (HomeTab $tab) => $tab->category_handle ?? '');

        $items = [[
            'handle' => null,
            'title' => 'Default tab',
            'state' => isset($tabs['']) ? ($tabs['']->status === 'active' ? 'shown' : 'hidden') : 'empty',
        ]];

        foreach ($this->categories as $category) {
            $tab = $tabs[$category['handle']] ?? null;

            $items[] = [
                'handle' => $category['handle'],
                'title' => $category['title'],
                'state' => $tab ? ($tab->status === 'active' ? 'shown' : 'hidden') : 'not_set_up',
            ];
        }

        $active = $tabs[$this->activeTab ?? ''] ?? null;

        return [
            'tabs' => $items,
            'activeTab' => $this->activeTab,
            'activeTitle' => $this->activeTabTitle(),
            'activeIsSetUp' => $active !== null || $this->activeTab === null,
            'activeIsShown' => $active?->status === 'active',
            'activeIsCategory' => $this->activeTab !== null && $active !== null,
            'categoryMenuReady' => $this->categoryMenuReady,
            'presets' => Preset::query()->availableFor($tenant)->orderBy('name')->get(['id', 'name', 'preview_image']),
            'copySources' => $tabs
                ->reject(fn (HomeTab $tab) => ($tab->category_handle ?? null) === $this->activeTab)
                ->filter(fn (HomeTab $tab) => ! empty($tab->layout_data))
                ->map(fn (HomeTab $tab) => ['id' => $tab->id, 'title' => $tab->is_default ? 'Default tab' : ($tab->category_title ?: $tab->category_handle)])
                ->values()
                ->all(),
            'previewOpen' => $this->previewOpen,
            'previewTitle' => $this->previewTitle,
            'previewBlocks' => $this->previewBlocks,
        ];
    }

    public function startFromPreset(int $presetId): void
    {
        $preset = Preset::query()->availableFor($this->resolveTenant())->find($presetId);
        $blocks = $preset?->blocks();

        if ($blocks === null) {
            $this->notifyFailure('This preset isn’t available for your theme.');

            return;
        }

        $this->fillActiveTab($blocks);

        Notification::make()
            ->title('Preset applied')
            ->body("{$this->activeTabTitle()} now starts from “{$preset->name}”.")
            ->success()
            ->send();
    }

    public function copyFromTab(int $tabId): void
    {
        $source = HomeTab::where('tenant_id', $this->resolveTenant()->id)->find($tabId);

        if (! $source || empty($source->layout_data)) {
            $this->notifyFailure('That tab has nothing to copy.');

            return;
        }

        $this->fillActiveTab($source->layout_data);

        Notification::make()
            ->title('Tab copied')
            ->body("{$this->activeTabTitle()} now has the same sections as {$this->tabTitle($source)}.")
            ->success()
            ->send();
    }

    public function startEmpty(): void
    {
        $this->fillActiveTab([]);
    }

    /**
     * Shows or hides the active category tab in the app. Hidden tabs fall back to the default tab.
     */
    public function toggleShown(): void
    {
        if ($this->activeTab === null || ! ($tab = $this->tabFor($this->activeTab))) {
            return;
        }

        $tab->update(['status' => $tab->status === 'active' ? 'inactive' : 'active']);

        Notification::make()
            ->title($tab->status === 'active' ? 'Tab shown' : 'Tab hidden')
            ->body($tab->status === 'active'
                ? "Shoppers now see the {$this->tabTitle($tab)} tab."
                : "Shoppers see the default tab for {$this->tabTitle($tab)} until you show it again.")
            ->success()
            ->send();
    }

    public function previewPreset(int $presetId): void
    {
        $preset = Preset::query()->availableFor($this->resolveTenant())->find($presetId);

        $this->openPreview($preset?->name ?? '', $preset?->blocks());
    }

    public function previewTab(int $tabId): void
    {
        $tab = HomeTab::where('tenant_id', $this->resolveTenant()->id)->find($tabId);

        $this->openPreview($tab ? $this->tabTitle($tab) : '', $tab?->layout_data);
    }

    public function closePreview(): void
    {
        $this->previewOpen = false;
        $this->previewBlocks = [];
    }

    /**
     * @param  array<int|string, mixed>|null  $blocks
     */
    private function openPreview(string $title, ?array $blocks): void
    {
        // Guard against huge legacy payloads (eg base64 assets) freezing the browser.
        if ($blocks === null || strlen((string) json_encode($blocks)) > 250_000) {
            $this->closePreview();
            $this->notifyFailure('There is no preview for this one.');

            return;
        }

        $this->previewTitle = $title;
        $this->previewBlocks = $blocks;
        $this->previewOpen = true;
    }

    /**
     * Creates or replaces the active tab's sections, then opens it in the editor.
     *
     * @param  array<int|string, mixed>  $blocks
     */
    private function fillActiveTab(array $blocks): void
    {
        $tenant = $this->resolveTenant();
        $tab = $this->tabFor($this->activeTab);

        if ($tab) {
            $tab->update(['layout_data' => $blocks]);
        } elseif ($this->activeTab === null) {
            HomeTab::create([
                'tenant_id' => $tenant->id,
                'is_default' => true,
                'layout_data' => $blocks,
                'name' => 'Default tab',
                'status' => 'active',
            ]);
        } else {
            $category = $this->category($this->activeTab);

            if ($category === null) {
                $this->notifyFailure('That category is no longer in your menu.');

                return;
            }

            HomeTab::create([
                'tenant_id' => $tenant->id,
                'category_handle' => $category['handle'],
                'category_gid' => $category['gid'],
                'category_title' => $category['title'],
                'is_default' => false,
                'layout_data' => $blocks,
                'name' => $category['title'],
                'status' => 'active',
            ]);
        }

        $this->closePreview();
        $this->openActiveTab();
    }

    private function tabTitle(HomeTab $tab): string
    {
        return $tab->is_default ? 'the default tab' : ($tab->category_title ?: (string) $tab->category_handle);
    }

    private function notifyFailure(string $message): void
    {
        Notification::make()->title('Couldn’t do that')->body($message)->danger()->send();
    }
}
