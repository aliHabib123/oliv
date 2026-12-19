<?php

namespace App\Filament\Resources\LandingPages\Pages;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Filament\Forms\Components\CountryPicker;
use App\Filament\Forms\Components\LanguagePictures;
use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Forms\Components\SectionImageUpload;
use App\Filament\Pages\Concerns\BuildsSections;
use App\Filament\Pages\Concerns\EditsInLanguages;
use App\Filament\Pages\Concerns\EditsSections;
use App\Filament\Resources\LandingPages\LandingPageActions;
use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Resources\LandingPages\LandingPageStatus;
use App\Filament\Resources\LandingPages\Tables\LandingPagesTable;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\Components\EditorLayout;
use App\Filament\Schemas\HomeSectionBlocks;
use App\Livewire\LandingPagePreview;
use App\Models\LandingPage;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Home\CatalogLookup;
use App\Services\LandingPages\InvalidLandingPageException;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\LandingPages\LandingPageReferences;
use App\Services\LandingPages\LandingPageValidator;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The landing page editor (card 3.21): page settings (title, link, dates) in one compact panel at the
 * top (card 8.9), banner, sections (the Home screen's section types the client's theme allows, minus hero
 * and announcement bar, at most 6, in the Home screen's builder: BuildsSections) and products
 * (categories and brands), with a live phone preview drawn like the app's landing page.
 *
 * Saving stores a draft (LandingPagePublisher); shoppers keep the published version until the
 * client publishes. A changed link is saved right away (links use it). Errors from the server
 * checks land on the fields they are about.
 *
 * @property-read Schema $form
 */
class EditLandingPage extends Page implements EditsOneLanguageAtATime
{
    use BuildsSections;
    use EditsInLanguages;
    use EditsSections;
    use InteractsWithRecord;
    use RemembersMissingUploads;

    protected static string $resource = LandingPageResource::class;

    /** Folder (on the public disk, per client) for banner images. */
    public const IMAGE_DIRECTORY = 'landing-pages';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /** The content sent to the phone preview (the editor's state, unsaved edits included). */
    public array $previewContent = [];

    /**
     * Places that link to this page, read when the editor opens (for the link warning).
     *
     * @var list<string>
     */
    #[Locked]
    public array $linkedFrom = [];

    /** Section types of the page the client's theme doesn't include (left out of the editor). */
    #[Locked]
    public array $sectionsLeftOut = [];

    protected ?Tenant $tenant = null;

    public static function canAccess(array $parameters = []): bool
    {
        return LandingPageResource::canAccess();
    }

    /** Staff are redirected in mount(); clients only ever load their own pages (the resource query). */
    public function mountCanAuthorizeAccess(): void
    {
        if (! LandingPageResource::isStaff()) {
            abort_unless(static::canAccess(), 403);
        }
    }

    public function mount(int|string $record): void
    {
        if (LandingPageResource::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->record = $this->resolveRecord($record);

        $this->linkedFrom = app(LandingPageReferences::class)->of($this->page());

        $this->fillForm();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->hasRecord() && $this->record instanceof LandingPage ? LandingPagesTable::title($this->record) : 'Landing page';
    }

    public function getBreadcrumb(): string
    {
        return 'Edit';
    }

    protected function page(): LandingPage
    {
        /** @var LandingPage $page */
        $page = $this->getRecord();

        return $page;
    }

    protected function resolveTenant(): Tenant
    {
        return $this->tenant ??= $this->page()->tenant ?? abort(404);
    }

    protected function theme(): ?Theme
    {
        return $this->resolveTenant()->theme ?? Theme::default();
    }

    protected function fillForm(): void
    {
        $page = $this->page()->refresh();
        $content = $page->editorContent();
        $banner = is_array($content['banner'] ?? null) ? $content['banner'] : [];
        $image = is_array($banner['image'] ?? null) ? $banner['image'] : null;

        $allowed = array_values(array_diff(
            collect($this->theme()?->toContract()['allowed_sections'] ?? [])->pluck('type')->all(),
            LandingPageValidator::EXCLUDED_TYPES,
        ));
        $leftOut = [];
        $sections = $this->builderItems($content['sections'] ?? [], $allowed, $leftOut);
        $this->sectionsLeftOut = array_values(array_unique($leftOut));

        $this->form->fill([
            'title' => $content['title'] ?? [],
            'handle' => $page->handle,
            'starts_at' => $content['starts_at'],
            'ends_at' => $content['ends_at'],
            'countries' => $content['countries'],
            'banner' => [
                'image' => $image === null ? null : array_diff_key($image, ['alt' => true]),
                LanguagePictures::STATE => $banner[LanguagePictures::STATE] ?? null,
                'alt' => $image['alt'] ?? null,
                'title' => $banner['title'] ?? null,
                'text' => $banner['text'] ?? null,
                'cta' => [
                    'label' => $banner['cta']['label'] ?? null,
                    'link' => $banner['cta']['link'] ?? null,
                ],
            ],
            'sections' => $sections,
            'product_scope' => $content['product_scope'],
        ]);

        $this->refreshPreview();
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->operation('edit')
            ->model($this->page())
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        $tenant = $this->resolveTenant();
        $theme = $this->theme();
        $timezoneHint = 'Times are in '.ClientTime::label($tenant->timezoneName()).', set in Store details.';

        return $schema->schema([
            // Card 8.9: the page settings in one compact panel at the top, always open.
            Section::make('Page settings')
                ->compact()
                // data-yc-part: linked editing with the phone (card 8.5).
                ->extraAttributes(['data-yc-part' => 'page', 'class' => 'yc-page-settings'])
                ->schema([
                    LocalizedTextInput::make('title')
                        ->label('Title')
                        ->tenant($tenant)
                        ->required()
                        ->liveOnBlur(),
                    TextInput::make('handle')
                        ->label('Link')
                        ->required()
                        ->maxLength(LandingPage::HANDLE_MAX)
                        ->prefixIcon('heroicon-m-link')
                        ->extraInputAttributes(['class' => 'yc-landing-handle', 'dir' => 'ltr'])
                        // QA 8.9: visible, so keyboard and screen-reader users get it too.
                        ->helperText('Lowercase letters, numbers and dashes. Links and notifications use it.')
                        ->live(onBlur: true)
                        ->hint(fn (Get $get): ?string => $this->renamesPublishedPage($get('handle')) ? 'Old links will stop working' : null)
                        ->hintColor(fn (Get $get): ?string => $this->renamesPublishedPage($get('handle')) ? 'warning' : null),
                    Text::make(fn (): string => $this->renameWarning())
                        ->color('warning')
                        ->visible(fn (Get $get): bool => $this->renamesPublishedPage($get('handle'))),
                    $this->dateTime('starts_at')
                        ->label('Starts')
                        ->placeholder('As soon as it’s published'),
                    $this->dateTime('ends_at')
                        ->label('Ends')
                        ->placeholder('No end date'),
                    Text::make('Optional: shoppers can open the page only between these times. '.$timezoneHint)
                        ->color('gray')
                        ->extraAttributes(['data-landing-dates-note' => ''])
                        ->columnSpanFull(),
                    // Card 9.3: shoppers in other countries get "This page is no longer available".
                    CountryPicker::make($tenant)->columnSpanFull(),
                ])
                ->columns(['default' => 1, 'sm' => 2]),

            Section::make('Banner')
                ->description('The image at the top of the page, with an optional title, text and button.')
                ->extraAttributes(['data-yc-part' => 'banner'])
                ->compact()
                ->collapsible()
                ->collapsed()
                ->schema([
                    $this->bannerPicture('image', $theme),
                    // Card 9.4: "Use a different picture for <language>".
                    ...LanguagePictures::make($tenant, fn (string $code): SectionImageUpload => $this->bannerPicture($code, $theme)),
                    LocalizedTextInput::make('alt')->label('Image description')->tenant($tenant)->liveOnBlur(),
                    LocalizedTextInput::make('title')->label('Title')->tenant($tenant)->liveOnBlur(),
                    LocalizedTextInput::make('text')->label('Text')->tenant($tenant)->multiline()->maxLength(500)->liveOnBlur(),
                    Fieldset::make('Button')
                        ->schema([
                            LocalizedTextInput::make('label')->label('Button label')->tenant($tenant)->liveOnBlur(),
                            LinkPicker::make('link')->tenant($tenant)->typeLabel('When tapped, open'),
                        ])
                        ->statePath('cta')
                        ->columns(1),
                ])
                ->statePath('banner'),

            // Card 8.9: the same builder as the Home screen (BuildsSections): compact rows, the eye, Move up /
            // Move down, drag, edit in place, and Add section with the gallery.
            Section::make('Sections')
                ->description('Shown under the banner, up to '.LandingPageValidator::MAX_WIDGETS.'.')
                ->compact()
                ->extraAttributes(['class' => 'yc-page-sections'])
                ->schema([
                    ViewComponent::make('filament.resources.landing-pages.left-out')
                        ->visible(fn (): bool => $this->sectionsLeftOut !== [])
                        ->viewData(fn (): array => ['leftOut' => $this->sectionsLeftOut]),
                    $this->sectionList(
                        $theme ? (new HomeSectionBlocks($theme, $tenant))->blocks(LandingPageValidator::EXCLUDED_TYPES) : [],
                        LandingPageValidator::MAX_WIDGETS,
                    ),
                    ViewComponent::make('filament.section-builder.adder')
                        ->key('landing-section-adder')
                        ->viewData(fn (): array => [
                            ...$this->sectionAdderData(),
                            'emptyText' => 'No sections yet. Add banners, product rows or category tiles under the banner.',
                            'full' => $this->sectionsFull()
                                ? 'This page has as many sections as it can hold ('.LandingPageValidator::MAX_WIDGETS.').'
                                : 'This page has every section your app’s design allows.',
                        ]),
                ]),

            Section::make('Products')
                ->description('The products listed under the sections. Shoppers can narrow them with a chip per category and brand.')
                ->extraAttributes(['data-yc-part' => 'products'])
                ->compact()
                ->collapsible()
                ->collapsed()
                ->schema([
                    Select::make('categories')
                        ->label('Categories')
                        ->multiple()
                        ->searchable()
                        ->native(false)
                        ->maxItems(LandingPageValidator::MAX_SCOPE_ITEMS)
                        ->placeholder('Pick categories')
                        ->options(fn (): array => $this->lookup()->search('category', null))
                        ->getSearchResultsUsing(fn (?string $search): array => $this->lookup()->search('category', $search))
                        ->getOptionLabelsUsing(fn (array $values): array => $this->labels('category', $values))
                        ->live(),
                    Select::make('brands')
                        ->label('Brands')
                        ->multiple()
                        ->searchable()
                        ->native(false)
                        ->maxItems(LandingPageValidator::MAX_SCOPE_ITEMS)
                        ->placeholder('Pick brands')
                        ->options(fn (): array => $this->lookup()->search('brand', null))
                        ->getSearchResultsUsing(fn (?string $search): array => $this->lookup()->search('brand', $search))
                        ->getOptionLabelsUsing(fn (array $values): array => $this->labels('brand', $values))
                        ->live(),
                    Text::make('Pick at least one category or brand. With both, a product shows when it’s in one of the categories and by one of the brands.')
                        ->color('gray'),
                ])
                ->statePath('product_scope'),
        ]);
    }

    protected function sectionsPlace(): string
    {
        return 'this page';
    }

    private function dateTime(string $name): DateTimePicker
    {
        return DateTimePicker::make($name)
            ->seconds(false)
            ->native(false)
            ->timezone($this->resolveTenant()->timezoneName())
            ->format(ClientTime::UTC_FORMAT)
            ->live();
    }

    private function lookup(): CatalogLookup
    {
        return CatalogLookup::for($this->resolveTenant());
    }

    /**
     * Names of picked categories or brands; one the store no longer has keeps a plain note.
     *
     * @param  list<mixed>  $values
     * @return array<string, string>
     */
    private function labels(string $kind, array $values): array
    {
        $lookup = $this->lookup();
        $known = $lookup->search($kind, null);
        $labels = [];

        foreach (array_filter($values, 'is_string') as $value) {
            $labels[$value] = $known[$value] ?? $lookup->label($kind, $value) ?? 'No longer in your store';
        }

        return $labels;
    }

    /**
     * Whether $handle changes the link of a page shoppers could already open (links to it exist).
     */
    public function renamesPublishedPage(mixed $handle): bool
    {
        return $this->page()->wasEverPublished() && is_string($handle) && trim($handle) !== '' && trim($handle) !== $this->page()->handle;
    }

    public function renameWarning(): string
    {
        $old = $this->page()->handle;
        $where = $this->linkedFrom === [] ? '' : ' It’s linked from '.implode(', ', $this->linkedFrom).'.';

        return "Saving changes the link right away. Links to “{$old}” stop working, including push notifications already sent.{$where} Update those links after saving.";
    }

    /** The banner's picture upload (or one language's), at the theme's banner ratio. */
    private function bannerPicture(string $name, ?Theme $theme): SectionImageUpload
    {
        return SectionImageUpload::make($name, 'banner')
            ->themeRatios($theme?->image_ratios)
            ->tenantId($this->resolveTenant()->id)
            ->baseDirectory(self::IMAGE_DIRECTORY);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // Card 8.5: the shared editor layout, the form on the left and the phone on the right.
            EditorLayout::make(
                form: [
                    ViewComponent::make('filament.resources.landing-pages.editor-status')
                        ->viewData(fn (): array => [
                            'status' => LandingPageStatus::of($this->page()),
                            'label' => LandingPageStatus::label($this->page()),
                            'color' => LandingPageStatus::color($this->page()),
                            'sentence' => LandingPageStatus::sentence($this->page()),
                            'languagesNote' => ClientLanguages::editorNote($this->resolveTenant()),
                        ]),
                    $this->getFormContentComponent(),
                ],
                preview: [
                    LivewireComponent::make(LandingPagePreview::class)
                        ->key('landing-page-preview')
                        ->data(fn (): array => ['content' => $this->previewContent])
                        ->extraAttributes(['id' => 'landing-page-preview']),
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
            // Card 8.5: on small screens the phone opens in a sheet; on wider ones it is always beside the form.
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
                ->visible(fn (): bool => LandingPageStatus::hasUnpublishedChanges($this->page()))
                ->requiresConfirmation()
                ->modalHeading('Discard your unpublished changes?')
                ->modalDescription('The editor goes back to what shoppers see now. This can’t be undone.')
                ->modalSubmitActionLabel('Discard draft')
                ->action(fn () => $this->discardDraft()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            LandingPageActions::copyLink(),
            LandingPageActions::unpublish(fn () => $this->fillForm()),
            LandingPageActions::delete(fn () => $this->redirect(LandingPageResource::getUrl())),
        ];
    }

    /**
     * Saves the editor as the page's draft (and a changed link right away).
     */
    public function save(): void
    {
        $this->saveDraft();

        $page = $this->page();

        Notification::make()
            ->success()
            ->title($page->hasDraft() || ! $page->wasEverPublished() ? 'Draft saved' : 'No changes to publish')
            ->body(match (true) {
                ! $page->wasEverPublished() => 'Shoppers can’t open this page until you publish it.',
                $page->hasDraft() => 'Shoppers still see the published version. Publish when you’re ready.',
                default => 'This page is the same as what shoppers see.',
            })
            ->send();
    }

    /**
     * Saves the editor as the draft, then publishes it.
     */
    public function publish(): void
    {
        $this->saveDraft();

        if (LandingPageActions::doPublish($this->page())) {
            $this->fillForm();
        }
    }

    public function discardDraft(): void
    {
        if (! app(LandingPagePublisher::class)->discard($this->page())) {
            return;
        }

        $this->fillForm();

        Notification::make()->success()->title('Draft discarded')->body('The editor shows what shoppers see again.')->send();
    }

    /**
     * Validates the editor and stores it as the draft; a new link is saved too.
     *
     * @throws ValidationException
     */
    protected function saveDraft(): void
    {
        $page = $this->page();
        $tenant = $this->resolveTenant();
        $publisher = app(LandingPagePublisher::class);

        $state = $this->form->getState();
        $content = $this->toContent($state);
        $handle = trim((string) ($state['handle'] ?? ''));
        $renaming = $handle !== $page->handle;

        $errors = [
            ...$this->buttonErrors($state['banner']['cta'] ?? null, $tenant),
            ...self::pictureErrors($state['banner'] ?? null),
            ...app(LandingPageValidator::class)->validate($publisher->normalize($content, $tenant), $tenant, $renaming ? $handle : null, $page),
        ];

        if ($errors !== []) {
            throw ValidationException::withMessages($this->contentErrors($errors));
        }

        try {
            $publisher->saveDraft($page, $content);

            if ($renaming) {
                $publisher->rename($page, $handle);
                $this->linkedFrom = app(LandingPageReferences::class)->of($page);
            }
        } catch (InvalidLandingPageException $exception) {
            throw ValidationException::withMessages($this->contentErrors($exception->errors));
        }

        $this->sectionsLeftOut = [];
        $page->refresh();
    }

    /**
     * The form's (dehydrated) state as a content document (LandingPage::CONTENT_KEYS).
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function toContent(array $state): array
    {
        $banner = is_array($state['banner'] ?? null) ? $state['banner'] : [];
        $image = is_array($banner['image'] ?? null) ? $banner['image'] : null;

        if ($image !== null && ($alt = LocalizedText::clean($banner['alt'] ?? null)) !== null) {
            $image['alt'] = $alt;
        }

        $cta = is_array($banner['cta'] ?? null) ? array_filter([
            'label' => $banner['cta']['label'] ?? null,
            'link' => $banner['cta']['link'] ?? null,
        ], fn ($value) => $value !== null) : [];

        $banner = array_filter([
            'image' => $image,
            // Card 9.4: only next to a picture (shoppers in other languages see it).
            LanguagePictures::STATE => $image === null ? null : ($banner[LanguagePictures::STATE] ?? null),
            'title' => $banner['title'] ?? null,
            'text' => $banner['text'] ?? null,
            'cta' => $cta === [] ? null : $cta,
        ], fn ($value) => $value !== null);

        return [
            'title' => $state['title'] ?? null,
            'banner' => $banner === [] ? null : $banner,
            'sections' => $this->toSections($state['sections'] ?? []),
            'product_scope' => LandingPage::productScope($state['product_scope'] ?? null),
            'starts_at' => $state['starts_at'] ?? null,
            'ends_at' => $state['ends_at'] ?? null,
            'countries' => is_array($state['countries'] ?? null) ? $state['countries'] : [],
        ];
    }

    /**
     * Card 9.4 QA: pictures per language need the banner's own picture (as in-app messages): removing it
     * while they are set asks for it instead of dropping them without a word.
     *
     * @return list<array{path: list<string|int>, message: string}>
     */
    private static function pictureErrors(mixed $banner): array
    {
        $pictures = is_array($banner) && is_array($banner[LanguagePictures::STATE] ?? null) ? $banner[LanguagePictures::STATE] : [];

        return $pictures !== [] && ! is_array($banner['image'] ?? null)
            ? [['path' => ['banner', 'image', 'url'], 'message' => 'Add this picture too: shoppers in your other languages see it.']]
            : [];
    }

    /**
     * A button needs both a label and where it opens.
     *
     * @return list<array{path: list<string|int>, message: string}>
     */
    private function buttonErrors(mixed $cta, Tenant $tenant): array
    {
        $label = LocalizedText::clean(is_array($cta) ? ($cta['label'] ?? null) : null);
        $link = is_array($cta) ? ($cta['link'] ?? null) : null;

        return match (true) {
            $label !== null && $link === null => [['path' => ['banner', 'cta', 'link', 'type'], 'message' => 'Choose what the button opens, or clear the button label.']],
            $label === null && $link !== null => [['path' => ['banner', 'cta', 'label', $tenant->defaultLanguage()], 'message' => 'Add a button label, or set “When tapped, open” to nothing.']],
            default => [],
        };
    }

    /**
     * Server errors (path into the content document) to the form fields they are about.
     *
     * @param  list<array{path: list<string|int>, message: string}>  $errors
     * @return array<string, string>
     */
    protected function contentErrors(array $errors): array
    {
        $fields = collect($this->form->getFlatFields(withHidden: false))
            ->map(fn ($field) => $field->getStatePath())
            ->flip();
        $default = $this->resolveTenant()->defaultLanguage();

        $messages = [];
        $sectionErrors = [];

        foreach ($errors as $error) {
            $path = $error['path'];
            $head = $path[0] ?? null;

            if ($head === 'sections' && is_int($path[1] ?? null)) {
                $sectionErrors[] = ['section' => $path[1], 'path' => array_slice($path, 2), 'message' => $error['message']];

                continue;
            }

            $base = 'data.'.implode('.', $path);
            $fallback = match ($head) {
                'banner' => ($path[1] ?? null) === 'cta' ? 'data.banner.cta.link.type' : 'data.banner.image.url',
                'product_scope' => 'data.product_scope.'.(($path[1] ?? null) === 'brands' ? 'brands' : 'categories'),
                'title' => "data.title.{$default}",
                'sections' => 'data.sections',
                default => null,
            };

            $target = collect([$base, "{$base}.{$default}", "{$base}.url", "{$base}.value", "{$base}.type", $fallback])
                ->filter()
                ->first(fn (string $candidate) => $fields->has($candidate) || $candidate === 'data.sections');

            if ($target === null) {
                Notification::make()->danger()->title('This page can’t be saved yet')->body($error['message'])->send();

                continue;
            }

            $messages[$target] ??= $error['message'];
        }

        return [...$messages, ...array_diff_key($this->fieldErrors($sectionErrors), $messages)];
    }

    /**
     * Sends the editor's content (the draft, unsaved edits included) to the phone preview.
     */
    public function refreshPreview(): void
    {
        $raw = $this->previewState($this->data ?? []);
        $raw = is_array($raw) ? $raw : [];
        $banner = is_array($raw['banner'] ?? null) ? $raw['banner'] : [];

        $this->previewContent = [
            'title' => $raw['title'] ?? null,
            'banner' => [
                'image' => $banner['image'] ?? null,
                LanguagePictures::STATE => $banner[LanguagePictures::STATE] ?? null,
                'title' => $banner['title'] ?? null,
                'text' => $banner['text'] ?? null,
                'cta' => ['label' => $banner['cta']['label'] ?? null],
            ],
            'sections' => $this->toSections($this->previewState($this->data['sections'] ?? [])),
            'product_scope' => LandingPage::productScope($raw['product_scope'] ?? null),
            'countries' => is_array($raw['countries'] ?? null) ? array_values($raw['countries']) : [],
        ];

        $this->dispatch(LandingPagePreview::EVENT, content: $this->previewContent);
    }

    public function updated(string $name): void
    {
        if (str_starts_with($name, 'data.')) {
            $this->refreshPreview();
        }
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
