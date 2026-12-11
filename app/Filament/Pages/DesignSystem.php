<?php

namespace App\Filament\Pages;

use App\Filament\Navigation\NavigationGroups;
use App\Models\Theme;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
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
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Card 6.5: staff edit each theme's design system (themes contract v1.3): the spacing scale,
 * the one gap between Home sections (also above the first), font weights for headings, prices
 * and buttons, and which brand colour draws selected tabs, prices and buttons. Saved into
 * themes.tokens, which /v1/home serves as theme.tokens. Staff only; clients never see it.
 */
class DesignSystem extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-swatch';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::CONTENT_LIBRARY;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Design system';

    protected static ?string $title = 'Design system';

    protected static ?string $slug = 'design-system';

    private const WEIGHT_NAMES = [
        100 => 'Thin', 200 => 'Extra light', 300 => 'Light', 400 => 'Regular', 500 => 'Medium',
        600 => 'Semibold', 700 => 'Bold', 800 => 'Extra bold', 900 => 'Black',
    ];

    private const COLOR_NAMES = [
        'primary' => 'Primary color',
        'secondary' => 'Secondary color',
        'accent' => 'Accent color',
        'text_primary' => 'Main text color',
    ];

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff();
    }

    public function mount(): void
    {
        $theme = Theme::find(request()->integer('theme')) ?? Theme::default() ?? Theme::query()->orderBy('id')->first();

        $this->form->fill($theme ? $this->stateFor($theme) : []);
    }

    /** @return array<string, mixed> */
    private function stateFor(Theme $theme): array
    {
        $tokens = $theme->tokens ?? [];

        return [
            'theme_id' => $theme->id,
            'spacing' => array_intersect_key($tokens['spacing'] ?? [], array_flip(Theme::SPACING_STEPS)),
            'section_gap' => $tokens['section_gap'] ?? null,
            'font_weights' => $tokens['font_weights'] ?? [],
            'color_roles' => $tokens['color_roles'] ?? [],
        ];
    }

    public function form(Schema $schema): Schema
    {
        $weights = collect(self::WEIGHT_NAMES)->mapWithKeys(fn (string $name, int $weight): array => [$weight => "{$weight} · {$name}"])->all();

        return $schema
            ->statePath('data')
            ->components([
                Select::make('theme_id')
                    ->label('Theme')
                    ->helperText('Changes apply to every client on this theme.')
                    ->options(fn (): array => Theme::query()->orderBy('id')->get()
                        ->mapWithKeys(fn (Theme $theme): array => [$theme->id => "{$theme->name} ({$theme->industryLabel()})"])
                        ->all())
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state): void {
                        if ($theme = Theme::find($state)) {
                            $this->form->fill($this->stateFor($theme));
                        }
                    }),

                Section::make('Spacing')
                    ->description('The spacing scale, in points, and the gap between Home sections. The same gap is used everywhere on Home, also above the first section.')
                    ->columns(5)
                    ->schema([
                        ...array_map(fn (string $step): TextInput => TextInput::make("spacing.{$step}")
                            ->label(Str::upper($step))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(200)
                            ->required(), Theme::SPACING_STEPS),

                        Select::make('section_gap')
                            ->label('Gap between Home sections')
                            ->options(fn (Get $get): array => collect(Theme::SPACING_STEPS)
                                ->mapWithKeys(fn (string $step): array => [$step => Str::upper($step).(is_numeric($get("spacing.{$step}")) ? ' · '.$get("spacing.{$step}").' pt' : '')])
                                ->all())
                            ->in(Theme::SPACING_STEPS)
                            ->required()
                            ->selectablePlaceholder(false)
                            ->columnSpan(2),
                    ]),

                Section::make('Font weights')
                    ->description('How bold titles, prices and button text are. Sizes stay as the theme sets them.')
                    ->columns(3)
                    ->schema(array_map(fn (string $role): Select => Select::make("font_weights.{$role}")
                        ->label(['heading' => 'Headings', 'price' => 'Prices', 'button' => 'Buttons'][$role])
                        ->options($weights)
                        ->in(array_keys($weights))
                        ->required()
                        ->selectablePlaceholder(false), Theme::FONT_WEIGHT_ROLES)),

                Section::make('Colour roles')
                    ->description('Which of the client\'s colours draws each element. The colours themselves come from the client\'s branding.')
                    ->columns(3)
                    ->schema(array_map(fn (string $role): Select => Select::make("color_roles.{$role}")
                        ->label(['selected_tab' => 'Selected tabs', 'price' => 'Prices', 'button' => 'Buttons'][$role])
                        ->options(self::COLOR_NAMES)
                        ->in(Theme::COLOR_ROLE_KEYS)
                        ->required()
                        ->selectablePlaceholder(false), Theme::COLOR_ROLES)),
            ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();
        $theme = Theme::findOrFail($state['theme_id']);

        $theme->applyDesignSystem([
            'spacing' => array_map(fn ($value): int|float => $value + 0, array_intersect_key($state['spacing'], array_flip(Theme::SPACING_STEPS))),
            'section_gap' => $state['section_gap'],
            'font_weights' => $state['font_weights'],
            'color_roles' => $state['color_roles'],
        ]);
        $theme->save();

        Notification::make()
            ->title("{$theme->name} design system saved")
            ->success()
            ->send();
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
