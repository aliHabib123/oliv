<?php

namespace App\Filament\Pages\Concerns;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\Settings\StoreDetails;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Services\Home\HomeLayoutChoice;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Home\HomePreview;
use App\Services\Home\StarterHome;
use App\Services\Home\TopLevelTabs;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Livewire\Attributes\Locked;

/**
 * Card 8.8: the Home screen page follows the client's Home layout (card 8.7).
 *
 * - One Home screen for everyone: no tab bar, the editor shows the Home (the default home_tabs row).
 * - A Home screen for each top-level category: one tab per top-level category, in the client's order and
 *   named as shoppers see it (TopLevelTabs), each with a badge (Published, Draft changes, Not started).
 *   Tabs of categories that are no longer top-level aren't shown; their content is kept. Without any
 *   top-level category yet, the editor shows the Home (what shoppers get until there are categories).
 *
 * The layout is changed from here with "Change" and a dialog (switchToSingle / switchToTabs), or on Store
 * details; both go through HomeLayoutSwitch, and nothing reaches shoppers until the client publishes.
 *
 * A tab that is not started is set up from a template of the client's industry, by copying another tab,
 * or empty; that fills its draft, and it stays hidden from shoppers until it is published.
 *
 * Used by HomeScreen, which owns the section editor for the open tab.
 */
trait ManagesHomeTabs
{
    /** The client's chosen layout (HomeLayoutMode value), which the page follows. */
    #[Locked]
    public string $layoutMode = 'single';

    /** Card 8.8 QA: the page edits the layout shoppers see now while a switch is pending (editLive()). */
    #[Locked]
    public bool $editingLive = false;

    /** Whether the top-level categories were read from the store (false: a stand-in list during an outage). */
    #[Locked]
    public bool $storeRead = true;

    /** Category handle of the open tab; null = the Home. Changed only through selectTab(). */
    #[Locked]
    public ?string $activeTab = null;

    /** @var list<array{handle: string, title: string, gid: string|null}> the client's top-level categories, in their order */
    #[Locked]
    public array $categories = [];

    /** Whether the store answered with top-level categories (or couldn't be read, so we don't nag). */
    #[Locked]
    public bool $categoryMenuReady = false;

    public bool $previewOpen = false;

    public string $previewTitle = '';

    /**
     * Sections shown in the preset / tab preview window.
     *
     * @var list<array<string, mixed>>
     */
    public array $previewSectionsModal = [];

    protected function loadCategories(Tenant $tenant): void
    {
        $theme = HomeLayoutChoice::theme($tenant);

        // "Edit what shoppers see now" only while a switch waits to be published.
        $this->editingLive = $this->editingLive && app(HomeLayoutSwitch::class)->pending($tenant);
        $this->layoutMode = ($this->editingLive ? HomeLayoutMode::served($tenant, $theme) : HomeLayoutMode::for($tenant, $theme))->value;

        $tabs = app(TopLevelTabs::class)->for($tenant);

        $this->categories = $tabs['categories'];
        $this->storeRead = $tabs['store_read'];
        $this->categoryMenuReady = $tabs['categories'] !== [] || ! $tabs['store_read'];
        $this->activeTab = $this->showsTabs() ? $this->categories[0]['handle'] : null;
    }

    /**
     * Card 8.8 QA: while a switch waits to be published, the client can edit the layout shoppers see now
     * (the live Home or tabs) instead of the new one.
     */
    public function editLive(bool $live = true): void
    {
        $this->editingLive = $live;
        $this->loadCategories($this->resolveTenant());
        $this->openActiveTab();
    }

    /** Whether the page shows a tab per top-level category (and no Home of its own). */
    public function showsTabs(): bool
    {
        return $this->layoutMode === HomeLayoutMode::PerCategory->value && $this->categories !== [];
    }

    /** The Home ($handle null) or a top-level category's tab, matched by collection id, then handle. */
    protected function tabFor(?string $handle): ?HomeTab
    {
        if ($handle === null) {
            return HomeTab::where('tenant_id', $this->resolveTenant()->id)->default()->first();
        }

        $category = $this->category($handle);

        return $category === null ? null : HomeTab::forTopCategory($this->resolveTenant()->id, $category);
    }

    /**
     * The Home (key '') and each top-level category's tab (key: its handle now), matched as tabFor().
     *
     * @return array<string, HomeTab>
     */
    protected function tabsByHandle(): array
    {
        $home = HomeTab::where('tenant_id', $this->resolveTenant()->id)->default()->first();

        return [...($home ? ['' => $home] : []), ...HomeTab::forTopCategories($this->resolveTenant()->id, $this->categories)];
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
        return $this->activeTab === null ? 'Home' : ($this->category($this->activeTab)['title'] ?? 'Untitled category');
    }

    public function selectTab(?string $handle = null): void
    {
        // Tabs only exist for top-level categories, and only with a Home screen for each of them.
        if (! $this->showsTabs() || $handle === null || $this->category($handle) === null) {
            return;
        }

        $this->activeTab = $handle;
        $this->openActiveTab();
    }

    /**
     * Points the editor at the active tab (or clears it when the tab is not started yet).
     */
    protected function openActiveTab(): void
    {
        $tab = $this->tabFor($this->activeTab);

        $this->selectedTabId = $tab?->id;
        $this->fillForm();
    }

    /** @return list<string> */
    protected function categoryHandles(): array
    {
        return TopLevelTabs::handles($this->categories);
    }

    /**
     * Data for the layout line, the tab bar and the setup panel.
     *
     * @return array<string, mixed>
     */
    public function tabsViewData(): array
    {
        $tenant = $this->resolveTenant();
        $tabs = $this->tabsByHandle();
        $theme = HomeLayoutChoice::theme($tenant);
        $switch = app(HomeLayoutSwitch::class);

        $items = [];

        if ($this->showsTabs()) {
            foreach ($this->categories as $category) {
                $tab = $tabs[$category['handle']] ?? null;

                $items[] = [
                    'handle' => $category['handle'],
                    'title' => $category['title'],
                    'state' => $tab?->editorState() ?? HomeTab::STATE_NOT_STARTED,
                ];
            }
        }

        $active = $tabs[$this->activeTab ?? ''] ?? null;

        return [
            'tabs' => $items,
            'activeTab' => $this->activeTab,
            'activeTitle' => $this->activeTabTitle(),
            'activeIsSetUp' => $active !== null || $this->activeTab === null,
            'layout' => [
                'chosen' => HomeLayoutMode::from($this->layoutMode),
                'served' => HomeLayoutMode::served($tenant, $theme),
                'pending' => $switch->pending($tenant),
                'published_tabs' => $switch->publishedTabs($tenant, $this->categories),
                'editing_live' => $this->editingLive,
                'new' => HomeLayoutMode::for($tenant, $theme),
                'total_tabs' => count($this->categories),
                'no_categories' => $this->layoutMode === HomeLayoutMode::PerCategory->value && $this->categories === [],
            ],
            'categoryMenuReady' => $this->categoryMenuReady,
            'presets' => Preset::query()->availableFor($tenant)->orderBy('name')->get(['id', 'name', 'preview_image']),
            'copySources' => $this->copySources($tabs),
            'previewOpen' => $this->previewOpen,
            'previewTitle' => $this->previewTitle,
            'previewSections' => $this->previewSectionsModal,
        ];
    }

    /**
     * Tabs the open one can copy: the Home and the other top-level categories' tabs, when they have content.
     *
     * @param  array<string, HomeTab>  $tabs  keyed by category handle ('' = the Home)
     * @return list<array{id: int, title: string}>
     */
    private function copySources(array $tabs): array
    {
        $sources = [];

        foreach (['', ...$this->categoryHandles()] as $handle) {
            $tab = $tabs[$handle] ?? null;

            if ($tab !== null && $handle !== ($this->activeTab ?? '') && $tab->hasContent()) {
                $sources[] = ['id' => $tab->id, 'title' => $handle === '' ? 'your one Home screen' : $this->tabTitle($tab)];
            }
        }

        return $sources;
    }

    // ---- Switching the layout (card 8.8) ----

    /** Tabs → one Home: which tab to keep as the Home, with a small phone of each. */
    public function switchToSingleAction(): Action
    {
        return Action::make('switchToSingle')
            ->modalHeading('Switch to one Home screen for everyone')
            ->modalDescription('Pick the tab to keep as your Home screen. Your other tabs are kept as drafts and come back if you switch to tabs again. Shoppers keep seeing your tabs until you publish.')
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Switch to one Home screen')
            ->visible(fn (): bool => ! $this->editingLive && $this->layoutMode === HomeLayoutMode::PerCategory->value)
            ->fillForm(fn (): array => ['keep' => $this->keepOptions()[0]['value'] ?? null])
            ->schema(fn (): array => $this->keepOptions() === []
                ? [Text::make('None of your tabs has sections yet, so your Home screen stays as it is.')]
                : [
                    ViewField::make('keep')
                        ->hiddenLabel()
                        ->view('filament.pages.home-screen.keep-picker')
                        ->viewData(['options' => $this->keepOptions()])
                        ->in(array_column($this->keepOptions(), 'value'))
                        ->required(),
                ])
            ->action(function (array $data): void {
                $keep = is_numeric($data['keep'] ?? null)
                    ? HomeTab::where('tenant_id', $this->resolveTenant()->id)->whereNotNull('category_handle')->find((int) $data['keep'])
                    : null;

                app(HomeLayoutSwitch::class)->toSingle($this->resolveTenant(), $keep);

                $this->afterLayoutSwitch(
                    'Switched to one Home screen',
                    $keep ? "Your Home screen starts as a copy of {$this->tabTitle($keep)}." : 'Your Home screen is as you left it.',
                );
            });
    }

    /** One Home → tabs: per new tab, copy the current Home or start from the template. */
    public function switchToTabsAction(): Action
    {
        return Action::make('switchToTabs')
            ->modalHeading('Switch to a Home screen for each top-level category')
            ->modalDescription(fn (): string => $this->categories === []
                ? 'Pick your top-level categories first. Each one gets its own Home screen, and shoppers switch between them with tabs at the top.'
                : 'Choose how each tab starts. Everything stays a draft: shoppers keep seeing your one Home screen until every tab is published.')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Switch to tabs')
            ->modalSubmitAction(fn (Action $action) => $this->categories === [] ? false : $action)
            ->extraModalFooterActions(fn (): array => $this->categories === [] ? [
                Action::make('pickCategories')
                    ->label('Pick top-level categories')
                    ->url(StoreDetails::getUrl()),
            ] : [])
            ->visible(fn (): bool => ! $this->editingLive && $this->layoutMode === HomeLayoutMode::Single->value)
            ->fillForm(fn (): array => ['starts' => $this->defaultStarts()])
            ->schema(fn (): array => array_map(
                fn (array $category): ToggleButtons => ToggleButtons::make('starts.'.$category['handle'])
                    ->label($category['title'])
                    ->options($this->startOptions($category))
                    ->inline()
                    ->required(),
                $this->categories,
            ))
            ->action(function (array $data): void {
                $starts = array_filter((array) ($data['starts'] ?? []), fn (mixed $start): bool => is_string($start));

                app(HomeLayoutSwitch::class)->toPerCategory($this->resolveTenant(), $this->categories, $starts);

                $this->afterLayoutSwitch('Switched to tabs', 'Each top-level category now has its own Home screen.');
            });
    }

    /**
     * The tabs the client can keep as their Home: top-level categories' tabs with sections, in order, then
     * the Home they had before (when it has sections), each with its phone screen.
     *
     * @return list<array{value: string, title: string, note: string, screen: array<string, mixed>}>
     */
    protected function keepOptions(): array
    {
        if ($this->keepOptionsMemo !== null) {
            return $this->keepOptionsMemo;
        }

        $tenant = $this->resolveTenant();
        $tabs = $this->tabsByHandle();
        $preview = app(HomePreview::class);
        $options = [];

        foreach ([...$this->categoryHandles(), ''] as $handle) {
            $tab = $tabs[$handle] ?? null;

            if ($tab === null || ! $tab->hasContent()) {
                continue;
            }

            $options[] = [
                'value' => $handle === '' ? 'home' : (string) $tab->id,
                'title' => $handle === '' ? 'Your one Home screen from before' : $this->tabTitle($tab),
                'note' => match ($tab->editorState()) {
                    HomeTab::STATE_PUBLISHED => 'Published',
                    HomeTab::STATE_DRAFT => 'Draft changes',
                    default => 'Not started',
                },
                'screen' => $preview->build($tenant, $tab->editorSections() ?? []),
            ];
        }

        return $this->keepOptionsMemo = $options;
    }

    /** @var list<array<string, mixed>>|null keepOptions() for this request */
    private ?array $keepOptionsMemo = null;

    /** @return array<string, string> handle => what its tab starts with */
    private function defaultStarts(): array
    {
        $tabs = $this->tabsByHandle();
        $starts = [];

        foreach ($this->categories as $category) {
            $starts[$category['handle']] = HomeLayoutSwitch::defaultStart($tabs[$category['handle']] ?? null);
        }

        return $starts;
    }

    /**
     * @param  array{handle: string, title: string, gid: string|null}  $category
     * @return array<string, string>
     */
    private function startOptions(array $category): array
    {
        $options = [];

        if ($this->tabFor($category['handle'])?->hasContent()) {
            $options[HomeLayoutSwitch::START_KEEP] = 'Keep the one you made before';
        }

        $options[HomeLayoutSwitch::START_COPY] = 'Copy your current Home';

        if (app(StarterHome::class)->templateFor($this->resolveTenant()) !== null) {
            $options[HomeLayoutSwitch::START_TEMPLATE] = 'Start from the template';
        }

        return $options;
    }

    private function afterLayoutSwitch(string $title, string $body): void
    {
        $tenant = $this->resolveTenant()->refresh();

        $this->loadCategories($tenant);
        $this->openActiveTab();

        Notification::make()
            ->success()
            ->title($title)
            ->body($body.(app(HomeLayoutSwitch::class)->pending($tenant)
                ? ' It’s a draft: shoppers keep seeing '.HomeLayoutMode::served($tenant, HomeLayoutChoice::theme($tenant))->label().' until you publish.'
                : ' Shoppers already see this layout; your changes stay drafts until you publish.'))
            ->send();
    }

    // ---- Starting a tab ----

    public function startFromPreset(int $presetId): void
    {
        $preset = Preset::query()->availableFor($this->resolveTenant())->find($presetId);
        $sections = $preset?->startingSections($this->resolveTenant());

        if ($sections === null) {
            $this->notifyFailure('This template isn’t available for your app.');

            return;
        }

        $this->fillActiveTab($sections);

        Notification::make()
            ->title('Template applied')
            ->body("{$this->activeTabTitle()} now starts from “{$preset->name}” as a draft. Shoppers see it once you publish.")
            ->success()
            ->send();
    }

    public function copyFromTab(int $tabId): void
    {
        $source = HomeTab::where('tenant_id', $this->resolveTenant()->id)->find($tabId);

        if (! $source || ! $source->hasContent()) {
            $this->notifyFailure('That tab has nothing to copy.');

            return;
        }

        // What the other tab's editor shows (its draft, else its published sections).
        $this->fillActiveTab($source->editorSections());

        Notification::make()
            ->title('Tab copied')
            ->body("{$this->activeTabTitle()} now has the same sections as {$this->tabTitle($source)}, as a draft. Shoppers see it once you publish.")
            ->success()
            ->send();
    }

    public function startEmpty(): void
    {
        $this->fillActiveTab([]);
    }

    public function previewPreset(int $presetId): void
    {
        $preset = Preset::query()->availableFor($this->resolveTenant())->find($presetId);

        $this->openPreview($preset?->name ?? '', $preset?->startingSections($this->resolveTenant()));
    }

    public function previewTab(int $tabId): void
    {
        $tab = HomeTab::where('tenant_id', $this->resolveTenant()->id)->find($tabId);

        $this->openPreview(
            $tab ? $this->tabTitle($tab) : '',
            $tab?->editorSections(),
        );
    }

    public function closePreview(): void
    {
        $this->previewOpen = false;
        $this->previewSectionsModal = [];
    }

    /**
     * @param  list<array<string, mixed>>|null  $sections
     */
    private function openPreview(string $title, ?array $sections): void
    {
        // Guard against huge legacy payloads (eg base64 assets) freezing the browser.
        if ($sections === null || strlen((string) json_encode($sections)) > 250_000) {
            $this->closePreview();
            $this->notifyFailure('There is no preview for this one.');

            return;
        }

        $this->previewTitle = $title;
        $this->previewSectionsModal = $sections;
        $this->previewOpen = true;
    }

    /**
     * Puts sections in the active tab's draft, then opens it in the editor. A tab created here is
     * hidden from shoppers and unpublished until it is published.
     *
     * @param  list<array<string, mixed>>  $sections
     */
    private function fillActiveTab(array $sections): void
    {
        $category = $this->activeTab === null ? null : $this->category($this->activeTab);

        if ($this->activeTab !== null && $category === null) {
            $this->notifyFailure('That category is no longer one of your top-level categories.');

            return;
        }

        app(HomeLayoutSwitch::class)->fillDraft($this->resolveTenant(), $category, $sections);

        $this->closePreview();
        $this->openActiveTab();
    }

    private function tabTitle(HomeTab $tab): string
    {
        if ($tab->category_handle === null) {
            return 'your Home screen';
        }

        foreach ($this->tabsByHandle() as $handle => $matched) {
            if ($handle !== '' && $matched->is($tab)) {
                return $this->category($handle)['title'] ?? $tab->label();
            }
        }

        return $tab->label();
    }

    private function notifyFailure(string $message): void
    {
        Notification::make()->title('Couldn’t do that')->body($message)->danger()->send();
    }

    /** Where clients pick their top-level categories and answer the layout question (card 8.7). */
    public function storeDetailsUrl(): string
    {
        return StoreDetails::getUrl();
    }
}
