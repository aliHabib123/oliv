<?php

namespace App\Filament\Pages;

use App\Enums\StoreAssetKind;
use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Concerns\EditsInLanguages;
use App\Filament\Resources\TenantResource;
use App\Models\StoreListing as StoreListingModel;
use App\Models\StoreListingAsset;
use App\Models\Tenant;
use App\Rules\StoreListingImage;
use App\Services\StoreListing\StoreCategories;
use App\Services\StoreListing\StoreListingAssets;
use App\Services\StoreListing\StoreListings;
use App\Support\ClientTime;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use UnitEnum;

/**
 * Store listing (card 10.9): what the client would like their App Store and Google Play pages to
 * say, optional from start to finish. It is not a Setup step and never holds up "Submit my app":
 * YottoCode publishes the app and writes anything left empty. Texts per language with the
 * "Editing:" switch (card 9.4); optional screenshots per device size and the Google Play feature
 * graphic, checked on upload and kept private; a few plain questions. The client's owner and admins
 * edit it, as the other settings pages; staff read it on the client (ClientStoreListing).
 */
class StoreListing extends Page implements EditsOneLanguageAtATime, HasForms
{
    use EditsInLanguages;
    use InteractsWithForms;

    public const OPTIONAL_NOTE = 'Optional: help us prepare your store page. Anything you leave empty, we\'ll write for you.';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-newspaper';

    /** Card 10.12: in the "Your app" group, after Setup and Progress. */
    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::YOUR_APP;

    protected static ?string $navigationLabel = 'Store listing';

    protected static ?string $title = 'Store listing';

    protected static ?string $slug = 'store-listing';

    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        // Staff open it too, to be sent to the Clients list (as on every client settings page).
        return NavigationGroups::isStaff() || ($user?->tenant instanceof Tenant && StoreListings::mayEdit($user, $user->tenant));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    public function mount(): void
    {
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->fillForm();
    }

    public function getSubheading(): ?string
    {
        return self::OPTIONAL_NOTE;
    }

    protected function getHeaderActions(): array
    {
        return [GuideLink::action(Guide::StoreListing, 'What goes where')];
    }

    /** The signed-in user's client, from the session on every call, never from component state. */
    protected function tenant(): Tenant
    {
        $tenant = auth()->user()?->tenant;

        abort_unless($tenant instanceof Tenant, 403, 'Your account isn\'t linked to a client.');

        return $tenant;
    }

    protected function languagesClient(): ?Tenant
    {
        $tenant = auth()->user()?->tenant;

        return $tenant instanceof Tenant ? $tenant : null;
    }

    private function fillForm(): void
    {
        $this->form->fill([
            ...StoreListings::formState($this->tenant()),
            'uploads' => array_fill_keys(array_column(StoreAssetKind::cases(), 'value'), []),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                View::make('filament.pages.store-listing.updated')
                    ->key('last-updated')
                    ->viewData(fn (): array => ['updated' => $this->lastUpdated()]),

                Section::make('Your app on the stores')
                    ->description('The name and words shoppers read on your App Store and Google Play pages.')
                    ->schema([
                        $this->editingLanguageSwitch(),
                        self::text('name', 'App name on the stores', 'Up to 30 characters, on both stores.'),
                        self::text('subtitle', 'Subtitle', 'App Store only. Up to 30 characters, under the name.'),
                        self::text('short_description', 'Short description', 'Google Play only. Up to 80 characters, the first line shoppers read.'),
                        self::text('description', 'Full description', 'Up to 4,000 characters, on both stores.', multiline: true),
                        self::text('keywords', 'Keywords', 'App Store only. Up to 100 characters: words people search for, separated by commas. Shoppers don\'t see them.'),
                    ]),

                Section::make('Category')
                    ->description('Where your app is listed in each store. Most stores pick Shopping.')
                    ->columns(2)
                    ->schema([
                        Select::make('apple_category')
                            ->label('App Store category')
                            ->options(StoreCategories::APPLE)
                            ->in(array_keys(StoreCategories::APPLE))
                            ->placeholder('Leave it to YottoCode')
                            ->native(false),
                        Select::make('google_category')
                            ->label('Google Play category')
                            ->options(StoreCategories::GOOGLE)
                            ->in(array_keys(StoreCategories::GOOGLE))
                            ->placeholder('Leave it to YottoCode')
                            ->native(false),
                    ]),

                Section::make('Contact and links')
                    ->description('Shown on your store pages. Apple and Google ask for a way to reach you and a privacy policy.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('support_email')
                            ->label('Support email')
                            ->email()
                            ->maxLength(255)
                            ->placeholder('help@yourstore.com'),
                        self::link('support_url', 'Support page', 'https://yourstore.com/contact'),
                        self::link('privacy_url', 'Privacy policy', 'https://yourstore.com/privacy-policy'),
                        self::link('marketing_url', 'Website', 'https://yourstore.com', 'App Store only, optional.'),
                    ]),

                Section::make('A few questions')
                    ->description('Apple and Google ask every app these. Your app already collects what sign-in and orders need; we describe that for you.')
                    ->schema([
                        Radio::make('collects_personal_data')
                            ->label('Does your app collect personal data beyond sign-in and orders?')
                            ->helperText('For example a birthday, a loyalty card number or a photo.')
                            ->boolean('Yes', 'No')
                            ->inline()
                            ->live(),
                        Textarea::make('personal_data_details')
                            ->label('What does it collect, and why?')
                            ->rows(2)
                            ->maxLength(1000)
                            ->visible(fn (Get $get): bool => (bool) $get('collects_personal_data')),
                        Radio::make('has_ads')
                            ->label('Does your app show ads?')
                            ->helperText('Ads from other companies, not your own offers.')
                            ->boolean('Yes', 'No')
                            ->inline(),
                        Radio::make('age_restricted')
                            ->label('Do you sell anything only for adults?')
                            ->helperText('For example alcohol, tobacco or adult products.')
                            ->boolean('Yes', 'No')
                            ->inline()
                            ->live(),
                        Textarea::make('age_restriction_details')
                            ->label('What, and from what age?')
                            ->rows(2)
                            ->maxLength(1000)
                            ->visible(fn (Get $get): bool => (bool) $get('age_restricted')),
                    ]),

                Section::make('Screenshots and feature graphic')
                    ->description('Optional. If you don\'t add any, we make them from your app. Pictures are only seen by you and YottoCode until your store pages go out.')
                    ->schema(array_map(fn (StoreAssetKind $kind): Component => $this->assetField($kind), StoreAssetKind::cases())),
            ]);
    }

    private static function text(string $field, string $label, string $help, bool $multiline = false): LocalizedTextInput
    {
        return LocalizedTextInput::make($field)
            ->label($label)
            ->maxLength(StoreListingModel::MAX[$field])
            ->multiline($multiline)
            ->tenant(fn (): ?Tenant => auth()->user()?->tenant)
            ->configureInputUsing(function (TextInput|Textarea $input) use ($help): TextInput|Textarea {
                $input->helperText($help);

                return $input instanceof Textarea ? $input->rows(8) : $input;
            });
    }

    private static function link(string $field, string $label, string $placeholder, ?string $help = null): TextInput
    {
        return TextInput::make($field)
            ->label($label)
            ->url()
            ->startsWith(['https://'])
            ->validationMessages(['starts_with' => 'Use a secure link that starts with https://.'])
            ->maxLength(255)
            ->placeholder($placeholder)
            ->helperText($help);
    }

    /** One device size: the pictures already there (with Remove), and a box to add more, saved with the page. */
    private function assetField(StoreAssetKind $kind): Component
    {
        return Group::make([
            View::make('filament.pages.store-listing.assets')
                ->key('assets-'.$kind->value)
                ->viewData(fn (): array => [
                    'kind' => $kind,
                    'assets' => $this->assetsByKind()[$kind->value],
                    'removable' => true,
                ]),
            FileUpload::make('uploads.'.$kind->value)
                ->label('Add '.lcfirst($kind === StoreAssetKind::FeatureGraphic ? 'the feature graphic' : $kind->label()))
                ->helperText($kind->sizeHint())
                ->multiple($kind !== StoreAssetKind::FeatureGraphic)
                ->maxFiles($kind->maxFiles())
                ->maxSize(StoreAssetKind::MAX_KB)
                ->acceptedFileTypes(array_keys(StoreListingAssets::TYPES))
                ->rule(new StoreListingImage($kind))
                ->storeFiles(false),
        ])->key('asset-group-'.$kind->value);
    }

    /**
     * The client's pictures by kind, read once per request (the five picture rows share it); forgotten
     * when pictures are added or removed.
     *
     * @var array<string, list<StoreListingAsset>>|null
     */
    private ?array $assetsByKind = null;

    /** @return array<string, list<StoreListingAsset>> */
    private function assetsByKind(): array
    {
        return $this->assetsByKind ??= StoreListingAssets::byKind($this->tenant());
    }

    /** @return array{at: string, by: ?string}|null */
    private function lastUpdated(): ?array
    {
        $listing = StoreListings::of($this->tenant());

        if ($listing?->updated_at === null) {
            return null;
        }

        return [
            'at' => ClientTime::format($listing->updated_at, $this->tenant()->timezoneName()),
            'by' => $listing->editor?->name,
        ];
    }

    public function save(): void
    {
        $tenant = $this->tenant();
        abort_unless(StoreListings::mayEdit(auth()->user(), $tenant), 403);

        if ($tenant->storeResetPending()) {
            Notification::make()->danger()->title('Not saved')
                ->body('Your store is being reset. Reload the page once it has finished.')->send();

            return;
        }

        $state = $this->form->getState();
        $uploads = $this->uploads($state);

        // Room for every new picture is checked before anything is saved.
        foreach ($uploads as $kind => $files) {
            $kind = StoreAssetKind::from($kind);
            $room = StoreListingAssets::room($tenant, $kind);

            if (count($files) > $room) {
                throw ValidationException::withMessages([
                    "data.uploads.{$kind->value}" => sprintf('%s: up to %d. %s', $kind->label(), $kind->maxFiles(), $room === 0 ? 'Remove one to add another.' : "You can add {$room} more."),
                ]);
            }
        }

        $service = app(StoreListings::class);
        $service->save($tenant, auth()->user(), $state);

        $added = 0;

        foreach ($uploads as $kind => $files) {
            try {
                $added += count(StoreListingAssets::add($tenant, StoreAssetKind::from($kind), $files));
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(["data.uploads.{$kind}" => $e->getMessage()]);
            }
        }

        if ($added > 0) {
            $this->assetsByKind = null;
            $service->touched($tenant, auth()->user());
        }

        $this->fillForm();

        Notification::make()
            ->success()
            ->title('Store listing saved')
            ->body('Thanks. We use it when we prepare your store pages, and write anything you left empty.')
            ->send();
    }

    /** Remove one of this client's pictures (never another client's). */
    public function removeAsset(int $id): void
    {
        $tenant = $this->tenant();
        abort_unless(StoreListings::mayEdit(auth()->user(), $tenant), 403);

        $asset = StoreListingAsset::where('tenant_id', $tenant->id)->whereKey($id)->first();

        if ($asset === null) {
            return;
        }

        StoreListingAssets::remove($asset);
        $this->assetsByKind = null;
        app(StoreListings::class)->touched($tenant, auth()->user());

        Notification::make()->success()->title('Picture removed')->send();
    }

    /**
     * The new pictures per kind, from the form state.
     *
     * @return array<string, list<UploadedFile>>
     */
    private function uploads(array $state): array
    {
        $uploads = [];

        foreach (StoreAssetKind::cases() as $kind) {
            $files = array_values(array_filter(Arr::wrap($state['uploads'][$kind->value] ?? []), fn (mixed $file): bool => $file instanceof UploadedFile));

            if ($files !== []) {
                $uploads[$kind->value] = $files;
            }
        }

        return $uploads;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
        ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save')
                        ->keyBindings(['mod+s']),
                ])->key('form-actions'),
            ]);
    }
}
