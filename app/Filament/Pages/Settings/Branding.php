<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Schemas\AppAssetsSettings;
use App\Filament\Schemas\Components\EditorLayout;
use App\Filament\Schemas\NewBuildNotice;
use App\Filament\Schemas\ThemePicker;
use App\Models\Tenant;
use App\Services\Branding\BrandingPreview;
use App\Support\StoredImage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The client's Branding page: one Branding section (name, logo, colors), the app icon and splash
 * (card 6.1), then a collapsed "Industry and template" section to see and, optionally, change the industry
 * (card 3.22). Owners and admins only, like every settings page; editors don't see it.
 *
 * Card 8.6: on the shared editor layout (card 8.5) with the Branding phone beside the form, drawn from
 * what the form holds (before saving) with the sign-up step's drawing (<x-branding-preview>). Each field
 * carries the linked-editing key of the part of the phone it changes.
 */
class Branding extends AppConfigurationPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-paint-brush';

    protected static ?string $navigationLabel = 'Branding';

    protected static ?string $title = 'Branding';

    protected static ?string $slug = 'branding';

    protected static ?int $navigationSort = 1;

    /** Card 10.12: closed after submitting; the "Industry and template" section follows the template step. */
    protected static ?string $setupStep = 'branding';

    public static function fields(): array
    {
        return [
            'basic.app_name',
            'basic.logo',
            'basic.primary_color',
            'basic.secondary_color',
        ];
    }

    /** Card 8.6: where the app shows the logo (in its own colours), for the logo field on both Branding pages. */
    public const LOGO_HINT = 'Shown at the top of the sign-in screen and the account tab. A PNG with a transparent background looks best.';

    /** Card 6.1: the icon and splash live on the client, not in the app config the app reads. */
    private const APP_ASSET_FIELDS = ['app_icon', 'app_splash', 'app_splash_color'];

    protected function prepareForForm(array $config): array
    {
        return [...$config, ...$this->tenant()->only(self::APP_ASSET_FIELDS)];
    }

    /** Card 6.1: only a new upload or the client's own stored image is accepted (no other path). */
    protected function prepareForStorage(array $state): array
    {
        AppAssetsSettings::assertOwnPaths($this->tenant(), $state);

        return $state;
    }

    protected function afterSave(array $state): void
    {
        $values = [];

        foreach (self::APP_ASSET_FIELDS as $field) {
            $value = $state[$field] ?? null;
            $values[$field] = is_string($value) && $value !== '' ? $value : null;
        }

        // A replaced icon or splash file is removed by the Tenant model (cards 5.1, 8.2).
        $this->tenant()->forceFill($values)->save();
    }

    protected function savedMessage(): string
    {
        return 'Branding saved';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                // Card 10.12: closed after submitting, or reopened by YottoCode.
                $this->setupStepNotice(),

                // Card 10.3: the app name, icon and splash go into the app build.
                NewBuildNotice::make(fn (): Tenant => $this->tenant()),

                Section::make('Branding')
                    ->description('The name, logo and colors shoppers see.')
                    ->columns(2)
                    ->schema([
                        self::linked(TextInput::make('basic.app_name'), BrandingPreview::PART_APP_NAME)
                            ->label('App name')
                            ->maxLength(255)
                            ->required()
                            ->placeholder('e.g., My Store')
                            ->live(debounce: 400),

                        self::linked(MissingUpload::apply(FileUpload::make('basic.logo')), BrandingPreview::PART_LOGO)
                            ->label('Logo')
                            ->helperText(self::LOGO_HINT)
                            ->image()
                            ->disk('public')
                            ->directory('app-settings')
                            ->live()
                            ->columnSpanFull(),

                        self::linked(ColorPicker::make('basic.primary_color'), BrandingPreview::PART_PRIMARY)
                            ->label('Primary color')
                            ->placeholder('#000000')
                            ->live(),

                        self::linked(ColorPicker::make('basic.secondary_color'), BrandingPreview::PART_SECONDARY)
                            ->label('Secondary color')
                            ->placeholder('#ffffff')
                            ->live(),
                    ]),

                Section::make('App icon and splash screen')
                    ->key('app-assets')
                    ->description('The icon on the phone\'s home screen and the image shown while your app opens. We use them when we build your app.')
                    ->columns(2)
                    ->schema(array_map(
                        fn (Component|Field $field): Component|Field => $field instanceof Field
                            ? self::linked($field, $field->getName() === 'app_icon' ? BrandingPreview::PART_ICON : BrandingPreview::PART_SPLASH)->live()
                            : $field,
                        AppAssetsSettings::fields(fn (): string => $this->tenant()->appAssetsFolder()),
                    )),

                // Resolved from the session on every call, never from component state.
                ThemePicker::forClient(fn (): ?Tenant => auth()->user()?->tenant),
            ]);
    }

    /** Card 8.6: the form beside the Branding phone, with Save (and Preview on small screens) at the top. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EditorLayout::make(
                form: [$this->getFormContentComponent()],
                preview: [
                    ViewComponent::make('filament.pages.branding.preview')
                        ->viewData(fn (): array => ['preview' => $this->preview()]),
                ],
            )->previewLabel('Preview of your app'),
        ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->header([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save')
                        ->keyBindings(['mod+s'])
                        // Card 10.12: nothing to save while Branding is closed.
                        ->hidden(fn (): bool => $this->setupStepClosed()),
                    EditorLayout::previewAction(),
                ])
                    ->key('form-actions')
                    ->extraAttributes(['class' => 'yc-editor-bar']),
            ]);
    }

    /**
     * What the phone draws: the form's current values (unsaved), with uploads shown from their
     * temporary files. A stored path is only drawn when it is the client's own (as on save).
     *
     * @return array<string, mixed>
     */
    protected function preview(): array
    {
        $tenant = $this->tenant();
        $state = $this->data ?? [];
        $basic = is_array($state['basic'] ?? null) ? $state['basic'] : [];
        $savedLogo = $this->configuration()->config['basic']['logo'] ?? null;

        return app(BrandingPreview::class)->build($tenant, [
            'app_name' => is_string($basic['app_name'] ?? null) ? $basic['app_name'] : null,
            'logo' => self::uploadUrl($basic['logo'] ?? null, fn (string $path): bool => $path === $savedLogo || StoredImage::isUrl($path)),
            'primary_color' => $basic['primary_color'] ?? null,
            'secondary_color' => $basic['secondary_color'] ?? null,
            'icon' => self::uploadUrl($state['app_icon'] ?? null, fn (string $path): bool => $path === $tenant->getOriginal('app_icon') || $tenant->ownsAppAsset($path)),
            'splash' => self::uploadUrl($state['app_splash'] ?? null, fn (string $path): bool => $path === $tenant->getOriginal('app_splash') || $tenant->ownsAppAsset($path)),
            'splash_color' => $state['app_splash_color'] ?? null,
        ]);
    }

    /**
     * The address to draw an upload field's value at: a new upload's temporary preview, or a stored
     * path the field may hold.
     *
     * @param  \Closure(string): bool  $allowed
     */
    private static function uploadUrl(mixed $state, \Closure $allowed): ?string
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

            if (is_string($value) && $value !== '' && $allowed($value)) {
                return StoredImage::url($value);
            }
        }

        return null;
    }

    /**
     * Card 8.5 linked editing: the field and the part of the phone it changes share a key; hovering the
     * field outlines the part too.
     *
     * @template T of Field
     *
     * @param  T  $field
     * @return T
     */
    private static function linked(Field $field, string $part): Field
    {
        return $field->extraFieldWrapperAttributes(['data-yc-part' => $part, 'data-yc-hover' => true], merge: true);
    }
}
