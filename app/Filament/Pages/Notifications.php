<?php

namespace App\Filament\Pages;

use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Filament\Forms\Components\CountryPicker;
use App\Filament\Forms\Components\LanguagePictures;
use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Forms\Components\SectionImageUpload;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Concerns\EditsInLanguages;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\Components\EditorLayout;
use App\Models\InAppMessage;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Countries\CountryTargeting;
use App\Services\Home\HomePreview;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * In-app messages (card 8.10): messages shown inside the client's app as a top banner, pop-up,
 * bottom sheet or full screen, served by GET /v1/in-app-messages (contracts/in-app-messages/v1).
 * The form lists the fields in the order they show on screen; the phone draws the message with
 * the client's theme (colours, fonts, radius) over their app. Saved messages are listed under the
 * form. Clients (owner, admin) only; staff go to the client list.
 */
class Notifications extends Page implements EditsOneLanguageAtATime, HasForms
{
    use EditsInLanguages;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-bottom-center-text';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::MARKETING;

    protected static ?string $navigationLabel = 'In-app messages';

    protected static ?string $title = 'In-app messages';

    protected static ?int $navigationSort = 2;

    /** Messages listed under the form. */
    public const LIST_SIZE = 30;

    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public ?array $data = [];

    #[Locked]
    public ?Tenant $tenant = null;

    /** The message being edited; null for a new one. */
    #[Locked]
    public ?int $editingId = null;

    public function mount(): void
    {
        $user = auth()->user();

        if ($user?->hasRole('super_admin')) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->tenant = $user?->tenant ?? abort(403, 'Your account isn\'t linked to a client.');

        $edit = request()->query('message');
        $message = is_scalar($edit) ? InAppMessage::forTenant($this->tenant)->find((int) $edit) : null;

        $message ? $this->fillFrom($message) : $this->fillNew();
    }

    public function getSubheading(): ?string
    {
        return 'Messages shoppers see inside your app, like a sale announcement or a new collection.';
    }

    private function fillNew(): void
    {
        $this->editingId = null;
        $this->form->fill([
            'type' => InAppMessage::TYPE_POPUP,
            'audience' => InAppMessage::AUDIENCE_EVERYONE,
            'audience_language' => $this->tenant->defaultLanguage(),
            'frequency' => InAppMessage::FREQUENCY_ONCE,
            'active' => true,
        ]);
    }

    private function fillFrom(InAppMessage $message): void
    {
        $this->editingId = $message->id;

        $this->form->fill([
            'type' => $message->type,
            'image' => $message->image,
            'image_by_language' => $message->image_by_language,
            'title' => $message->title,
            'message' => $message->message,
            'button_label' => $message->button_label,
            'link' => $message->link,
            'audience' => $message->audience,
            'audience_language' => $message->audience_language ?? $this->tenant->defaultLanguage(),
            'countries' => $message->countries ?? [],
            'frequency' => $message->frequency,
            'active' => $message->active,
            // In UTC: the pickers show them in the client's time zone.
            'starts_at' => $message->starts_at?->utc()->format('Y-m-d H:i:s'),
            'ends_at' => $message->ends_at?->utc()->format('Y-m-d H:i:s'),
        ]);
    }

    private function timezone(): string
    {
        return $this->tenant?->timezoneName() ?? Tenant::DEFAULT_TIMEZONE;
    }

    /** The message's picture upload (or one language's), cropped to the type's shape. */
    private function picture(string $name): SectionImageUpload
    {
        return SectionImageUpload::make($name, fn (): string => InAppMessage::RATIO_NAMES[$this->type()])
            ->themeRatios(InAppMessage::RATIOS)
            ->baseDirectory(InAppMessage::IMAGE_DIRECTORY)
            ->tenantId($this->tenant?->id);
    }

    private function type(): string
    {
        $type = $this->data['type'] ?? null;

        return isset(InAppMessage::TYPES[$type]) ? $type : InAppMessage::TYPE_POPUP;
    }

    public function form(Schema $schema): Schema
    {
        $tenant = fn (): ?Tenant => $this->tenant;
        $hasButton = fn (Get $get): bool => $get('type') !== InAppMessage::TYPE_TOP_BANNER;

        return $schema
            ->statePath('data')
            ->schema([
                Section::make('Type')
                    ->compact()
                    ->schema([
                        Forms\Components\Hidden::make('type')
                            ->required()
                            ->in(array_keys(InAppMessage::TYPES))
                            ->live(),
                        ViewComponent::make('filament.pages.in-app-messages.types')
                            ->viewData(fn (): array => ['current' => $this->type()]),
                    ]),

                // Fields in the order they show on the phone: picture, title, message, button.
                Section::make('Message')
                    ->compact()
                    ->extraAttributes(['data-yc-part' => 'message'])
                    ->schema([
                        $this->picture('image')
                            ->label('Picture')
                            ->required($this->type() === InAppMessage::TYPE_FULL_SCREEN),

                        // Card 9.4: "Use a different picture for <language>", cropped like the picture.
                        ...($this->tenant ? LanguagePictures::make($this->tenant, fn (string $code): SectionImageUpload => $this->picture($code)) : []),

                        LocalizedTextInput::make('title')
                            ->label('Title')
                            ->tenant($tenant)
                            ->required()
                            ->maxLength(80)
                            ->liveOnBlur(),

                        LocalizedTextInput::make('message')
                            ->label('Message')
                            ->tenant($tenant)
                            ->multiline()
                            ->maxLength(300)
                            ->liveOnBlur(),

                        LocalizedTextInput::make('button_label')
                            ->label('Button')
                            ->tenant($tenant)
                            ->maxLength(30)
                            ->liveOnBlur()
                            ->visible($hasButton),

                        LinkPicker::make('link')
                            ->types(LinkPicker::PUSH_TYPES)
                            ->tenant($tenant)
                            ->typeLabel('When tapped, open')
                            ->noLinkLabel('Nothing (the button closes the message)'),
                    ]),

                Section::make('Who sees it')
                    ->compact()
                    ->schema([
                        Forms\Components\Radio::make('audience')
                            ->hiddenLabel()
                            ->options(fn (): array => $this->audienceOptions())
                            ->in(fn (): array => array_keys($this->audienceOptions()))
                            ->columns(['default' => 1, 'sm' => 2])
                            ->required()
                            ->live(),

                        Forms\Components\Select::make('audience_language')
                            ->label('Language')
                            ->options(fn (): array => $this->languageOptions())
                            ->in(fn (): array => array_keys($this->languageOptions()))
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->helperText('Shoppers using your app in this language. Write the message in it.')
                            ->visible(fn (Get $get): bool => $get('audience') === InAppMessage::AUDIENCE_LANGUAGE)
                            ->required(fn (Get $get): bool => $get('audience') === InAppMessage::AUDIENCE_LANGUAGE),

                        // Card 9.3: shoppers in other countries don't get it.
                        CountryPicker::make($this->tenant),

                        Forms\Components\ToggleButtons::make('frequency')
                            ->label('How often')
                            ->options(InAppMessage::FREQUENCIES)
                            ->inline()
                            ->required(),
                    ]),

                Section::make('When')
                    ->compact()
                    ->schema([
                        Forms\Components\Toggle::make('active')
                            ->label('Show in the app')
                            ->helperText('Turn off to stop showing it without deleting it.')
                            ->live(),

                        $this->dateTime('starts_at')->label('Starts')
                            ->helperText(fn (): string => 'Empty: from now. Times in '.ClientTime::label($this->timezone()).'.'),

                        $this->dateTime('ends_at')->label('Ends')
                            ->helperText('Empty: until you turn it off.'),
                    ])
                    ->columns(['default' => 1, 'sm' => 2]),
            ]);
    }

    private function dateTime(string $name): Forms\Components\DateTimePicker
    {
        return Forms\Components\DateTimePicker::make($name)
            ->seconds(false)
            ->native(false)
            ->timezone(fn (): string => $this->timezone())
            ->live();
    }

    /**
     * @return array<string, string>
     */
    private function audienceOptions(): array
    {
        $options = InAppMessage::AUDIENCES;

        if (count($this->languageOptions()) < 2) {
            unset($options[InAppMessage::AUDIENCE_LANGUAGE]);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function languageOptions(): array
    {
        return $this->tenant ? array_column(ClientLanguages::of($this->tenant), 'name', 'code') : [];
    }

    public function chooseType(string $type): void
    {
        if (! isset(InAppMessage::TYPES[$type])) {
            return;
        }

        $before = $this->type();
        $this->data['type'] = $type;

        // Each type has its own picture shape: a picture cropped for another one is dropped.
        $image = $this->data['image'] ?? null;
        $hasFile = (is_array($image) && array_filter((array) ($image['url'] ?? null)) !== [])
            || collect($this->data[LanguagePictures::STATE] ?? [])->contains(fn (mixed $picture): bool => LanguagePictures::hasPicture($picture));

        if ($hasFile && InAppMessage::RATIO_NAMES[$before] !== InAppMessage::RATIO_NAMES[$type]) {
            $this->data['image'] = null;
            // Card 9.4: the pictures per language have the old shape too.
            $this->data[LanguagePictures::STATE] = null;

            foreach (ClientLanguages::codesOf($this->tenant) as $code) {
                $this->data[LanguagePictures::switchName($code)] = false;
            }

            Notification::make()
                ->info()
                ->title('Upload the picture again')
                ->body(InAppMessage::TYPES[$type].' pictures are '.InAppMessage::RATIOS[InAppMessage::RATIO_NAMES[$type]].'.')
                ->send();
        }
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $type = $data['type'];
        $link = $data['link'] ?? null;
        $label = $type === InAppMessage::TYPE_TOP_BANNER ? null : ($data['button_label'] ?? null);
        $default = $this->tenant->defaultLanguage();

        if ($link !== null && $type !== InAppMessage::TYPE_TOP_BANNER && LocalizedText::pick($label, $default, null) === null) {
            throw ValidationException::withMessages(["data.button_label.{$default}" => 'Name the button, so shoppers know where it goes.']);
        }

        if (is_array($link) && $link['type'] === 'landing_page' && ! isset(LinkPicker::landingPagesOf($this->tenant)[$link['value']])) {
            throw ValidationException::withMessages(['data.link.value' => 'Pick one of your landing pages.']);
        }

        // The picture must be this client's and really have this type's shape (not only its label,
        // which follows the type): one that doesn't is dropped and asked for again.
        $image = $data['image'] ?? null;

        if (is_array($image) && (! str_starts_with((string) ($image['url'] ?? ''), InAppMessage::IMAGE_DIRECTORY.'/'.$this->tenant->id.'/') || ! InAppMessage::pictureFits($image, $type))) {
            $this->data['image'] = null;
            InAppMessage::deletePictureIfUnused($image['url'] ?? null);

            throw ValidationException::withMessages(['data.image.url' => 'Upload the picture again: '.InAppMessage::TYPES[$type].' pictures are '.InAppMessage::RATIOS[InAppMessage::RATIO_NAMES[$type]].'.']);
        }

        $pictures = $this->picturesByLanguage($data, $type);

        $tz = $this->timezone();
        // getState() gives the pickers' times in UTC.
        $startsAt = filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at'], 'UTC') : null;
        $endsAt = filled($data['ends_at'] ?? null) ? Carbon::parse($data['ends_at'], 'UTC') : null;

        if ($startsAt && $endsAt && ! $endsAt->greaterThan($startsAt)) {
            throw ValidationException::withMessages(['data.ends_at' => 'The end must be after the start.']);
        }

        $countries = CountryTargeting::normalize($data['countries'] ?? null);

        if (($countryError = CountryTargeting::error($this->tenant, $countries)) !== null) {
            throw ValidationException::withMessages(['data.countries' => $countryError]);
        }

        $attributes = [
            'type' => $type,
            'image' => $image,
            'image_by_language' => $pictures,
            'title' => $data['title'],
            'message' => $data['message'] ?? null,
            'button_label' => $label,
            'link' => $link,
            'audience' => $data['audience'],
            'audience_language' => $data['audience'] === InAppMessage::AUDIENCE_LANGUAGE ? $data['audience_language'] : null,
            'countries' => $countries === [] ? null : $countries,
            'frequency' => $data['frequency'],
            'active' => (bool) ($data['active'] ?? false),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];

        $message = $this->editingId ? InAppMessage::forTenant($this->tenant)->find($this->editingId) : null;

        if ($message) {
            $message->update($attributes);
        } else {
            $message = InAppMessage::create($attributes + ['tenant_id' => $this->tenant->id]);
            $this->editingId = $message->id;
        }

        Notification::make()
            ->success()
            ->title('Message saved')
            ->body(match ($message->state(now())) {
                'showing' => 'Shoppers see it the next time they open your app.',
                'scheduled' => 'It shows from '.ClientTime::format($message->starts_at, $tz).'.',
                'ended' => 'Its end date has passed, so shoppers don\'t see it.',
                default => 'It is turned off, so shoppers don\'t see it.',
            })
            ->send();
    }

    /**
     * Card 9.4: the pictures per language to save, each checked like the picture (this client's, of the
     * type's shape); one that isn't is dropped and asked for again. They need the picture itself: shoppers
     * in other languages see it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>|null
     */
    private function picturesByLanguage(array $data, string $type): ?array
    {
        $pictures = is_array($data[LanguagePictures::STATE] ?? null) ? $data[LanguagePictures::STATE] : [];

        if ($pictures === []) {
            return null;
        }

        if (! is_array($data['image'] ?? null)) {
            throw ValidationException::withMessages(['data.image.url' => 'Add this picture too: shoppers in your other languages see it.']);
        }

        foreach ($pictures as $code => $picture) {
            if (! str_starts_with((string) ($picture['url'] ?? ''), InAppMessage::IMAGE_DIRECTORY.'/'.$this->tenant->id.'/') || ! InAppMessage::pictureFits($picture, $type)) {
                $this->data[LanguagePictures::STATE][$code] = null;
                InAppMessage::deletePictureIfUnused($picture['url'] ?? null);

                throw ValidationException::withMessages(["data.image_by_language.{$code}.url" => 'Upload this picture again: '.InAppMessage::TYPES[$type].' pictures are '.InAppMessage::RATIOS[InAppMessage::RATIO_NAMES[$type]].'.']);
            }
        }

        return $pictures;
    }

    public function newMessage(): void
    {
        $this->fillNew();
    }

    public function edit(int $id): void
    {
        $message = InAppMessage::forTenant($this->tenant)->find($id);

        $message ? $this->fillFrom($message) : Notification::make()->warning()->title('That message no longer exists')->send();
    }

    public function delete(int $id): void
    {
        // Through the model, so its picture file goes too (InAppMessage::booted()).
        $deleted = (bool) InAppMessage::forTenant($this->tenant)->find($id)?->delete();

        if ($deleted && $this->editingId === $id) {
            $this->fillNew();
        }

        $deleted
            ? Notification::make()->success()->title('Message deleted')->send()
            : Notification::make()->warning()->title('That message no longer exists')->send();
    }

    /**
     * The saved messages for the list under the form.
     *
     * @return list<array<string, mixed>>
     */
    public function messages(): array
    {
        if (! $this->tenant) {
            return [];
        }

        $tz = $this->timezone();
        $default = $this->tenant->defaultLanguage();
        $now = now();

        return InAppMessage::forTenant($this->tenant)
            ->latest('id')
            ->limit(self::LIST_SIZE)
            ->get()
            ->map(fn (InAppMessage $message): array => [
                'id' => $message->id,
                'title' => LocalizedText::pick($message->title, $default) ?? '',
                'type' => InAppMessage::TYPES[$message->type] ?? $message->type,
                'audience' => ($message->audience === InAppMessage::AUDIENCE_LANGUAGE
                    ? 'By language: '.($this->languageOptions()[$message->audience_language] ?? $message->audience_language)
                    : (InAppMessage::AUDIENCES[$message->audience] ?? $message->audience))
                    // Card 9.3
                    .(CountryTargeting::effective($this->tenant, $message->countries) === [] ? '' : ' in '.CountryPicker::summary($this->tenant, $message->countries)),
                'state' => $state = $message->state($now),
                'state_label' => match ($state) {
                    'showing' => 'Showing',
                    'scheduled' => 'From '.ClientTime::format($message->starts_at, $tz),
                    'ended' => 'Ended',
                    default => 'Off',
                },
                'dates' => match (true) {
                    $message->starts_at === null && $message->ends_at === null => 'No end date',
                    $message->ends_at === null => 'From '.ClientTime::format($message->starts_at, $tz),
                    $message->starts_at === null => 'Until '.ClientTime::format($message->ends_at, $tz),
                    default => ClientTime::format($message->starts_at, $tz).' to '.ClientTime::format($message->ends_at, $tz),
                },
                'editing' => $message->id === $this->editingId,
            ])
            ->all();
    }

    /**
     * What the phone draws: the message as typed (unsaved), in the preview language, on the
     * client's theme (HomePreview::screen: colours, fonts, radius as CSS variables).
     *
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $state = $this->data ?? [];
        // Card 9.4: the phone shows the language being edited.
        $screen = app(HomePreview::class)->screen($this->tenant, $this->editingLanguage());
        $locale = $screen['locale'];
        $default = $this->tenant->defaultLanguage();
        $text = fn (mixed $value): ?string => is_array($value) ? (LocalizedText::pick(LocalizedText::clean($value), $locale, $default)) : null;
        $type = $this->type();

        return [
            ...$screen,
            'type' => $type,
            // Card 9.4: the picture for the language shown, else the picture.
            'image' => $this->imageUrl($state[LanguagePictures::STATE][$locale]['url'] ?? null) ?? $this->imageUrl($state['image']['url'] ?? null),
            'title' => $text($state['title'] ?? null),
            'message' => $text($state['message'] ?? null),
            'button' => $type === InAppMessage::TYPE_TOP_BANNER ? null : $text($state['button_label'] ?? null),
            'linked' => LinkPicker::toContract(is_array($state['link'] ?? null) ? $state['link'] : null, LinkPicker::PUSH_TYPES) !== null,
            'languages' => $this->tenant->contentLanguages(),
        ];
    }

    /** A new upload's temporary preview, or a stored picture of this client. */
    private function imageUrl(mixed $state): ?string
    {
        foreach (is_array($state) ? $state : [$state] as $value) {
            if (is_string($value) && TemporaryUploadedFile::canUnserialize($value)) {
                $value = TemporaryUploadedFile::unserializeFromLivewireRequest($value);
                $value = is_array($value) ? ($value[0] ?? null) : $value;
            }

            if ($value instanceof TemporaryUploadedFile) {
                try {
                    return $value->isPreviewable() ? $value->temporaryUrl() : null;
                } catch (\Throwable) {
                    return null;
                }
            }

            if (is_string($value) && str_starts_with($value, InAppMessage::IMAGE_DIRECTORY.'/'.$this->tenant->id.'/')) {
                return StoredImage::url($value);
            }
        }

        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EditorLayout::make(
                form: [
                    $this->getFormContentComponent(),
                    ViewComponent::make('filament.pages.in-app-messages.list')
                        ->viewData(fn (): array => ['messages' => $this->messages()]),
                ],
                preview: [
                    ViewComponent::make('filament.pages.in-app-messages.preview')
                        ->viewData(fn (): array => ['preview' => $this->preview()]),
                ],
            )->previewLabel('Preview of your message'),
        ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            // Card 8.5: the actions stay at the top of the form while it scrolls.
            ->header([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save')
                        ->keyBindings(['mod+s']),
                    Action::make('newMessage')
                        ->label('New message')
                        ->icon('heroicon-o-plus')
                        ->color('gray')
                        ->visible(fn (): bool => $this->editingId !== null)
                        ->action(fn () => $this->newMessage()),
                    EditorLayout::previewAction(),
                ])
                    ->key('form-actions')
                    ->extraAttributes(['class' => 'yc-editor-bar']),
                // Card 9.4: "Editing: English | العربية | …", in the bar, so it stays in view.
                $this->editingLanguageSwitch(),
            ]);
    }

    public function getTitle(): string
    {
        return 'In-app messages';
    }

    /** Card 9.4: the client whose languages the "Editing:" switch offers. */
    protected function languagesClient(): ?Tenant
    {
        return $this->tenant;
    }
}
