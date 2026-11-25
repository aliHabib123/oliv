<?php

namespace App\Filament\Resources\Presets;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\Presets\Pages\CreatePreset;
use App\Filament\Resources\Presets\Pages\EditPreset;
use App\Filament\Resources\Presets\Pages\ListPresets;
use App\Filament\Resources\Presets\Schemas\PresetForm;
use App\Filament\Resources\Presets\Tables\PresetsTable;
use App\Models\Preset;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class PresetResource extends Resource
{
    protected static ?string $model = Preset::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::CONTENT_LIBRARY;

    protected static ?string $navigationLabel = 'Presets';

    protected static ?int $navigationSort = 1;

    // On screen these are "Presets" (ready-made content tied to a theme).
    protected static ?string $modelLabel = 'preset';

    protected static ?string $pluralModelLabel = 'presets';

    protected static ?string $slug = 'presets';

    // Staff build presets; clients only pick them from the Home screen page.
    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('super_admin') ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return PresetForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PresetsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPresets::route('/'),
            'create' => CreatePreset::route('/create'),
            'edit' => EditPreset::route('/{record}/edit'),
        ];
    }
}
