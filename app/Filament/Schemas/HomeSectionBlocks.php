<?php

namespace App\Filament\Schemas;

use App\Filament\Forms\Components\CountryPicker;
use App\Filament\Forms\Components\LanguagePictures;
use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Forms\Components\SectionImageUpload;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\CountryTargeting;
use App\Services\EditingLanguage;
use App\Services\Home\CatalogLookup;
use App\Services\Home\GridSourceResolver;
use App\Services\Home\HomeStoreHealth;
use App\Services\Home\SectionValidator;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The Home screen editor's section types, one Builder block each, built from the
 * section schemas in contracts/sections/v1 and limited to what the client's theme
 * allows (block caps = theme caps).
 *
 * Block state is {id, visible, props}; HomeScreen wraps it in the section envelope.
 */
class HomeSectionBlocks
{
    public const ICONS = [
        'announcement_bar' => 'heroicon-o-megaphone',
        'hero' => 'heroicon-o-photo',
        'shop_by_category' => 'heroicon-o-squares-2x2',
        'shop_by_brand' => 'heroicon-o-tag',
        'product_rail' => 'heroicon-o-shopping-bag',
        'promo_banner' => 'heroicon-o-sparkles',
        'banner_pair' => 'heroicon-o-view-columns',
        'tile_rail' => 'heroicon-o-rectangle-group',
        'banner_grid' => 'heroicon-o-squares-plus',
    ];

    /**
     * Card 8.8: the "Add section" gallery, in groups, with a line on what each type is for. Only the types the
     * client's theme allows are shown (BuildsSections::sectionGallery()); pictures: filament/section-builder/thumb.blade.php.
     */
    public const GALLERY = [
        'Banners' => [
            'hero' => 'Big pictures at the top that slide, each with a button.',
            'promo_banner' => 'One wide picture with a title and a link.',
            'banner_pair' => 'Two pictures side by side.',
            'banner_grid' => 'Pictures in rows of one, two or three.',
            'tile_rail' => 'A row of tall pictures shoppers scroll sideways.',
        ],
        'Products' => [
            'product_rail' => 'A row of products: your newest, a collection or your own picks.',
        ],
        'Categories' => [
            'shop_by_category' => 'Tiles that open your categories.',
            'shop_by_brand' => 'Logos that open your brands.',
        ],
        'Text' => [
            'announcement_bar' => 'A short line at the very top, like free delivery.',
        ],
    ];

    /** Theme image ratio each section type's images are shown at. */
    public const RATIOS = [
        'hero' => 'hero',
        'promo_banner' => 'banner',
        'banner_pair' => 'banner_half',
        'shop_by_category' => 'tile',
        'shop_by_brand' => 'logo',
        'tile_rail' => 'tile_portrait',
    ];

    /** banner_grid: theme ratio name by the number of banners in a row. */
    public const BANNER_GRID_RATIOS = [1 => 'banner_strip', 2 => 'banner_half', 3 => 'banner_third'];

    /** Card 8.17: pictures in section fields are shown small (pixels high). */
    public const IMAGE_PREVIEW_HEIGHT = 120;

    private ?CatalogLookup $lookup = null;

    public function __construct(private Theme $theme, private Tenant $tenant) {}

    /**
     * @param  list<string>  $except  section types left out (landing pages have no hero or announcement bar)
     * @return list<Block>
     */
    public function blocks(array $except = []): array
    {
        $blocks = [];

        foreach ($this->theme->toContract()['allowed_sections'] as $allowed) {
            if (in_array($allowed['type'], $except, true)) {
                continue;
            }

            $fields = $this->props($allowed['type']);

            if ($fields === null) {
                continue;
            }

            $blocks[] = Block::make($allowed['type'])
                ->label(fn (?array $state, Block $component): Htmlable => $this->blockLabel($allowed['type'], $state, EditingLanguage::of($component)))
                ->icon(self::ICONS[$allowed['type']] ?? 'heroicon-o-square-3-stack-3d')
                ->maxItems($allowed['max'])
                ->schema([
                    Hidden::make('id')
                        ->default(fn (): string => self::newId())
                        // Card 8.5 linked editing: this section's fields and its part of the phone share the key.
                        ->extraAttributes(fn (?string $state): array => filled($state) ? ['data-yc-part' => 'section-'.$state] : []),
                    // Card 8.17: shown or hidden is set only by the eye in the section's row
                    // (BuildsSections::toggleSectionVisibleAction()); the field just carries the value.
                    Hidden::make('visible')
                        ->default(true)
                        ->dehydrateStateUsing(fn (mixed $state): bool => $state !== false),
                    $this->schedule(),
                    // Card 9.3: the countries it shows in, under the schedule line.
                    CountryPicker::make($this->tenant),
                    Group::make($fields)->statePath('props'),
                ]);
        }

        return $blocks;
    }

    /**
     * Card 8.17: when shoppers see the section, as one line ("Shown: always · Change"). Change opens two small
     * date-time fields in place, with the time zone on one line. Optional start and end, typed in the client's
     * time zone and stored in UTC (contract `schedule`); both empty means always. A field with an error keeps
     * the fields open (theme.css).
     */
    private function schedule(): Group
    {
        return Group::make([
            Text::make(fn (Get $get, Text $component): Htmlable => $this->scheduleLine(
                $get('starts_at'),
                $get('ends_at'),
                (string) $component->getContainer()->getStatePath(),
            )),
            Group::make([
                $this->dateTime('starts_at')
                    ->label('From')
                    ->placeholder('Right away')
                    ->live(),
                $this->dateTime('ends_at')
                    ->label('Until')
                    ->placeholder('No end')
                    ->live(),
                Text::make($this->timezoneHint())
                    ->extraAttributes(['class' => 'yc-schedule-zone'])
                    ->columnSpanFull(),
            ])
                ->columns(2)
                ->extraAttributes(['class' => 'yc-schedule-fields', 'data-yc-schedule-fields' => '']),
        ])
            ->statePath('schedule')
            ->extraAttributes([
                'class' => 'yc-schedule',
                'x-data' => '{ open: false }',
                'x-bind:class' => "{ 'yc-schedule-open': open }",
            ]);
    }

    /**
     * "Shown: always", "Shown: from 12 Jan, 09:00", "Shown: 12 Jan, 09:00 – 20 Jan, 18:00", in the client's time
     * zone, with Change (opens the fields) and, when there is a schedule, Show always (clears both times).
     */
    private function scheduleLine(mixed $startsAt, mixed $endsAt, string $statePath): Htmlable
    {
        $timezone = $this->tenant->timezoneName();
        $show = function (mixed $value) use ($timezone): ?string {
            $at = ClientTime::parse(ClientTime::toUtc($value, $timezone))?->timezone($timezone);

            return $at?->format($at->year === Carbon::now($timezone)->year ? 'j M, H:i' : 'j M Y, H:i');
        };
        $from = $show($startsAt);
        $until = $show($endsAt);

        $when = match (true) {
            $from !== null && $until !== null => $from.' – '.$until,
            $from !== null => 'from '.$from,
            $until !== null => 'until '.$until,
            default => 'always',
        };

        return new HtmlString(view('filament.section-builder.schedule-line', [
            'when' => $when,
            'scheduled' => $from !== null || $until !== null,
            'statePath' => $statePath,
        ])->render());
    }

    /**
     * A date and time picker in the client's time zone whose saved value is the contract's UTC string.
     */
    private function dateTime(string $name): DateTimePicker
    {
        return DateTimePicker::make($name)
            ->seconds(false)
            ->native(false)
            ->timezone($this->tenant->timezoneName())
            ->format(ClientTime::UTC_FORMAT);
    }

    /** "Times in Dubai (GMT+4)." */
    private function timezoneHint(): string
    {
        return 'Times in '.ClientTime::label($this->tenant->timezoneName()).'.';
    }

    /**
     * "Scheduled" before the start, "Ended" after the end, null otherwise. $schedule is the block's
     * state: editor values in the client's zone, or stored UTC strings.
     *
     * @param  array<string, mixed>|null  $schedule
     */
    public static function scheduleStatus(?array $schedule, string $timezone, ?Carbon $now = null): ?string
    {
        $now ??= Carbon::now();
        $startsAt = ClientTime::parse(ClientTime::toUtc($schedule['starts_at'] ?? null, $timezone));
        $endsAt = ClientTime::parse(ClientTime::toUtc($schedule['ends_at'] ?? null, $timezone));

        return match (true) {
            $endsAt !== null && $endsAt->lte($now) => 'Ended',
            $startsAt !== null && $startsAt->gt($now) => 'Scheduled',
            default => null,
        };
    }

    public static function newId(): string
    {
        return 'sec_'.Str::lower(Str::random(12));
    }

    /**
     * @return list<Component>|null null when the editor has no form for this type yet
     */
    private function props(string $type): ?array
    {
        return match ($type) {
            'announcement_bar' => [
                $this->itemRows(Repeater::make('messages')
                    ->label('Messages')
                    ->schema([
                        $this->text('text')->label('Message')->required()->maxLength(120),
                        $this->link(),
                    ])
                    ->minItems(1)
                    ->maxItems(5)
                    ->defaultItems(1)
                    ->addActionLabel('Add message')
                    ->required(),
                    'Message',
                    fn (array $state): ?string => $this->pick($state['text'] ?? null),
                ),
                $this->seconds('rotate_seconds', 'Seconds per message', 2, 30, 'Used when there is more than one message. Leave empty to use the default.'),
            ],
            'hero' => [
                $this->itemRows(Repeater::make('slides')
                    ->label('Slides')
                    ->schema([
                        $this->image('hero')->required(),
                        ...$this->languagePictures('hero'),
                        $this->text('badge')->label('Badge'),
                        $this->text('title')->label('Title'),
                        $this->text('subtitle')->label('Subtitle'),
                        $this->text('cta_label')->label('Button label'),
                        $this->link(),
                    ])
                    ->minItems(1)
                    ->maxItems(10)
                    ->defaultItems(1)
                    ->addActionLabel('Add slide')
                    ->required(),
                    'Slide',
                    fn (array $state): ?string => $this->pick($state['title'] ?? null) ?? $this->pick($state['badge'] ?? null),
                ),
                $this->seconds('autoplay_seconds', 'Seconds per slide', 0, 30, '0 turns off autoplay. Leave empty to use the default.'),
                $this->choice('style', 'Slide style', ['full' => 'Full width', 'peek' => 'Inset, with the next slide peeking in'], 'Full width'),
            ],
            'product_rail' => [
                $this->text('title')->label('Title'),
                $this->productSource(),
                TextInput::make('limit')
                    ->label('Products to show')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(50)
                    ->default(10)
                    ->required()
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? (int) $state : null),
                $this->link('see_all')->typeLabel('“See all” opens'),
                $this->choice('layout', 'Product style', ['card' => 'Product cards', 'compact' => 'Compact, with an add button'], 'Product cards'),
                $this->dateTime('countdown_ends_at')
                    ->label('Deal ends at (shows a countdown)')
                    ->helperText('Optional. The countdown disappears when it reaches zero; the row stays. '.$this->timezoneHint()),
                ...($this->themeHasColor('sale_surface') ? [
                    $this->choice('background', 'Background', ['default' => 'Normal', 'sale_surface' => 'Deals band'], 'Normal'),
                ] : []),
            ],
            'promo_banner' => [
                $this->image('promo_banner')->required(),
                ...$this->languagePictures('promo_banner'),
                $this->text('title')->label('Title'),
                $this->text('text')->label('Text')->multiline()->maxLength(500),
                $this->text('cta_label')->label('Button label'),
                $this->link(),
            ],
            'banner_pair' => [
                $this->itemRows(Repeater::make('items')
                    ->label('Banners')
                    ->schema([
                        $this->image('banner_pair')->required(),
                        ...$this->languagePictures('banner_pair'),
                        $this->text('title')->label('Title'),
                        $this->link(),
                    ])
                    ->minItems(2)
                    ->maxItems(2)
                    ->defaultItems(2)
                    ->addable(false)
                    ->deletable(false)
                    ->helperText('The first banner sits on the left in left-to-right languages and on the right in right-to-left ones.')
                    ->required(),
                    'Banner',
                    fn (array $state): ?string => $this->pick($state['title'] ?? null),
                ),
            ],
            'shop_by_category' => [
                ...$this->tiles('shop_by_category', ['category', 'collection'], 'Add category'),
                $this->choice('layout', 'Layout', ['carousel' => 'One row that scrolls', 'grid' => 'Grid'], 'One row that scrolls'),
                Select::make('columns')
                    ->label('Tiles per row')
                    ->options([3 => '3', 4 => '4'])
                    ->placeholder('4')
                    ->native(false)
                    ->dehydrateStateUsing(fn ($state): ?int => filled($state) ? (int) $state : null)
                    ->visible(fn (Get $get): bool => $get('layout') === 'grid'),
                Toggle::make('show_view_all')
                    ->label('Add a “View all” tile')
                    ->helperText('Opens the Categories tab in the app.')
                    ->dehydrateStateUsing(fn ($state): ?bool => $state ? true : null),
            ],
            'shop_by_brand' => $this->tiles('shop_by_brand', ['brand'], 'Add brand'),
            'tile_rail' => [
                $this->text('title')->label('Title'),
                $this->link('see_all')->typeLabel('“See all” opens'),
                $this->choice('label_style', 'Tile names', ['below' => 'Below the image', 'bar' => 'On a bar over the image', 'none' => 'Don’t show'], 'Below the image'),
                $this->itemRows(Repeater::make('items')
                    ->label('Tiles')
                    ->schema([
                        $this->image('tile_rail')->required(),
                        ...$this->languagePictures('tile_rail'),
                        $this->text('title')->label('Name shown'),
                        $this->link()->required(),
                    ])
                    ->minItems(1)
                    ->maxItems(20)
                    ->defaultItems(1)
                    ->addActionLabel('Add tile')
                    ->required(),
                    'Tile',
                    fn (array $state): ?string => $this->pick($state['title'] ?? null),
                ),
            ],
            'banner_grid' => [
                $this->text('title')->label('Title'),
                $this->link('see_all')->typeLabel('“See all” opens'),
                $this->choice('gap', 'Space between banners', ['none' => 'None', 'xs' => 'Very small', 'sm' => 'Small', 'md' => 'Medium'], 'Small'),
                $this->itemRows(Repeater::make('rows')
                    ->label('Rows')
                    ->schema([
                        $this->itemRows(Repeater::make('items')
                            ->label('Banners in this row')
                            ->schema([
                                $this->bannerGridImage('image')->required(),
                                // A picture per language sits one level down (image_by_language), so its row is one further up.
                                ...LanguagePictures::make($this->tenant, fn (string $code): SectionImageUpload => $this->bannerGridImage($code, 1)),
                                $this->text('title')->label('Title'),
                                $this->link(),
                                TextInput::make('flex')
                                    ->label('Width share')
                                    ->helperText('Optional. E.g. 2 and 3 make a 40% and a 60% banner. Leave empty for equal widths.')
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(12)
                                    ->dehydrateStateUsing(fn ($state) => filled($state) ? (int) $state : null),
                            ])
                            ->minItems(1)
                            ->maxItems(3)
                            ->defaultItems(1)
                            ->addActionLabel('Add banner to this row')
                            ->helperText('1 banner: a wide strip. 2: half width each. 3: a third each. The crop follows the number of banners.')
                            ->live()
                            ->required(),
                            'Banner',
                            fn (array $state): ?string => $this->pick($state['title'] ?? null),
                        ),
                    ])
                    ->minItems(1)
                    ->maxItems(6)
                    ->defaultItems(1)
                    ->addActionLabel('Add row')
                    ->required(),
                    'Row',
                    fn (array $state, int $position): string => 'Row '.$position.' · '.self::countOf('banner', $state['items'] ?? null),
                ),
            ],
            default => null,
        };
    }

    /**
     * Card 8.17: a list inside a section (messages, slides, banners, tiles, rows) as compact rows like the section
     * rows: the item's title (from $title, given the item's state and its place from 1), else "Slide 2"; drag or Move up / Move down to reorder (keyboard); delete; open.
     * Every row starts closed except the first empty one (a section just added opens its first item) and one is open at a
     * time (public/js/editor-layout.js); an item just added opens. Styles: .yc-item-list in the admin theme.
     *
     * @param  Closure(array<string, mixed>, int): ?string  $title
     */
    private function itemRows(Repeater $repeater, string $noun, Closure $title): Repeater
    {
        return $repeater
            ->collapsible()
            ->collapsed(function (?Schema $item, Repeater $component): bool {
                if ($item === null) {
                    return true;
                }

                // The first item still empty opens (a section just added opens Slide 1, Banner 1); the rest are closed.
                foreach ((array) $component->getRawState() as $key => $state) {
                    if (self::isEmptyItem((array) $state)) {
                        return ! str_ends_with((string) $item->getStatePath(), '.'.$key);
                    }
                }

                return true;
            })
            ->reorderableWithDragAndDrop()
            ->reorderableWithButtons()
            ->cloneable(false)
            ->itemLabel(function (string $key, array $state, Repeater $component) use ($noun, $title): Htmlable {
                $at = array_search($key, array_keys((array) $component->getRawState()), true);
                $position = $at === false ? 1 : $at + 1;
                $label = $title($state, $position);
                $label = is_string($label) && trim($label) !== '' ? Str::limit(trim($label), 60) : $noun.' '.$position;

                return new HtmlString(e($label).$this->missingDot($state, EditingLanguage::of($component)));
            })
            ->collapseAllAction(fn (Action $action): Action => $action->hidden())
            ->expandAllAction(fn (Action $action): Action => $action->hidden())
            ->extraAttributes(['class' => 'yc-item-list']);
    }

    /** "2 banners" */
    private static function countOf(string $word, mixed $list): string
    {
        $n = is_array($list) ? count($list) : 0;

        return $n.' '.Str::plural($word, $n);
    }

    /** Whether a list item holds nothing yet (every value empty, at any depth). */
    private static function isEmptyItem(array $state): bool
    {
        foreach ($state as $value) {
            if (is_array($value) ? ! self::isEmptyItem($value) : filled($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Category and brand grids: picked items, filled from the store, or both (sections v1.2 source).
     *
     * @param  list<string>  $linkTypes
     * @return list<Component>
     */
    private function tiles(string $type, array $linkTypes, string $addLabel): array
    {
        $brands = $type === 'shop_by_brand';
        $auto = $brands ? 'brands' : 'menu';
        $sourceType = fn (Get $get): string => $get('source.type') ?: 'manual';

        return [
            $this->text('title')->label('Title'),

            Group::make([
                Select::make('type')
                    ->label($brands ? 'Brands shown' : 'Categories shown')
                    ->options($brands
                        ? ['manual' => 'Brands I pick', 'brands' => 'All my brands', 'mixed' => 'Brands I pick, then more from my store']
                        : ['manual' => 'Categories I pick', 'menu' => 'Categories from my store menu', 'mixed' => 'Categories I pick, then more from my menu'])
                    ->default('manual')
                    ->placeholder($brands ? 'Brands I pick' : 'Categories I pick')
                    ->selectablePlaceholder(false)
                    ->native(false)
                    ->live(),

                ...($brands ? [] : [
                    Select::make('parent')
                        ->label('From the menu')
                        ->placeholder('Top-level categories')
                        ->options(fn (): array => $this->lookup()->parentCategories())
                        ->getOptionLabelUsing(fn ($value): string => $this->lookup()->label('category', is_string($value) ? $value : null) ?? 'No longer in your menu')
                        ->helperText('Or show the categories under one of them.')
                        ->native(false)
                        ->live()
                        ->visible(fn (Get $get): bool => in_array($get('type'), ['menu', 'mixed'], true)),
                ]),

                TextInput::make('limit')
                    ->label('How many to show')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(GridSourceResolver::MAX_ITEMS)
                    ->placeholder('All (up to 24)')
                    ->required(fn (Get $get): bool => $get('type') === 'mixed')
                    ->live(onBlur: true)
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? (int) $state : null)
                    ->visible(fn (Get $get): bool => in_array($get('type'), [$auto, 'mixed'], true)),
            ])
                ->statePath('source')
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->mutateDehydratedStateUsing(fn (?array $state): ?array => self::gridSourceToContract($state)),

            Text::make(fn (Get $get): string => $this->resolvedCount($type, $get))
                ->color('gray')
                ->visible(fn (Get $get): bool => $sourceType($get) !== 'manual'),

            $this->itemRows(Repeater::make('items')
                ->label(fn (Get $get): string => $sourceType($get) === 'mixed'
                    ? ($brands ? 'Brands shown first' : 'Categories shown first')
                    : ($brands ? 'Brands' : 'Categories'))
                ->schema([
                    $this->link()->types($linkTypes)->required()->typeLabel('Opens'),
                    $this->text('title')->label('Name shown')->required(),
                    $this->image($type)->label('Image (optional)'),
                ])
                ->minItems(fn (Get $get): int => $sourceType($get) === 'manual' ? 1 : 0)
                ->maxItems(GridSourceResolver::MAX_ITEMS)
                ->defaultItems(1)
                ->addActionLabel($addLabel)
                ->required(fn (Get $get): bool => $sourceType($get) === 'manual')
                ->live()
                ->visible(fn (Get $get): bool => $sourceType($get) !== $auto),
                $brands ? 'Brand' : 'Category',
                fn (array $state): ?string => $this->pick($state['title'] ?? null),
            ),
        ];
    }

    /**
     * Grid source state to the contract: null for manual (the default), else {type, parent?, limit?}.
     *
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    public static function gridSourceToContract(?array $state): ?array
    {
        $type = $state['type'] ?? 'manual';

        if (! in_array($type, GridSourceResolver::AUTO_SOURCES, true)) {
            return null;
        }

        return array_filter([
            'type' => $type,
            'parent' => is_string($state['parent'] ?? null) && $state['parent'] !== '' ? $state['parent'] : null,
            'limit' => filled($state['limit'] ?? null) ? (int) $state['limit'] : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * "Shows 8 categories right now", from the store as the app would get it.
     */
    private function resolvedCount(string $type, Get $get): string
    {
        $items = [];

        foreach ((array) ($get('items') ?? []) as $item) {
            if (is_array($item) && ($link = LinkPicker::toContract($item['link'] ?? null))) {
                $items[] = ['link' => $link, 'title' => [$this->tenant->defaultLanguage() => 'item']];
            }
        }

        $count = count(app(GridSourceResolver::class)->items([
            'id' => 'preview',
            'type' => $type,
            'props' => ['items' => $items, 'source' => self::gridSourceToContract((array) ($get('source') ?? []))],
        ], $this->tenant));

        $noun = $type === 'shop_by_brand' ? ($count === 1 ? 'brand' : 'brands') : ($count === 1 ? 'category' : 'categories');

        if (HomeStoreHealth::isDown($this->tenant->id)) {
            return 'Your store can’t be reached right now, so the list can’t be counted. Try again in a minute.';
        }

        return $count === 0
            ? "Your store has no {$noun} to show here yet, so shoppers won’t see this section."
            : "Shows {$count} {$noun} right now. The list follows your store as it changes.";
    }

    /**
     * Which products a product row shows; state is the contract product_source.
     */
    private function productSource(): Group
    {
        $lookup = fn (): CatalogLookup => $this->lookup();

        return Group::make([
            Select::make('type')
                ->label('Products shown')
                ->options([
                    'newest' => 'Newest products',
                    'manual' => 'Products I pick',
                    'collection' => 'Products in a collection',
                    'category' => 'Products in a category',
                    'brand' => 'Products of a brand',
                ])
                ->default('newest')
                ->selectablePlaceholder(false)
                ->native(false)
                ->required()
                ->live()
                ->afterStateUpdated(function (Set $set): void {
                    $set('value', null);
                    $set('product_ids', []);
                }),

            Select::make('product_ids')
                ->label('Products')
                ->multiple()
                ->searchable()
                ->native(false)
                ->required()
                ->maxItems(50)
                ->searchPrompt('Type to search your products')
                ->getSearchResultsUsing(fn (?string $search): array => $lookup()->search('product', $search))
                ->getOptionLabelsUsing(fn (array $values): array => $lookup()->productLabels(array_values(array_filter($values, 'is_string'))))
                ->visible(fn (Get $get): bool => $get('type') === 'manual'),

            ...array_map(
                fn (string $kind): Select => LinkPicker::catalogSelect($kind, $lookup)
                    ->visible(fn (Get $get): bool => $get('type') === $kind),
                ['collection', 'category', 'brand'],
            ),
        ])
            ->statePath('source')
            ->columns(['default' => 1, 'sm' => 2])
            ->columnSpanFull()
            ->mutateDehydratedStateUsing(fn (?array $state): array => self::sourceToContract($state));
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>
     */
    public static function sourceToContract(?array $state): array
    {
        $type = $state['type'] ?? 'newest';

        return match ($type) {
            'manual' => ['type' => 'manual', 'product_ids' => array_values(array_unique(array_filter((array) ($state['product_ids'] ?? []), 'is_string')))],
            'collection', 'category', 'brand' => ['type' => $type, 'value' => is_string($state['value'] ?? null) ? $state['value'] : ''],
            default => ['type' => is_string($type) ? $type : 'newest'],
        };
    }

    /** Text shoppers read, with an input per language of the client. */
    private function text(string $name): LocalizedTextInput
    {
        return LocalizedTextInput::make($name)->tenant($this->tenant);
    }

    /** A text in the client's default language (else any), for item and block labels. */
    private function pick(mixed $text): ?string
    {
        return LocalizedText::pick($text, $this->tenant->defaultLanguage());
    }

    private function link(string $name = 'link'): LinkPicker
    {
        return LinkPicker::make($name)->tenant($this->tenant);
    }

    /**
     * Card 9.4: "Use a different picture for <language>" under a section picture, for each of the client's
     * other languages (LanguagePictures), cropped like the picture itself.
     *
     * @return list<Component>
     */
    private function languagePictures(string $type): array
    {
        return LanguagePictures::make($this->tenant, fn (string $code): SectionImageUpload => SectionImageUpload::make($code, self::RATIOS[$type])
            ->themeRatios($this->theme->image_ratios)
            ->tenantId($this->tenant->id)
            ->previewHeight(self::IMAGE_PREVIEW_HEIGHT));
    }

    /** A banner grid picture: its crop follows the number of banners in its row ($levelsUp: see siblingCount()). */
    private function bannerGridImage(string $name, int $levelsUp = 0): SectionImageUpload
    {
        return SectionImageUpload::make($name, fn (SectionImageUpload $component): string => self::BANNER_GRID_RATIOS[max(1, min(3, $component->siblingCount($levelsUp)))])
            ->themeRatios($this->theme->image_ratios)
            ->tenantId($this->tenant->id)
            ->previewHeight(self::IMAGE_PREVIEW_HEIGHT);
    }

    private function image(string $type): SectionImageUpload
    {
        return SectionImageUpload::make('image', self::RATIOS[$type])
            ->themeRatios($this->theme->image_ratios)
            ->tenantId($this->tenant->id)
            ->previewHeight(self::IMAGE_PREVIEW_HEIGHT);
    }

    /**
     * An optional choice whose empty value means the app's default (left out of the section).
     *
     * @param  array<string, string>  $options
     */
    private function choice(string $name, string $label, array $options, string $defaultLabel): Select
    {
        return Select::make($name)
            ->label($label)
            ->options($options)
            ->placeholder($defaultLabel)
            ->native(false);
    }

    private function themeHasColor(string $name): bool
    {
        return is_string($this->theme->tokens['colors'][$name] ?? null);
    }

    private function seconds(string $name, string $label, int $min, int $max, string $help): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->integer()
            ->minValue($min)
            ->maxValue($max)
            ->helperText($help)
            ->dehydrateStateUsing(fn ($state) => filled($state) ? (int) $state : null);
    }

    /**
     * Card 8.8: a section's row in the list: its name, a one-line summary of what it shows, "Hidden" when it
     * is hidden, its schedule and (card 9.3) the flags of the countries it is limited to. Drawn in the builder item's header (icon, drag handle and the visibility
     * eye come from the builder; styles .yc-section-row* in the admin theme).
     *
     * @param  array<string, mixed>|null  $state
     */
    private function blockLabel(string $type, ?array $state, ?string $editing = null): Htmlable
    {
        $hidden = is_array($state) && ($state['visible'] ?? true) === false;
        $summary = $this->summary($type, is_array($state['props'] ?? null) ? $state['props'] : []);

        $html = '<span class="yc-section-row" data-section-row="'.e($type).'"'.($hidden ? ' data-hidden' : '').'>'
            .'<span class="yc-section-row-name">'.e(SectionValidator::typeLabel($type)).'</span>';

        if ($summary !== '') {
            $html .= '<span class="yc-section-row-summary">'.e($summary).'</span>';
        }

        $html .= '</span>'.$this->missingDot($state, $editing);

        if ($hidden) {
            $html .= ' <span class="yc-section-row-hidden">Hidden</span>';
        }

        $status = self::scheduleStatus(is_array($state['schedule'] ?? null) ? $state['schedule'] : null, $this->tenant->timezoneName());

        if ($status !== null) {
            $html .= ' <span class="yc-schedule-badge" data-schedule="'.strtolower($status).'">'.$status.'</span>';
        }

        $countries = CountryTargeting::effective($this->tenant, $state['countries'] ?? null);

        if ($countries !== []) {
            $html .= ' <span class="yc-countries-badge" data-countries="'.e(implode(' ', $countries)).'" title="'.e(CountryPicker::summary($this->tenant, $countries)).'">'
                .e(implode(' ', array_map(ClientCountries::flag(...), $countries))).'</span>';
        }

        return new HtmlString($html);
    }

    /**
     * One line saying what a section shows: its title, then what fills it ("Newest products", "3 slides").
     *
     * @param  array<string, mixed>  $props
     */
    public function summary(string $type, array $props): string
    {
        $count = fn (mixed $list): int => is_array($list) ? count($list) : 0;
        $plural = fn (int $n, string $word): string => $n.' '.Str::plural($word, $n);
        $source = is_array($props['source'] ?? null) ? ($props['source']['type'] ?? null) : null;

        $detail = match ($type) {
            'announcement_bar' => $this->pick(collect($props['messages'] ?? [])->first()['text'] ?? null) ?? '',
            'hero' => $plural($count($props['slides'] ?? null), 'slide'),
            'product_rail' => match ($source) {
                'newest' => 'Newest products',
                'collection' => 'Products from a collection',
                'category' => 'Products from a category',
                'brand' => 'Products from a brand',
                'manual' => $plural($count($props['source']['product_ids'] ?? null), 'product'),
                default => '',
            },
            'shop_by_category' => match ($source) {
                'menu' => 'Your store’s categories',
                'mixed' => 'Your picks, then your store’s categories',
                default => $plural($count($props['items'] ?? null), 'category'),
            },
            'shop_by_brand' => $source === 'brands' ? 'Your brands' : $plural($count($props['items'] ?? null), 'brand'),
            'promo_banner' => $this->pick($props['text'] ?? null) ?? '',
            'banner_pair' => $plural($count($props['items'] ?? null), 'banner'),
            'banner_grid' => $plural(collect($props['rows'] ?? [])->sum(fn (mixed $row): int => $count(is_array($row) ? ($row['items'] ?? null) : null)), 'banner'),
            'tile_rail' => $plural($count($props['items'] ?? null), 'tile'),
            default => '',
        };

        $title = $this->pick($props['title'] ?? null);
        $parts = array_filter([is_string($title) ? trim($title) : '', trim((string) $detail)], fn (string $part): bool => $part !== '');

        return Str::limit(implode(' · ', array_unique($parts)), 70);
    }

    /**
     * Card 9.4: a small dot on a section's or list item's row when it has text in the default language that
     * is missing in the language being edited; nothing while editing the default language.
     *
     * @param  array<string, mixed>|null  $state
     */
    public function missingDot(?array $state, ?string $editing): string
    {
        return EditingLanguage::missingDot($state, $editing, $this->tenant);
    }

    private function lookup(): CatalogLookup
    {
        return $this->lookup ??= CatalogLookup::for($this->tenant);
    }
}
