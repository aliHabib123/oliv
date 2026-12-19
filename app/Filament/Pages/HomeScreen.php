<?php

namespace App\Filament\Pages;

use App\Enums\HomeLayoutMode;
use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Concerns\EditsSections;
use App\Filament\Pages\Concerns\ManagesHomeTabs;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\Components\EditorLayout;
use App\Filament\Schemas\HomeSectionBlocks;
use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Home\HomeTabPublisher;
use App\Services\Home\InvalidSectionsException;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Home\SectionValidator;
use App\Services\Home\StarterHome;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * One page for the client's Home screen, following their Home layout (card 8.8, ManagesHomeTabs): the one
 * Home, or a tab per top-level category; and the section editor with a live preview for the open one.
 *
 * Saving stores a draft (home_tabs.draft_sections); shoppers keep seeing the published sections until the
 * client publishes (HomeTabPublisher). Publishing also publishes a layout switch once it is ready
 * (HomeLayoutSwitch::publishLayout()).
 */
class HomeScreen extends Page
{
    use EditsSections;
    use ManagesHomeTabs;
    use RemembersMissingUploads;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::STOREFRONT;

    protected static ?int $navigationSort = 1;

    /** Client sidebar only; staff opening it keep the old behaviour. */
    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    protected static ?string $navigationLabel = 'Home screen';

    protected static ?string $title = 'Home screen';

    protected static ?string $slug = 'home-screen';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    protected ?Tenant $tenant = null;

    /** Id of the home_tabs row being edited; null while the open tab is not set up. */
    #[Locked]
    public ?int $selectedTabId = null;

    /**
     * The open tab's sections as the editor holds them (the draft), with temp upload URLs
     * resolved, for the phone preview.
     *
     * @var list<array<string, mixed>>
     */
    public array $previewSections = [];

    /**
     * Section types of the open tab that the client's theme doesn't include (left out of the editor).
     *
     * @var list<string>
     */
    #[Locked]
    public array $sectionsLeftOut = [];

    public static function canAccess(): bool
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasAnyRole')) {
            return $user->hasAnyRole(['super_admin', 'owner', 'admin']);
        }

        return false;
    }

    /** Card 5.5: the Home screen guide, next to the editor. */
    protected function getHeaderActions(): array
    {
        return [
            GuideLink::action(Guide::HomeScreen),
        ];
    }

    public function mount(): void
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            abort(403);
        }

        // Super admin: use the existing Tenants resource to choose which tenant's layout to edit.
        if ($user->hasRole('super_admin')) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->tenant = $this->resolveTenant();

        $this->loadCategories($this->tenant);

        // ?tab=<category handle> opens that tab (links from the Overview); unknown handles are ignored.
        $tab = request()->query('tab');

        if ($this->showsTabs() && is_string($tab) && $tab !== '' && $this->category($tab) !== null) {
            $this->activeTab = $tab;
        }

        $this->openActiveTab();
    }

    protected function resolveTenant(): Tenant
    {
        if ($this->tenant instanceof Tenant) {
            return $this->tenant;
        }

        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            abort(403);
        }

        $tenantId = $user->tenant_id ?? null;

        if (! $tenantId) {
            abort(404);
        }

        /** @var Tenant $tenant */
        $tenant = Tenant::query()->findOrFail($tenantId);

        $this->tenant = $tenant;

        return $tenant;
    }

    protected function theme(): ?Theme
    {
        return $this->resolveTenant()->theme ?? Theme::default();
    }

    /**
     * Sections the editor opens for a tab: its draft, else its published sections (v2),
     * falling back to a conversion of the legacy blocks.
     *
     * @return list<array<string, mixed>>
     */
    protected function storedSections(?HomeTab $homeTab): array
    {
        $tenant = $this->resolveTenant();

        if ($homeTab) {
            return $homeTab->editorSections() ?? [];
        }

        // The Home falls back to the pre-tabs tenants.home_layout; a category tab that is not
        // started yet has no sections (the setup panel is shown instead of the editor).
        return $this->activeTab === null
            ? app(LegacyBlockConverter::class)->convert($tenant->home_layout ?? [], ['tenant_id' => $tenant->id], $tenant->defaultLanguage())
            : [];
    }

    protected function fillForm(): void
    {
        $tenant = $this->resolveTenant();

        $homeTab = $this->selectedTabId
            ? HomeTab::where('tenant_id', $tenant->id)->find($this->selectedTabId)
            : null;

        $this->selectedTabId = $homeTab?->id;

        $allowed = collect($this->theme()?->toContract()['allowed_sections'] ?? [])->pluck('type')->all();
        $leftOut = [];
        $items = $this->builderItems($this->storedSections($homeTab), $allowed, $leftOut);

        $this->sectionsLeftOut = array_values(array_unique($leftOut));

        $this->form->fill(['sections' => $items]);

        $this->refreshPreview();
    }

    /**
     * Saves the editor as the open tab's draft. Shoppers keep seeing the published version.
     */
    public function save(): void
    {
        if ($this->saveDraft() === null) {
            return;
        }

        $tab = $this->openTab();

        Notification::make()
            ->success()
            ->title($tab?->hasDraft() ? 'Draft saved' : 'No changes to publish')
            ->body($tab?->hasDraft()
                ? 'Shoppers still see the published version. Publish when you’re ready.'
                : 'This is the same as what shoppers see.')
            ->send();
    }

    /**
     * Saves the editor as the draft, then publishes it: the draft becomes what shoppers see.
     */
    public function publish(): void
    {
        $tab = $this->saveDraft();

        if ($tab === null) {
            return;
        }

        // saveDraft() has the tab follow its category as the store has it now (renamed or recreated collections).
        try {
            $published = app(HomeTabPublisher::class)->publish($tab, $this->theme());
        } catch (InvalidSectionsException $exception) {
            throw ValidationException::withMessages($this->fieldErrors($exception->errors));
        }

        $tenant = $this->resolveTenant();
        $switch = app(HomeLayoutSwitch::class);
        // Not while editing what shoppers see now, and never from a stand-in list during a store outage:
        // that could publish tabs before every top-level category has one (card 8.8 QA).
        $layoutPublished = ! $this->editingLive && $this->storeRead && $switch->publishLayout($tenant, $this->categories);
        $chosen = HomeLayoutMode::from($this->layoutMode);

        if ($published) {
            $this->sectionsLeftOut = [];
        }

        // A switch still waiting for tabs: say what's left, so the client knows why shoppers don't see it yet.
        $waiting = match (true) {
            $this->editingLive || ! $switch->pending($tenant) => null,
            ! $this->storeRead => 'Your store can’t be reached right now, so your new layout is published the next time you publish once it can.',
            $chosen === HomeLayoutMode::PerCategory => sprintf(
                'Shoppers see your tabs once every one is published: %d of %d done.',
                $switch->publishedTabs($tenant, $this->categories),
                count($this->categories),
            ),
            default => null,
        };

        if (! $published && ! $layoutPublished) {
            Notification::make()
                ->info()
                ->title('Nothing to publish')
                ->body($waiting ?? 'Shoppers already see this version.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title($layoutPublished ? 'Home screen published' : ($this->showsTabs() ? $this->activeTabTitle().' published' : 'Home screen published'))
            ->body(match (true) {
                $layoutPublished => 'Shoppers now see '.$chosen->label().', within a few minutes.',
                $waiting !== null => $waiting,
                default => 'Shoppers see the changes within a few minutes.',
            })
            ->send();
    }

    /**
     * Throws away the open tab's draft and reloads the published version. A tab that was never
     * published goes back to "not set up".
     */
    public function discardDraft(): void
    {
        $tab = $this->openTab();

        if (! $tab?->hasDraft()) {
            return;
        }

        $removed = app(HomeTabPublisher::class)->discard($tab);

        $this->openActiveTab();

        Notification::make()
            ->success()
            ->title('Draft discarded')
            ->body($removed
                ? 'This was never published, so it’s back to not started.'
                : 'The editor shows what shoppers see again.')
            ->send();
    }

    /**
     * The open tab's row, always looked up within the signed-in client's own tabs.
     */
    protected function openTab(): ?HomeTab
    {
        return $this->selectedTabId
            ? HomeTab::where('tenant_id', $this->resolveTenant()->id)->find($this->selectedTabId)
            : null;
    }

    /**
     * Validates the editor and stores it as the open tab's draft. The default tab gets its own
     * row on its first save, hidden from shoppers until it is published (until then the app
     * keeps showing the client's earlier home screen).
     *
     * @return HomeTab|null null when there is no tab to save to
     */
    protected function saveDraft(): ?HomeTab
    {
        $tenant = $this->resolveTenant();
        $theme = $this->theme();

        if (! $theme || ($this->activeTab !== null && ! $this->selectedTabId)) {
            return null;
        }

        $state = $this->form->getState();

        $homeTab = $this->openTab();

        if ($this->selectedTabId && ! $homeTab) {
            return null;
        }

        $sections = $this->toSections($state['sections'] ?? []);

        $errors = app(SectionValidator::class)->validate($sections, $theme, $tenant);

        if ($errors !== []) {
            throw ValidationException::withMessages($this->fieldErrors($errors));
        }

        $homeTab ??= HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'inactive',
            'sections' => [],
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => null,
        ]);

        try {
            // The tab follows its category as the store has it now (renamed or recreated collections).
            if ($this->activeTab !== null && ($category = $this->category($this->activeTab)) !== null) {
                $homeTab->followCategory($category);
            }

            app(HomeTabPublisher::class)->saveDraft($homeTab, $sections, $theme);
        } catch (InvalidSectionsException $exception) {
            throw ValidationException::withMessages($this->fieldErrors($exception->errors));
        }

        $this->selectedTabId = $homeTab->id;
        $this->sectionsLeftOut = [];

        return $homeTab;
    }

    /**
     * Sends the editor's sections (the draft, including unsaved edits) to the phone preview.
     */
    public function refreshPreview(): void
    {
        $this->previewSections = $this->toSections($this->previewState($this->data['sections'] ?? []));

        $this->dispatch(HomeScreenPreview::EVENT, sections: $this->previewSections, tabs: $this->previewTabs());
    }

    /**
     * Card 8.8: the tabs the phone draws under the Home header: the top-level categories with the open one
     * selected, for a Home screen per top-level category; none for one Home.
     *
     * @return array{titles: list<string>, selected: int}
     */
    public function previewTabs(): array
    {
        if (! $this->showsTabs()) {
            return ['titles' => [], 'selected' => 0];
        }

        $selected = array_search($this->activeTab, $this->categoryHandles(), true);

        return ['titles' => array_column($this->categories, 'title'), 'selected' => $selected === false ? 0 : $selected];
    }

    public function updated(string $name): void
    {
        if (str_starts_with($name, 'data.sections')) {
            $this->refreshPreview();
        }
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->operation('edit')
            ->model($this->resolveTenant())
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        $tenant = $this->resolveTenant();
        $theme = $this->theme();

        return $schema->schema([
            // Card 8.8: the sections as compact rows (icon, name, one-line summary, visibility eye, drag
            // handle); a row opens its fields in place. Sections are added from the gallery (addSection).
            Forms\Components\Builder::make('sections')
                ->label('Sections')
                ->hiddenLabel()
                ->blocks($theme ? (new HomeSectionBlocks($theme, $tenant))->blocks() : [])
                ->blockIcons()
                ->addable(false)
                ->reorderableWithDragAndDrop()
                ->reorderableWithButtons(false)
                ->cloneable(false)
                ->collapsible()
                ->collapsed()
                ->blockNumbers(false)
                ->extraItemActions([$this->moveSectionAction('up'), $this->moveSectionAction('down'), $this->toggleSectionVisibleAction()])
                ->extraAttributes(['class' => 'yc-section-list'])
                ->live()
                ->afterStateUpdated(fn () => $this->refreshPreview())
                ->collapseAllAction(fn (Action $action) => $action->hidden())
                ->expandAllAction(fn (Action $action) => $action->hidden())
                ->columnSpanFull(),
        ]);
    }

    /**
     * Card 8.8 QA: "Move up" / "Move down" in a section's row, next to the eye, so the order can be changed
     * without dragging (keyboard and screen readers). Hidden on the first and last row.
     */
    protected function moveSectionAction(string $direction): Action
    {
        $up = $direction === 'up';
        $position = function (array $arguments, Forms\Components\Builder $component): array {
            $keys = array_keys($component->getRawState() ?? []);

            return [$keys, array_search($arguments['item'] ?? null, $keys, true)];
        };

        return Action::make($up ? 'moveSectionUp' : 'moveSectionDown')
            ->label($up ? 'Move up' : 'Move down')
            ->icon($up ? 'heroicon-m-arrow-up' : 'heroicon-m-arrow-down')
            ->iconButton()
            ->color('gray')
            ->extraAttributes(['data-section-move' => $direction])
            ->visible(function (array $arguments, Forms\Components\Builder $component) use ($position, $up): bool {
                [$keys, $at] = $position($arguments, $component);

                return $at !== false && ($up ? $at > 0 : $at < count($keys) - 1);
            })
            ->action(function (array $arguments, Forms\Components\Builder $component) use ($position, $up): void {
                [$keys, $at] = $position($arguments, $component);
                $to = $up ? $at - 1 : $at + 1;

                if ($at === false || ! isset($keys[$to])) {
                    return;
                }

                [$keys[$at], $keys[$to]] = [$keys[$to], $keys[$at]];
                $items = $component->getRawState();
                $component->rawState(array_merge(array_flip($keys), $items));
                $component->callAfterStateUpdated();
            });
    }

    /** The eye in a section's row: hides it from shoppers (kept in the list) or shows it again. */
    protected function toggleSectionVisibleAction(): Action
    {
        $visible = fn (array $arguments, Forms\Components\Builder $component): bool => ($component->getRawState()[$arguments['item'] ?? '']['data']['visible'] ?? true) !== false;

        return Action::make('toggleVisible')
            ->label(fn (array $arguments, Forms\Components\Builder $component): string => $visible($arguments, $component) ? 'Hide from shoppers' : 'Show to shoppers')
            ->icon(fn (array $arguments, Forms\Components\Builder $component): string => $visible($arguments, $component) ? 'heroicon-o-eye' : 'heroicon-o-eye-slash')
            ->iconButton()
            ->color('gray')
            ->extraAttributes(['data-section-eye' => ''])
            ->action(function (array $arguments, Forms\Components\Builder $component) use ($visible): void {
                $items = $component->getRawState();
                $key = $arguments['item'] ?? null;

                if (! is_string($key) || ! isset($items[$key])) {
                    return;
                }

                $items[$key]['data']['visible'] = ! $visible($arguments, $component);
                $component->rawState($items);
                $component->callAfterStateUpdated();
            });
    }

    /**
     * Card 8.8: "Add section" opens a gallery of the section types the client's theme allows, grouped, each
     * with a small picture; picking one adds it at the end of the list, open, and the phone scrolls to it.
     */
    public function addSectionAction(): Action
    {
        return Action::make('addSection')
            ->modalHeading('Add a section')
            ->modalDescription('It goes at the end of the list; drag it where you want it.')
            ->modalWidth('4xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn () => view('filament.pages.home-screen.section-gallery', ['groups' => $this->sectionGallery()]))
            ->action(fn (array $arguments) => $this->addSection(is_string($arguments['type'] ?? null) ? $arguments['type'] : ''));
    }

    /**
     * The gallery: the theme's section types in groups, each marked when the Home already has as many as
     * the theme allows.
     *
     * @return list<array{label: string, types: list<array{type: string, name: string, text: string, available: bool}>}>
     */
    public function sectionGallery(): array
    {
        $builder = $this->sectionsBuilder();
        $allowed = array_map(fn ($block) => $block->getName(), $builder?->getBlocks() ?? []);
        $available = $this->addableTypes();
        $groups = [];

        foreach (HomeSectionBlocks::GALLERY as $label => $types) {
            $items = [];

            foreach ($types as $type => $text) {
                if (in_array($type, $allowed, true)) {
                    $items[] = ['type' => $type, 'name' => SectionValidator::typeLabel($type), 'text' => $text, 'available' => in_array($type, $available, true)];
                }
            }

            if ($items !== []) {
                $groups[] = ['label' => $label, 'types' => $items];
            }
        }

        return $groups;
    }

    /** @return list<string> section types that can be added now: allowed by the theme and under its cap */
    protected function addableTypes(): array
    {
        return array_values(array_map(fn ($block) => $block->getName(), $this->sectionsBuilder()?->getBlockPickerBlocks() ?? []));
    }

    /**
     * Adds a section of this type at the end of the open Home or tab (starting a tab that isn't started),
     * open in place. Only types the theme allows and has room for.
     */
    public function addSection(string $type): void
    {
        // Checked first, so a refused type never starts a tab (card 8.8 QA).
        if ($this->sectionsBuilder() === null || ! in_array($type, $this->addableTypes(), true)) {
            Notification::make()->danger()->title('Couldn’t add that section')
                ->body('Your app’s design doesn’t include it, or your Home already has as many as it allows.')->send();

            return;
        }

        if ($this->activeTab !== null && $this->selectedTabId === null) {
            $this->startEmpty();
        }

        $builder = $this->sectionsBuilder();
        $key = $builder->generateUuid();
        $items = $builder->getRawState() ?? [];
        $items[$key] = ['type' => $type, 'data' => []];

        $builder->rawState($items);
        $builder->getChildSchema($key)->fill();
        // The new section renders open; the others keep their state in the browser.
        $builder->collapsed(false, shouldMakeComponentCollapsible: false);
        $builder->callAfterStateUpdated();

        $this->dispatch('yc-section-added', key: $key);
    }

    /** "Start from template" in the empty state: the client's template for the Home, or drawn for the open category. */
    public function startFromTemplate(): void
    {
        $tenant = $this->resolveTenant();
        $starter = app(StarterHome::class);
        $category = $this->activeTab === null ? null : $this->category($this->activeTab);
        $sections = $category !== null ? $starter->forCategory($tenant, $category) : $starter->templateFor($tenant)?->startingSections($tenant);

        if ($sections === null || $sections === []) {
            $this->notifyFailure('There is no template for your industry yet.');

            return;
        }

        $this->fillActiveTab($sections);

        Notification::make()->success()->title('Template applied')
            ->body("{$this->activeTabTitle()} now starts from your template, as a draft. Shoppers see it once you publish.")
            ->send();
    }

    protected function sectionsBuilder(): ?Forms\Components\Builder
    {
        return collect($this->form->getFlatFields(withHidden: true))->first(fn ($field) => $field instanceof Forms\Components\Builder);
    }

    /**
     * What the list area shows under the sections: the empty state (no sections yet) or the Add section
     * button.
     *
     * @return array<string, mixed>
     */
    protected function emptyStateData(): array
    {
        $tenant = $this->resolveTenant();
        $template = app(StarterHome::class)->templateFor($tenant);
        $tabs = $this->tabsViewData();

        return [
            'empty' => ($this->data['sections'] ?? []) === [] || ! $this->editorShown(),
            'title' => $this->activeTab === null ? 'your Home screen' : 'the '.$this->activeTabTitle().' Home screen',
            'template' => $template?->name,
            'canAdd' => $this->addableTypes() !== [] || ! $this->editorShown(),
            'copySources' => $tabs['copySources'],
            'presets' => $tabs['presets'],
            'notStarted' => ! $this->editorShown(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                // A category whose tab is not started: the tab bar and its setup panel, no editor.
                ViewComponent::make('filament.pages.home-screen.tabs')
                    ->key('home-tabs-alone')
                    ->visible(fn (): bool => ! $this->editorShown())
                    ->viewData(fn (): array => [...$this->tabsViewData(), 'emptyState' => $this->emptyStateData()]),

                // Card 8.5: the shared editor layout, the section list on the left and the phone on the right.
                EditorLayout::make(
                    form: [
                        // Card 8.5: the tabs sit in the form column, so the phone starts level with the title.
                        ViewComponent::make('filament.pages.home-screen.tabs')
                            ->key('home-tabs')
                            ->viewData(fn (): array => $this->tabsViewData()),
                        ViewComponent::make('filament.pages.home-screen.editor-intro')
                            ->viewData(fn (): array => [
                                'languagesNote' => ClientLanguages::editorNote($this->resolveTenant()),
                                'leftOut' => $this->sectionsLeftOut,
                                'draft' => $this->draftStatus(),
                                'name' => $this->showsTabs() ? 'this tab' : 'your Home screen',
                            ]),
                        $this->getFormContentComponent(),
                        // Card 8.8: the empty state, or Add section under the list.
                        ViewComponent::make('filament.pages.home-screen.section-adder')
                            ->key('home-section-adder')
                            ->viewData(fn (): array => $this->emptyStateData()),
                    ],
                    preview: [
                        LivewireComponent::make(HomeScreenPreview::class)
                            ->key('home-screen-preview')
                            ->data(fn (): array => ['sections' => $this->previewSections, 'tabs' => $this->previewTabs()]),
                    ],
                )
                    ->visible(fn (): bool => $this->editorShown()),
            ]);
    }

    /** The editor shows for the Home and for a category tab that is started. */
    private function editorShown(): bool
    {
        return $this->activeTab === null || $this->selectedTabId !== null;
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            // Card 8.5: Save and Publish stay at the top of the form while it scrolls.
            ->header([
                SchemaActions::make($this->getFormActions())
                    ->key('form-actions')
                    ->extraAttributes(['class' => 'yc-editor-bar']),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            EditorLayout::previewAction(),
            Action::make('publish')
                ->label('Publish')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                // Straight to the Livewire method, so field errors land on the editor like Save.
                ->alpineClickHandler('$wire.publish()'),
            Action::make('discardDraft')
                ->label('Discard draft')
                ->color('gray')
                ->link()
                ->visible(fn (): bool => (bool) $this->openTab()?->hasDraft())
                ->requiresConfirmation()
                ->modalHeading('Discard your unpublished changes?')
                ->modalDescription(fn (): string => $this->openTab()?->isPublished() === false
                    ? 'This was never published, so discarding removes it. You can start it again.'
                    : 'The editor goes back to what shoppers see now. This can’t be undone.')
                ->modalSubmitActionLabel('Discard draft')
                ->action(fn () => $this->discardDraft()),
        ];
    }

    protected function getSaveFormAction(): Action
    {
        return Action::make('save')
            ->label('Save draft')
            ->color('gray')
            ->submit('save')
            ->keyBindings(['mod+s']);
    }

    /**
     * Draft state of the open tab for the line above the editor.
     *
     * @return array{state: string, saved: ?string, published: ?string}
     */
    protected function draftStatus(): array
    {
        $tab = $this->openTab();

        return [
            'state' => match (true) {
                $tab === null => 'none',
                ! $tab->isPublished() => 'never_published',
                $tab->hasDraft() => 'draft',
                default => 'published',
            },
            'saved' => $tab?->draft_updated_at?->diffForHumans(),
            'published' => $tab?->published_at?->diffForHumans(),
        ];
    }
}
