<?php

namespace App\Filament\Resources\Themes;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\Themes\Pages\EditTheme;
use App\Filament\Resources\Themes\Pages\ListThemes;
use App\Filament\Resources\Themes\Schemas\ThemeForm;
use App\Filament\Resources\Themes\Tables\ThemesTable;
use App\Models\Theme;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Card 8.4: Industries, how each theme shows in the client's industry and template picker (sign-up
 * Template step and Branding): name, examples of the stores it suits, icon or image, and order.
 * Staff only. Themes themselves (tokens, sections) ship with the code and are edited on Design
 * system, so industries can't be added or deleted here. An industry with no active template
 * is not offered to clients.
 */
class ThemeResource extends Resource
{
    protected static ?string $model = Theme::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::CONTENT_LIBRARY;

    protected static ?string $navigationLabel = 'Industries';

    protected static ?int $navigationSort = 0;

    protected static ?string $modelLabel = 'industry';

    protected static ?string $pluralModelLabel = 'industries';

    protected static ?string $slug = 'industries';

    protected static ?string $recordTitleAttribute = 'industry_name';

    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return ThemeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ThemesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListThemes::route('/'),
            'edit' => EditTheme::route('/{record}/edit'),
        ];
    }
}
