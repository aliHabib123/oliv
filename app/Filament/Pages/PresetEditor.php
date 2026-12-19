<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\Presets\PresetResource;
use App\Filament\Schemas\Components\EditorLayout;
use App\Models\Preset;
use BackedEnum;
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
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

class PresetEditor extends Page implements HasForms
{
    use InteractsWithForms;
    use RemembersMissingUploads;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::CONTENT_LIBRARY;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Preset editor';

    protected static ?string $title = 'Preset editor';

    protected static ?string $slug = 'preset-editor';

    protected static bool $shouldRegisterNavigation = false;

    public ?int $presetId = null;

    public ?string $presetName = null;

    public ?string $themeName = null;

    /** Folder of sample product images for the preview (public/img/template-preview/<key>). */
    public ?string $sampleSet = null;

    public ?string $style = null;

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super_admin');
    }

    public function getView(): string
    {
        return 'filament.pages.preset-editor';
    }

    public function mount(?int $preset = null)
    {
        // ?template= is the pre-2.3 parameter; old bookmarks redirect here with it.
        $preset ??= request()->integer('preset') ?: request()->integer('template') ?: null;

        if (! $preset) {
            Notification::make()
                ->title('Choose a preset to edit')
                ->warning()
                ->send();

            return $this->redirect(PresetResource::getUrl());
        }

        $this->presetId = $preset;
        $record = Preset::with('theme')->find($preset);

        if (! $record) {
            Notification::make()
                ->title('Preset not found')
                ->danger()
                ->send();

            return $this->redirect(PresetResource::getUrl());
        }

        $this->presetName = $record->name;
        $this->themeName = $record->theme?->name;
        $this->sampleSet = $record->theme?->key;
        $this->style = $record->style;

        $this->form->fill([
            'layout_data' => $record->blocks() ?? [],
        ]);
    }

    public function save(): void
    {
        if (! $this->presetId) {
            Notification::make()
                ->title('No preset selected')
                ->danger()
                ->send();

            return;
        }

        $preset = Preset::find($this->presetId);

        if (! $preset) {
            Notification::make()
                ->title('Preset not found')
                ->danger()
                ->send();

            return;
        }

        $state = $this->form->getState();
        $layout = $state['layout_data'] ?? [];

        // Builders keep keys no field owns: never store a missing-image mark.
        $layout = is_array($layout) ? MissingUpload::withoutMarks($layout) : [];

        $preset->update([
            'layout_json' => json_encode($layout),
        ]);

        Notification::make()
            ->title('Preset saved')
            ->success()
            ->send();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->schema([
                Forms\Components\Builder::make('layout_data')
                    ->label('Preset content')
                    ->addActionLabel('Add section')
                    ->hiddenLabel()
                    // Card 8.5: one section open at a time; each item's key links it to its part of the phone
                    // (data-yc-part="section-<item key>", see home-tab-preview).
                    ->collapsible()
                    ->collapsed(EditorLayout::onlyFirstItemOpen())
                    ->extraAttributes(['data-yc-part-items' => 'section-'])
                    ->live(onBlur: false)
                    ->afterStateUpdated(function (): void {
                        $this->dispatch('preview-updated', data: $this->data['layout_data'] ?? []);
                        $this->dispatch('preview-updating');
                    })
                    ->blocks([
                        Forms\Components\Builder\Block::make('banner')
                            ->label('Banner')
                            ->schema([
                                Grid::make(2)->schema([
                                    Forms\Components\TextInput::make('title')
                                        ->label('Badge Text')
                                        ->maxLength(255)
                                        ->default('SALE'),

                                    Forms\Components\TextInput::make('subtitle')
                                        ->label('Subtitle')
                                        ->maxLength(255)
                                        ->default('New Collection')
                                        ->hidden(),
                                ]),

                                MissingUpload::apply(Forms\Components\FileUpload::make('image_url'))
                                    ->label('Image')
                                    ->image()
                                    ->disk('public')
                                    ->directory('home-layout')
                                    ->columnSpanFull(),

                                Forms\Components\TextInput::make('cta_label')
                                    ->label('CTA label')
                                    ->maxLength(255)
                                    ->default('')
                                    ->hidden(),

                                Grid::make(2)
                                    ->schema([
                                        Forms\Components\Select::make('cta_target_type')
                                            ->label('CTA target type')
                                            ->options([
                                                'none' => 'None',
                                                'product' => 'Product',
                                                'brand' => 'Brand',
                                                'category' => 'Category',
                                                'url' => 'URL',
                                            ])
                                            ->default('none')
                                            ->disabled()
                                            ->hidden(),

                                        Forms\Components\TextInput::make('cta_target_id')
                                            ->label('CTA target ID')
                                            ->maxLength(255)
                                            ->disabled()
                                            ->hidden(),
                                    ]),

                                Forms\Components\TextInput::make('cta_target_url')
                                    ->label('CTA target URL')
                                    ->maxLength(2048)
                                    ->disabled()
                                    ->hidden(),
                            ]),

                        Forms\Components\Builder\Block::make('mini_banner')
                            ->label('Mini banner')
                            ->schema([
                                MissingUpload::apply(Forms\Components\FileUpload::make('image_url'))
                                    ->label('Image')
                                    ->image()
                                    ->disk('public')
                                    ->directory('home-layout')
                                    ->columnSpanFull(),
                                Forms\Components\TextInput::make('url')
                                    ->label('URL (optional)')
                                    ->maxLength(2048)
                                    ->default('')
                                    ->hidden(),
                            ]),

                        Forms\Components\Builder\Block::make('promo_card')
                            ->label('Promo card')
                            ->schema([
                                MissingUpload::apply(Forms\Components\FileUpload::make('image_url'))
                                    ->label('Image')
                                    ->image()
                                    ->disk('public')
                                    ->directory('home-layout')
                                    ->columnSpanFull(),
                                Forms\Components\TextInput::make('title')
                                    ->label('Title')
                                    ->maxLength(255)
                                    ->default('Exclusive Deals'),
                                Forms\Components\Textarea::make('text')
                                    ->label('Text')
                                    ->maxLength(1000)
                                    ->rows(3)
                                    ->default('Discover the latest styles curated for you.'),
                                Forms\Components\TextInput::make('cta_label')
                                    ->label('CTA label')
                                    ->maxLength(255)
                                    ->default('')
                                    ->hidden(),

                                Forms\Components\Select::make('cta_target_type')
                                    ->label('CTA target type')
                                    ->options([
                                        'none' => 'None',
                                        'brand' => 'Brand',
                                        'category' => 'Category',
                                    ])
                                    ->default('none')
                                    ->disabled()
                                    ->hidden(),

                                Forms\Components\TextInput::make('cta_target_id')
                                    ->label('CTA target ID')
                                    ->maxLength(255)
                                    ->disabled()
                                    ->hidden(),
                            ]),

                        Forms\Components\Builder\Block::make('category_grid')
                            ->label('Category grid')
                            ->schema([
                                Forms\Components\TextInput::make('title')
                                    ->label('Title')
                                    ->maxLength(255)
                                    ->default('Shop by category'),
                                Forms\Components\Repeater::make('categories')
                                    ->label('Categories')
                                    ->schema([
                                        MissingUpload::apply(Forms\Components\FileUpload::make('image_url'))
                                            ->label('Image')
                                            ->image()
                                            ->disk('public')
                                            ->directory('home-layout')
                                            ->columnSpanFull(),
                                        Forms\Components\TextInput::make('title')
                                            ->label('Title')
                                            ->maxLength(255)
                                            ->default('Category'),
                                        Forms\Components\TextInput::make('category_id')
                                            ->label('Category ID (optional)')
                                            ->maxLength(255)
                                            ->default('')
                                            ->hidden(),
                                    ])
                                    ->default([
                                        ['title' => 'Women', 'image_url' => ''],
                                        ['title' => 'Men', 'image_url' => ''],
                                        ['title' => 'Kids', 'image_url' => ''],
                                        ['title' => 'Accessories', 'image_url' => ''],
                                    ])
                                    ->columns(2)
                                    ->collapsible(),
                            ]),

                        Forms\Components\Builder\Block::make('new_releases')
                            ->label('New Releases')
                            ->schema([
                                Forms\Components\TextInput::make('title')
                                    ->label('Title')
                                    ->maxLength(255)
                                    ->default('New Arrivals'),
                                Forms\Components\TextInput::make('limit')
                                    ->label('Number of products to show')
                                    ->numeric()
                                    ->minValue(1)
                                    ->maxValue(50)
                                    ->default(10)
                                    ->helperText('Flutter app will fetch the latest products from Shopify')
                                    ->hidden(),
                            ]),

                        Forms\Components\Builder\Block::make('product_list')
                            ->label('Product List')
                            ->schema([
                                Forms\Components\TextInput::make('title')
                                    ->label('Title')
                                    ->maxLength(255)
                                    ->default('Featured products'),
                                Forms\Components\Repeater::make('products')
                                    ->label('Products (sample placeholders)')
                                    ->schema([
                                        Forms\Components\TextInput::make('product_id')
                                            ->label('Product ID (optional)')
                                            ->maxLength(255)
                                            ->default('')
                                            ->hidden(),
                                    ])
                                    ->default([])
                                    ->hidden(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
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
        ];
    }

    protected function getSaveFormAction(): Action
    {
        return Action::make('save')
            ->label('Save')
            ->submit('save')
            ->keyBindings(['mod+s']);
    }
}
