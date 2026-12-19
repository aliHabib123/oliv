<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Filament\Forms\Components\BenefitIconPicker;
use App\Filament\Forms\Components\CountryPicker;
use App\Filament\Forms\Components\LanguagePictures;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Forms\Components\SectionImageUpload;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Concerns\EditsInLanguages;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\Components\EditorLayout;
use App\Livewire\WelcomeScreensPreview;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\EditingLanguage;
use App\Services\Welcome\InvalidWelcomeScreensException;
use App\Services\Welcome\WelcomeEditor;
use App\Services\Welcome\WelcomePublisher;
use App\Services\Welcome\WelcomeScreens as WelcomeDocument;
use App\Support\LocalizedText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Welcome screens (card 3.2): the first-launch screens of the client's app, edited as the
 * welcome/v1 document (contracts/welcome/v1) that GET /v1/welcome serves.
 *
 * The client picks one of three presets (single screen, three slides, benefits list) and
 * fills in its content; layout, colors and fonts come from their theme. Saving stores a draft
 * (tenants.welcome_screens_draft); shoppers keep seeing the published version until the
 * client publishes (WelcomePublisher), like the Home screen.
 *
 * Form state follows the document: data.enabled and data.screens.{n}.{image, title, text,
 * button_label, items}. Only the open preset's fields are on the form.
 */
class WelcomeScreens extends Page implements EditsOneLanguageAtATime
{
    use EditsInLanguages;
    use RemembersMissingUploads;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::STOREFRONT;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Welcome screens';

    protected static ?string $title = 'Welcome screens';

    protected static ?string $slug = 'welcome-screens';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    /** The preset being edited; null until the client picks one. Changed only by choosePreset(). */
    #[Locked]
    public ?string $preset = null;

    /**
     * The editor as a welcome/v1 document (with unsaved edits and temporary upload URLs),
     * for the phone preview.
     *
     * @var array<string, mixed>
     */
    public array $previewWelcome = [];

    protected ?Tenant $tenant = null;

    /**
     * Browser side of "the phone follows the slide": the slide panel the event happened in tells the preview
     * which slide to show (its data-welcome-slide position).
     */
    private const FOLLOW_SLIDE = "const marker = \$event.target.closest('.fi-fo-repeater-item')?.querySelector('[data-welcome-slide]'); if (marker) { window.Livewire.dispatch('".WelcomeScreensPreview::SLIDE_EVENT."', { slide: Number(marker.dataset.welcomeSlide) }) }";

    /** Slide order before a drag (reorderAction), to tell which slide moved. */
    private array $slideOrder = [];

    /** Client sidebar only; staff are sent to Clients. */
    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    public static function canAccess(): bool
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        return $user !== null && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public function mount(): void
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            abort(403);
        }

        // Staff edit no client's content here: they pick a client in Clients.
        if ($user->hasRole('super_admin')) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->loadEditor();
    }

    protected function resolveTenant(): Tenant
    {
        if ($this->tenant instanceof Tenant) {
            return $this->tenant;
        }

        $tenantId = auth()->user()?->tenant_id;

        abort_unless($tenantId, 403, 'Your account isn’t linked to a client.');

        return $this->tenant = Tenant::query()->findOrFail($tenantId);
    }

    protected function publisher(): WelcomePublisher
    {
        return app(WelcomePublisher::class);
    }

    /**
     * Opens the draft, else what shoppers see, else the preset picker alone.
     */
    protected function loadEditor(): void
    {
        $document = $this->publisher()->editorDocument($this->resolveTenant());

        $this->preset = $document['preset'];
        $this->cacheSchema('form');

        $this->form->fill([
            'enabled' => $this->preset === null ? true : ($document['enabled'] ?? false) === true,
            'screens' => WelcomeEditor::toEditor($document, $this->resolveTenant()),
            'countries' => $document['countries'] ?? [],
        ]);

        $this->refreshPreview();
    }

    /**
     * Picks a preset. Switching between presets moves the content that fits; when something
     * would be lost the client confirms first (switchPreset action).
     */
    public function choosePreset(string $preset): void
    {
        if (! in_array($preset, WelcomeDocument::PRESETS, true) || $preset === $this->preset) {
            return;
        }

        $switch = WelcomeEditor::switchPreset($this->preset, $preset, array_values($this->data['screens'] ?? []), $this->resolveTenant());

        if ($switch['dropped'] !== []) {
            $this->mountAction('switchPreset', ['preset' => $preset]);

            return;
        }

        $this->applyPreset($preset, $switch['screens']);
    }

    public function switchPresetAction(): Action
    {
        return Action::make('switchPreset')
            ->requiresConfirmation()
            ->icon('heroicon-o-arrows-right-left')
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (array $arguments): string => 'Switch to '.(WelcomeEditor::PRESET_LABELS[$arguments['preset'] ?? ''] ?? 'this layout').'?')
            ->modalDescription(null)
            ->modalContent(fn (array $arguments) => view('filament.pages.welcome-screens.switch-confirm', [
                'dropped' => in_array($arguments['preset'] ?? null, WelcomeDocument::PRESETS, true)
                    ? WelcomeEditor::switchPreset($this->preset, $arguments['preset'], array_values($this->data['screens'] ?? []), $this->resolveTenant())['dropped']
                    : [],
            ]))
            ->modalSubmitActionLabel('Switch layout')
            ->action(function (array $arguments): void {
                $preset = $arguments['preset'] ?? null;

                if (! in_array($preset, WelcomeDocument::PRESETS, true) || $preset === $this->preset) {
                    return;
                }

                $this->applyPreset($preset, WelcomeEditor::switchPreset($this->preset, $preset, array_values($this->data['screens'] ?? []), $this->resolveTenant())['screens']);
            });
    }

    /**
     * @param  list<array<string, mixed>>  $screens  editor screens for the preset
     */
    protected function applyPreset(string $preset, array $screens): void
    {
        $this->preset = $preset;
        $screens = array_map($this->rawScreen(...), $screens);
        // Three slides are a reorderable list (card 8.9): items keyed like a repeater's, so a move keeps each slide's fields.
        $this->data['screens'] = $preset === 'carousel'
            ? array_combine(array_map(fn () => (string) Str::uuid(), $screens), $screens)
            : $screens;
        $this->data['enabled'] ??= true;
        $this->resetErrorBag();

        // The form shows only the open preset's fields.
        $this->cacheSchema('form');

        $this->refreshPreview();
    }

    /**
     * An editor screen as raw form state: empty images and texts in the shape their fields keep.
     *
     * @param  array<string, mixed>  $screen
     * @return array<string, mixed>
     */
    private function rawScreen(array $screen): array
    {
        $blank = array_fill_keys(ClientLanguages::codesOf($this->resolveTenant()), null);

        foreach ($screen as $key => $value) {
            if ($key === 'image' && ! is_array($value)) {
                $screen[$key] = ['url' => []];
            } elseif (in_array($key, ['title', 'text', 'button_label'], true) && ! is_array($value)) {
                $screen[$key] = $blank;
            } elseif ($key === 'items' && is_array($value)) {
                $screen[$key] = array_map(fn (array $item): array => [
                    'icon' => $item['icon'] ?? WelcomeDocument::DEFAULT_ICON,
                    'title' => is_array($item['title'] ?? null) ? $item['title'] : $blank,
                    'text' => is_array($item['text'] ?? null) ? $item['text'] : $blank,
                ], $value);
            }
        }

        if (array_key_exists('image', $screen)) {
            $screen['image'] = self::rawImage($screen['image']);
        }

        // Card 9.4: pictures per language as upload state, with their switches on.
        foreach (is_array($screen[LanguagePictures::STATE] ?? null) ? $screen[LanguagePictures::STATE] : [] as $code => $picture) {
            $screen[LanguagePictures::STATE][$code] = self::rawImage($picture);
            $screen[LanguagePictures::switchName((string) $code)] = LanguagePictures::hasPicture($picture);
        }

        return $screen;
    }

    /**
     * An image as file-upload state ({url: [key => file]}), whether stored ({url: path}) or already upload state.
     */
    private static function rawImage(mixed $image): mixed
    {
        if (is_array($image) && ! is_array($image['url'] ?? null)) {
            $url = $image['url'] ?? null;
            $image['url'] = is_string($url) && $url !== '' ? [(string) Str::uuid() => $url] : [];
        }

        return $image;
    }

    /**
     * Saves the editor as the draft. Shoppers keep seeing the published version.
     */
    public function save(): void
    {
        if (! $this->saveDraft()) {
            return;
        }

        $tenant = $this->resolveTenant()->refresh();
        $hasDraft = $this->publisher()->hasDraft($tenant);

        Notification::make()
            ->success()
            ->title($hasDraft ? 'Draft saved' : 'No changes to publish')
            ->body($hasDraft
                ? 'Shoppers still see the published version. Publish when you’re ready.'
                : 'This is the same as what shoppers see.')
            ->send();
    }

    /**
     * Saves the editor as the draft, then publishes it: shoppers see it on the app's next start.
     */
    public function publish(): void
    {
        if (! $this->saveDraft()) {
            return;
        }

        $tenant = $this->resolveTenant()->refresh();

        try {
            $published = $this->publisher()->publish($tenant);
        } catch (InvalidWelcomeScreensException $exception) {
            throw ValidationException::withMessages($this->fieldErrors($exception->errors));
        }

        if (! $published) {
            Notification::make()
                ->info()
                ->title('Nothing to publish')
                ->body('Shoppers already see this version.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Welcome screens published')
            ->body('Shoppers see them the next time they open the app for the first time.')
            ->send();
    }

    /**
     * Throws the draft away and reloads what shoppers see.
     */
    public function discardDraft(): void
    {
        if (! $this->publisher()->discard($this->resolveTenant())) {
            return;
        }

        $this->loadEditor();

        Notification::make()
            ->success()
            ->title('Draft discarded')
            ->body('The editor shows what shoppers see again.')
            ->send();
    }

    /**
     * Validates the form, builds the welcome/v1 document and stores it as the draft.
     */
    protected function saveDraft(): bool
    {
        if ($this->preset === null) {
            Notification::make()->warning()->title('Choose a layout first')->send();

            return false;
        }

        $state = $this->form->getState();

        // Card 9.4 QA: a picture per language needs the screen's own picture (as in-app messages).
        if (($screens = WelcomeEditor::picturesWithoutImage($state['screens'] ?? [])) !== []) {
            throw ValidationException::withMessages(array_fill_keys(
                array_map(fn (int|string $key): string => "data.screens.{$key}.image.url", $screens),
                'Add this picture too: shoppers in your other languages see it.',
            ));
        }

        $document = WelcomeEditor::toDocument((bool) ($state['enabled'] ?? false), $this->preset, $state['screens'] ?? []);
        // Card 9.3: the countries the welcome screens are for (none: all).
        $document['countries'] = is_array($state['countries'] ?? null) ? $state['countries'] : [];

        try {
            $this->publisher()->saveDraft($this->resolveTenant(), $document);
        } catch (InvalidWelcomeScreensException $exception) {
            throw ValidationException::withMessages($this->fieldErrors($exception->errors));
        }

        return true;
    }

    /**
     * Maps schema errors to the fields they belong to, so they show next to the input.
     *
     * @param  list<array{path: list<string|int>, message: string}>  $errors
     * @return array<string, string>
     */
    protected function fieldErrors(array $errors): array
    {
        $fields = collect($this->form->getFlatFields(withHidden: false))
            ->map(fn ($field) => $field->getStatePath())
            ->flip();

        $messages = [];

        foreach ($errors as $error) {
            $path = 'data';
            $raw = $this->data ?? [];

            foreach ($error['path'] as $segment) {
                if (is_int($segment) && is_array($raw) && ! array_is_list($raw)) {
                    // Repeater items are keyed in the form; the document uses positions.
                    $segment = array_keys($raw)[$segment] ?? $segment;
                }

                $raw = is_array($raw) ? ($raw[$segment] ?? null) : null;
                $path .= ".{$segment}";
            }

            $target = collect([$path, "{$path}.".$this->resolveTenant()->defaultLanguage(), "{$path}.url"])
                ->first(fn (string $candidate) => $fields->has($candidate)) ?? 'data.screens';

            $messages[$target] ??= $error['message'];
        }

        return $messages;
    }

    /**
     * Sends the editor (with unsaved edits) to the phone preview.
     */
    public function refreshPreview(): void
    {
        $screens = array_map(
            fn ($screen) => is_array($screen) ? $this->previewScreen($screen) : [],
            array_values($this->data['screens'] ?? []),
        );

        $this->previewWelcome = [
            'version' => 1,
            'enabled' => (bool) ($this->data['enabled'] ?? false),
            'preset' => $this->preset,
            'screens' => $screens,
            'countries' => is_array($this->data['countries'] ?? null) ? array_values($this->data['countries']) : [],
        ];

        $this->dispatch(WelcomeScreensPreview::EVENT, welcome: $this->previewWelcome);
    }

    public function updated(string $name): void
    {
        if (str_starts_with($name, 'data.')) {
            $this->refreshPreview();
        }
    }

    /**
     * @param  array<string, mixed>  $screen
     * @return array<string, mixed>
     */
    private function previewScreen(array $screen): array
    {
        $pictures = [];

        foreach (is_array($screen[LanguagePictures::STATE] ?? null) ? $screen[LanguagePictures::STATE] : [] as $code => $picture) {
            if (($url = self::previewUrl(is_array($picture) ? ($picture['url'] ?? null) : null)) !== null) {
                $pictures[$code] = ['url' => $url, 'ratio' => WelcomeDocument::RATIO];
            }
        }

        $image = self::previewUrl($screen['image']['url'] ?? null);

        return [
            'image' => $image ? ['url' => $image, 'ratio' => WelcomeDocument::RATIO] : null,
            LanguagePictures::STATE => $pictures,
            'title' => $screen['title'] ?? null,
            'text' => $screen['text'] ?? null,
            'button_label' => $screen['button_label'] ?? null,
            'items' => array_values(array_filter(is_array($screen['items'] ?? null) ? $screen['items'] : [], 'is_array')),
        ];
    }

    /** An image's address for the phone: a new upload's temporary URL, else the stored value. */
    private static function previewUrl(mixed $image): ?string
    {
        $image = is_array($image) ? (reset($image) ?: null) : $image;

        if ($image instanceof TemporaryUploadedFile) {
            try {
                $image = $image->temporaryUrl();
            } catch (\Throwable) {
                $image = null;
            }
        } elseif (! is_string($image) || $image === '') {
            $image = null;
        }

        return $image;
    }

    protected function theme(): ?Theme
    {
        return $this->resolveTenant()->theme ?? Theme::default();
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
        return $schema->schema([
            Forms\Components\Toggle::make('enabled')
                ->label('Show welcome screens')
                ->helperText('Shoppers see them once, the first time they open your app. When this is off, the app opens straight on your home screen.')
                ->live(),

            // Card 9.3: shoppers in other countries skip the welcome screens.
            CountryPicker::make($this->resolveTenant())
                ->hidden(fn (): bool => $this->preset === null),

            ...match ($this->preset) {
                'single_hero' => [
                    $this->screenSection(0, 'Your welcome screen', [
                        $this->image()->required(),
                        ...$this->languagePictures(),
                        $this->text('title')->label('Title')->required()->maxLength(80),
                        $this->text('text')->label('Text')->multiline()->required()->maxLength(300),
                        $this->text('button_label')->label('Button label')->required()->maxLength(30),
                    ]),
                ],
                'carousel' => [$this->slides()],
                'benefits' => [
                    $this->screenSection(0, 'Your benefits screen', [
                        $this->image()->label('Image (optional)'),
                        ...$this->languagePictures(),
                        $this->text('title')->label('Title')->required()->maxLength(80),
                        $this->text('text')->label('Text')->multiline()->required()->maxLength(300),
                        Forms\Components\Repeater::make('items')
                            ->label('Benefits')
                            ->helperText('Between '.WelcomeEditor::MIN_BENEFITS.' and '.WelcomeEditor::MAX_BENEFITS.'. Pick the icon that fits each one.')
                            ->schema([
                                BenefitIconPicker::make('icon'),
                                $this->text('title')->label('Benefit')->required()->maxLength(60),
                                $this->text('text')->label('Details')->maxLength(120),
                            ])
                            ->minItems(WelcomeEditor::MIN_BENEFITS)
                            ->maxItems(WelcomeEditor::MAX_BENEFITS)
                            ->defaultItems(WelcomeEditor::MIN_BENEFITS)
                            ->addActionLabel('Add benefit')
                            ->reorderableWithButtons()
                            ->collapsible()
                            ->cloneable(false)
                            ->itemLabel(fn (array $state): Htmlable => new HtmlString(e(LocalizedText::pick($state['title'] ?? null, $this->resolveTenant()->defaultLanguage()) ?? '')
                                .EditingLanguage::missingDot($state, $this->editingLanguage(), $this->resolveTenant())))
                            ->required(),
                    ]),
                ],
                default => [],
            },
        ]);
    }

    /**
     * One screen (or slide) of the document: its fields live under data.screens.{index}.
     *
     * @param  list<Component>  $fields
     */
    private function screenSection(int $index, string $heading, array $fields): Section
    {
        // Working in this slide (focus, typing, picking a picture) shows it in the phone preview.
        $follow = "window.Livewire.dispatch('".WelcomeScreensPreview::SLIDE_EVENT."', { slide: {$index} })";

        return Section::make($heading)
            // data-yc-part: linked editing with the phone (card 8.5).
            ->extraAttributes(['x-on:focusin' => $follow, 'x-on:click' => $follow, 'data-welcome-slide' => $index, 'data-yc-part' => "slide-{$index}"])
            ->key("screen-{$index}")
            // Card 8.5: one slide open at a time, the first to start with.
            ->collapsible()
            ->collapsed($index > 0)
            ->statePath("screens.{$index}")
            ->schema($fields)
            ->live(debounce: 600)
            ->compact();
    }

    /**
     * Card 8.9: the three slides as panels in one list, in the order shoppers swipe through them. Each panel
     * holds one slide's fields; drag a panel by its handle or use Move up / Move down to change the order.
     * State: data.screens.{item key}.{image, title, text}, in slide order.
     */
    private function slides(): Forms\Components\Repeater
    {
        return Forms\Components\Repeater::make('screens')
            ->hiddenLabel()
            ->schema([
                Group::make([
                    $this->image()->required(),
                    ...$this->languagePictures(),
                    $this->text('title')->label('Title')->required()->maxLength(80),
                    $this->text('text')->label('Text')->multiline()->required()->maxLength(300),
                ])
                    // Linked editing (card 8.5) and the slide the phone shows (6.15), by the slide's place in the list.
                    ->extraAttributes(fn (Group $component): array => [
                        'data-welcome-slide' => $position = $this->slidePosition($component->getContainer()->getStatePath()),
                        'data-yc-part' => "slide-{$position}",
                    ])
                    ->live(debounce: 600),
            ])
            ->minItems(WelcomeEditor::SLIDES)
            ->maxItems(WelcomeEditor::SLIDES)
            ->addable(false)
            ->deletable(false)
            ->cloneable(false)
            ->reorderableWithDragAndDrop()
            ->reorderableWithButtons()
            ->collapsible()
            ->collapsed(EditorLayout::onlyFirstItemOpen())
            ->itemLabel(fn (string $key, array $state): Htmlable => new HtmlString(e($this->slideLabel($key, $state))
                .EditingLanguage::missingDot($state, $this->editingLanguage(), $this->resolveTenant())))
            ->collapseAllAction(fn (Action $action): Action => $action->hidden())
            ->expandAllAction(fn (Action $action): Action => $action->hidden())
            // Working in a slide (focus, a click on its panel) shows it on the phone.
            ->extraAttributes([
                'class' => 'yc-slide-list',
                'x-on:focusin' => self::FOLLOW_SLIDE,
                'x-on:click' => self::FOLLOW_SLIDE,
            ])
            // After a move the phone shows the slide that moved, at its new place.
            ->reorderAction(fn (Action $action): Action => $action
                ->before(function (Forms\Components\Repeater $component): void {
                    $this->slideOrder = array_keys($component->getRawState() ?? []);
                })
                ->after(fn (array $arguments) => $this->followMovedSlide($this->slideOrder, array_values(array_filter((array) ($arguments['items'] ?? []), 'is_string')))))
            ->moveUpAction(fn (Action $action): Action => $action->after(fn (array $arguments) => $this->followSlide($arguments['item'] ?? null)))
            ->moveDownAction(fn (Action $action): Action => $action->after(fn (array $arguments) => $this->followSlide($arguments['item'] ?? null)))
            ->afterStateUpdated(fn () => $this->refreshPreview());
    }

    /** 0-based place of a slide in the list, from its item's state path (data.screens.{key}). */
    private function slidePosition(?string $statePath): int
    {
        $position = array_search(Str::afterLast((string) $statePath, '.'), array_keys($this->data['screens'] ?? []), true);

        return $position === false ? 0 : $position;
    }

    /** "Slide 2 · Delivered in a day": the place and the title in the client's default language. */
    private function slideLabel(string $key, array $state): string
    {
        $title = LocalizedText::pick($state['title'] ?? null, $this->resolveTenant()->defaultLanguage());
        $label = 'Slide '.($this->slidePosition("data.screens.{$key}") + 1);

        return is_string($title) && trim($title) !== '' ? $label.' · '.Str::limit(trim($title), 40) : $label;
    }

    /** Shows a slide on the phone by its item key, at its place now. */
    public function followSlide(?string $key): void
    {
        $position = array_search($key, array_keys($this->data['screens'] ?? []), true);

        if ($position !== false) {
            $this->dispatch(WelcomeScreensPreview::SLIDE_EVENT, slide: $position);
        }
    }

    /**
     * After a drag: the slide that moved is the one whose removal leaves both orders the same (one slide
     * dragged); the phone shows it at its new place.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function followMovedSlide(array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }

        foreach ($after as $key) {
            if (array_values(array_diff($before, [$key])) === array_values(array_diff($after, [$key]))) {
                $this->followSlide($key);

                return;
            }
        }

        $this->followSlide($after[0] ?? null);
    }

    /** Text shoppers read, with an input per language of the client. */
    private function text(string $name): LocalizedTextInput
    {
        return LocalizedTextInput::make($name)->tenant(fn (): Tenant => $this->resolveTenant());
    }

    private function image(string $name = 'image'): SectionImageUpload
    {
        return SectionImageUpload::make($name, WelcomeDocument::RATIO)
            ->label('Image')
            ->baseDirectory('welcome-screens')
            ->tenantId($this->resolveTenant()->id)
            ->themeRatios($this->theme()?->image_ratios);
    }

    /**
     * Card 9.4: "Use a different picture for <language>" under a screen's image.
     *
     * @return list<Component>
     */
    private function languagePictures(): array
    {
        return LanguagePictures::make($this->resolveTenant(), fn (string $code): SectionImageUpload => $this->image($code));
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Card 8.5: the shared editor layout. Before a layout is picked, the phone says to choose one.
                EditorLayout::make(
                    form: [
                        ViewComponent::make('filament.pages.welcome-screens.intro')
                            ->viewData(fn (): array => [
                                'preset' => $this->preset,
                                'presets' => WelcomeEditor::PRESET_LABELS,
                                'languagesNote' => ClientLanguages::editorNote($this->resolveTenant()),
                                'draft' => $this->draftStatus(),
                            ]),
                        $this->getFormContentComponent()
                            ->visible(fn (): bool => $this->preset !== null),
                    ],
                    preview: [
                        LivewireComponent::make(WelcomeScreensPreview::class)
                            ->key('welcome-screens-preview')
                            ->data(fn (): array => ['welcome' => $this->previewWelcome]),
                    ],
                ),
            ]);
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
                // Card 9.4: "Editing: English | العربية | …", in the bar, so it stays in view.
                $this->editingLanguageSwitch(),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Save draft')
                ->color('gray')
                ->submit('save')
                ->keyBindings(['mod+s']),
            EditorLayout::previewAction(),
            Action::make('publish')
                ->label('Publish')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                // Straight to the Livewire method, so field errors land on the form like Save.
                ->alpineClickHandler('$wire.publish()'),
            Action::make('discardDraft')
                ->label('Discard draft')
                ->color('gray')
                ->link()
                ->visible(fn (): bool => $this->publisher()->hasDraft($this->resolveTenant()))
                ->requiresConfirmation()
                ->modalHeading('Discard your unpublished changes?')
                ->modalDescription(fn (): string => $this->publisher()->isPublished($this->resolveTenant())
                    ? 'The editor goes back to what shoppers see now. This can’t be undone.'
                    : 'Your welcome screens were never published, so the editor starts again from the layout choice.')
                ->modalSubmitActionLabel('Discard draft')
                ->action(fn () => $this->discardDraft()),
        ];
    }

    /**
     * @return array{state: string, saved: ?string, published: ?string}
     */
    protected function draftStatus(): array
    {
        $tenant = $this->resolveTenant();
        $publisher = $this->publisher();

        return [
            'state' => match (true) {
                $publisher->hasDraft($tenant) && $publisher->isPublished($tenant) => 'draft',
                $publisher->hasDraft($tenant) => 'never_published',
                $publisher->isPublished($tenant) => 'published',
                default => 'none',
            },
            'saved' => $tenant->welcome_screens_draft_saved_at?->diffForHumans(),
            'published' => $tenant->welcome_screens_published_at?->diffForHumans(),
        ];
    }

    /** Card 9.4: the client whose languages the "Editing:" switch offers. */
    protected function languagesClient(): ?Tenant
    {
        return $this->resolveTenant();
    }

    /** Card 9.4: the phone shows the copied texts. */
    protected function translationsCopied(): void
    {
        $this->refreshPreview();
    }
}
