<?php

namespace App\Filament\Pages;

use App\Filament\Forms\Components\SectionImageUpload;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Concerns\ManagesHomeTabs;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\HomeSectionBlocks;
use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\GridSourceResolver;
use App\Services\Home\HomeTabPublisher;
use App\Services\Home\InvalidSectionsException;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Home\SectionValidator;
use App\Support\ClientTime;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * One page for the client's home screen: a tab bar (default tab + one per top
 * category) and the section editor with a live preview for the open tab.
 *
 * Saving stores a draft (home_tabs.draft_sections); shoppers keep seeing the published
 * sections until the client publishes (HomeTabPublisher).
 */
class HomeScreen extends Page
{
    use ManagesHomeTabs;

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

        if (is_string($tab) && $tab !== '' && $this->category($tab) !== null) {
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
            return $homeTab->editorSections() ?? array_values(app(LegacyBlockConverter::class)->convert($homeTab->layout_data ?? [], [
                'tenant_id' => $tenant->id,
                'home_tab_id' => $homeTab->id,
            ]));
        }

        // The default tab falls back to the pre-tabs tenants.home_layout; a category tab that
        // is not set up yet has no sections (the setup panel is shown instead of the editor).
        return $this->activeTab === null
            ? app(LegacyBlockConverter::class)->convert($tenant->home_layout ?? [], ['tenant_id' => $tenant->id])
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
        $items = [];
        $leftOut = [];

        foreach ($this->storedSections($homeTab) as $section) {
            if (! in_array($section['type'] ?? null, $allowed, true)) {
                $leftOut[] = SectionValidator::typeLabel((string) ($section['type'] ?? 'unknown'));

                continue;
            }

            $props = $section['props'] ?? [];

            if (in_array($section['type'], GridSourceResolver::GRID_TYPES, true)) {
                $props['source'] ??= ['type' => 'manual'];
            }

            $items[] = [
                'type' => $section['type'],
                'data' => [
                    'id' => $section['id'] ?? HomeSectionBlocks::newId(),
                    'visible' => ($section['visible'] ?? true) === true,
                    'schedule' => [
                        'starts_at' => $section['schedule']['starts_at'] ?? null,
                        'ends_at' => $section['schedule']['ends_at'] ?? null,
                    ],
                    'props' => $props,
                ],
            ];
        }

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
                : 'This tab is the same as what shoppers see.')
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

        try {
            $published = app(HomeTabPublisher::class)->publish($tab, $this->theme());
        } catch (InvalidSectionsException $exception) {
            throw ValidationException::withMessages($this->fieldErrors($exception->errors));
        }

        if (! $published) {
            Notification::make()
                ->info()
                ->title('Nothing to publish')
                ->body('Shoppers already see this version of the tab.')
                ->send();

            return;
        }

        $this->sectionsLeftOut = [];

        Notification::make()
            ->success()
            ->title('Home screen published')
            ->body('Shoppers see the changes within a few minutes.')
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
                ? 'This tab was never published, so it’s no longer set up.'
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

        $errors = app(SectionValidator::class)->validate($sections, $theme);

        if ($errors !== []) {
            throw ValidationException::withMessages($this->fieldErrors($errors));
        }

        $homeTab ??= HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'inactive',
            'layout_data' => [],
            'sections' => [],
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => null,
        ]);

        try {
            app(HomeTabPublisher::class)->saveDraft($homeTab, $sections, $theme);
        } catch (InvalidSectionsException $exception) {
            throw ValidationException::withMessages($this->fieldErrors($exception->errors));
        }

        $this->selectedTabId = $homeTab->id;
        $this->sectionsLeftOut = [];

        return $homeTab;
    }

    /**
     * Builder state to section envelopes: dehydrated state when saving, raw state for the preview.
     * Times arrive as UTC strings (dehydrated) or as the client typed them in their time zone
     * (raw); both end up as the contract's UTC strings.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<array<string, mixed>>
     */
    protected function toSections(array $items): array
    {
        $timezone = $this->resolveTenant()->timezoneName();
        $sections = [];

        foreach (array_values($items) as $item) {
            $data = is_array($item['data'] ?? null) ? $item['data'] : [];
            $id = is_string($data['id'] ?? null) && $data['id'] !== '' ? $data['id'] : HomeSectionBlocks::newId();

            $section = [
                'id' => $id,
                'type' => $item['type'] ?? null,
                'version' => LegacyBlockConverter::SECTION_VERSION,
                'visible' => (bool) ($data['visible'] ?? true),
            ];

            $schedule = is_array($data['schedule'] ?? null) ? $data['schedule'] : [];
            $schedule = [
                'starts_at' => ClientTime::toUtc($schedule['starts_at'] ?? null, $timezone),
                'ends_at' => ClientTime::toUtc($schedule['ends_at'] ?? null, $timezone),
            ];

            // No start and no end: always shown, so no schedule at all (as sections had before).
            if ($schedule['starts_at'] !== null || $schedule['ends_at'] !== null) {
                $section['schedule'] = $schedule;
            }

            $section['props'] = $this->withoutEmpty(is_array($data['props'] ?? null) ? $data['props'] : []);

            if (array_key_exists('countdown_ends_at', $section['props'])) {
                $section['props']['countdown_ends_at'] = ClientTime::toUtc($section['props']['countdown_ends_at'], $timezone);
                $section['props'] = $this->withoutEmpty($section['props']);
            }

            // Grids filled only from the store have no items of their own (the list is hidden).
            if (in_array($section['type'], GridSourceResolver::GRID_TYPES, true)) {
                $section['props']['items'] ??= [];
            }

            $sections[] = $section;
        }

        return $sections;
    }

    /**
     * Drops optional props left empty (null), at the top level and in list items (slides,
     * items, messages, banner grid rows and their banners), at any depth.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function withoutEmpty(array $props): array
    {
        foreach ($props as $key => $value) {
            if ($value === null) {
                unset($props[$key]);
            } elseif (self::isListOfObjects($value)) {
                $props[$key] = array_map(fn ($item) => is_array($item) ? $this->withoutEmpty($item) : $item, $value);
            }
        }

        return $props;
    }

    private static function isListOfObjects(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && $value !== [] && is_array($value[0]) && ! array_is_list($value[0]);
    }

    /**
     * Maps section errors to the editor fields they belong to, so they show next to the input.
     *
     * @param  list<array{section: int, path: list<string|int>, message: string}>  $errors
     * @return array<string, string>
     */
    private function fieldErrors(array $errors): array
    {
        $fields = collect($this->form->getFlatFields(withHidden: false))
            ->map(fn ($field) => $field->getStatePath())
            ->flip();

        $itemKeys = array_keys($this->data['sections'] ?? []);
        $messages = [];

        foreach ($errors as $error) {
            if ($error['section'] < 0) {
                $messages['data.sections'] ??= $error['message'];

                continue;
            }

            $itemKey = $itemKeys[$error['section']] ?? null;
            $type = $this->data['sections'][$itemKey]['type'] ?? '';
            $base = "data.sections.{$itemKey}.data";
            $raw = $this->data['sections'][$itemKey]['data'] ?? [];
            $path = $base;

            foreach ($error['path'] as $segment) {
                if (is_int($segment)) {
                    // Repeater items are keyed by uuid in the form; schema paths use positions.
                    $segment = array_keys(is_array($raw) ? $raw : [])[$segment] ?? $segment;
                }

                $raw = is_array($raw) ? ($raw[$segment] ?? null) : null;
                $path .= ".{$segment}";
            }

            $target = collect([$path, "{$path}.en", "{$path}.url", "{$path}.value", "{$path}.type"])
                ->first(fn (string $candidate) => $fields->has($candidate));

            if ($target === null || $itemKey === null) {
                $position = $error['section'] + 1;
                $target = 'data.sections';
                $error['message'] = "Section {$position} (".SectionValidator::typeLabel((string) $type)."): {$error['message']}";
            }

            $messages[$target] ??= $error['message'];
        }

        return $messages;
    }

    /**
     * Sends the editor's sections (the draft, including unsaved edits) to the phone preview.
     */
    public function refreshPreview(): void
    {
        $this->previewSections = $this->toSections($this->previewState($this->data['sections'] ?? []));

        $this->dispatch(HomeScreenPreview::EVENT, sections: $this->previewSections);
    }

    public function updated(string $name): void
    {
        if (str_starts_with($name, 'data.sections')) {
            $this->refreshPreview();
        }
    }

    /**
     * Raw form state made preview-ready: uploads become URLs, keyed lists become lists.
     */
    private function previewState(mixed $state, ?string $key = null): mixed
    {
        if ($state instanceof TemporaryUploadedFile) {
            try {
                return $state->temporaryUrl();
            } catch (\Throwable) {
                return null;
            }
        }

        if (! is_array($state)) {
            return $key === 'url' && is_string($state) && $state !== '' ? SectionImageUpload::absoluteUrl($state) : $state;
        }

        if ($key === 'url') {
            // FileUpload state: [uuid => file]
            return $this->previewState(reset($state) ?: null, 'url');
        }

        $mapped = [];

        foreach ($state as $childKey => $value) {
            $mapped[$childKey] = $this->previewState($value, is_string($childKey) ? $childKey : null);
        }

        $isUuidKeyed = $mapped !== [] && collect(array_keys($mapped))->every(fn ($k) => is_string($k) && Str::isUuid($k));

        return $isUuidKeyed ? array_values($mapped) : $mapped;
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
            Forms\Components\Builder::make('sections')
                ->label('Sections')
                ->hiddenLabel()
                ->blocks($theme ? (new HomeSectionBlocks($theme, $tenant))->blocks() : [])
                ->addActionLabel('Add section')
                ->blockPickerColumns(2)
                ->reorderableWithDragAndDrop()
                ->reorderableWithButtons()
                ->cloneable(false)
                ->collapsible()
                ->blockNumbers(false)
                ->live()
                ->afterStateUpdated(fn () => $this->refreshPreview())
                ->collapseAllAction(
                    fn (Action $action) => $action
                        ->label('')
                        ->icon('heroicon-o-chevron-up')
                        ->tooltip('Collapse all sections')
                )
                ->expandAllAction(
                    fn (Action $action) => $action
                        ->label('')
                        ->icon('heroicon-o-chevron-down')
                        ->tooltip('Expand all sections')
                )
                ->columnSpanFull(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                ViewComponent::make('filament.pages.home-screen.tabs')
                    ->viewData(fn (): array => $this->tabsViewData()),

                ViewComponent::make('filament.pages.home-screen.editor-intro')
                    ->visible(fn (): bool => $this->activeTab === null || $this->selectedTabId !== null)
                    ->viewData(fn (): array => [
                        'themeName' => $this->theme()?->name,
                        'leftOut' => $this->sectionsLeftOut,
                        'draft' => $this->draftStatus(),
                    ]),

                // Two-column layout: builder on left, preview on right
                Grid::make(2)
                    ->visible(fn (): bool => $this->activeTab === null || $this->selectedTabId !== null)
                    ->schema([
                        // Left column: Form builder
                        $this->getFormContentComponent(),

                        // Right column: Live preview with sticky positioning to stay on screen during scroll
                        LivewireComponent::make(HomeScreenPreview::class)
                            ->key('home-screen-preview')
                            ->data(fn (): array => ['sections' => $this->previewSections])
                            ->extraAttributes(['class' => 'yc-home-preview']),
                    ])
                    ->columns(2),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                SchemaActions::make($this->getFormActions())
                    ->key('form-actions'),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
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
                    ? 'This tab was never published, so discarding removes it. You can set it up again.'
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
