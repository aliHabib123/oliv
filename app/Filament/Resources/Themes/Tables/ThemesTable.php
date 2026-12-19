<?php

namespace App\Filament\Resources\Themes\Tables;

use App\Filament\Resources\Presets\PresetResource;
use App\Models\Preset;
use App\Models\Theme;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ThemesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'presets as active_templates_count' => fn (Builder $presets) => $presets->where('is_active', true),
            ]))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->paginated(false)
            ->columns([
                TextColumn::make('sort_order')
                    ->label('Order')
                    ->sortable(),
                IconColumn::make('industry_icon')
                    ->label('Icon')
                    ->icon(fn (Theme $record): string => $record->industryIcon()),
                ImageColumn::make('industry_image')
                    ->label('Image')
                    ->disk('public')
                    ->toggleable(),
                TextColumn::make('industry_name')
                    ->label('Industry')
                    ->state(fn (Theme $record): string => $record->industryLabel())
                    ->description(fn (Theme $record): ?string => $record->industryHint())
                    ->weight('semibold'),
                TextColumn::make('name')
                    ->label('Theme'),
                TextColumn::make('active_templates_count')
                    ->label('Active templates')
                    ->formatStateUsing(fn (int $state): string => $state.' of '.Preset::MAX_ACTIVE_PER_THEME)
                    ->badge()
                    ->color(fn (int $state): string => $state === 0 ? 'danger' : 'gray')
                    ->tooltip(fn (int $state): ?string => $state === 0 ? 'Not offered to clients until it has an active template.' : null),
            ])
            ->recordActions([
                Action::make('templates')
                    ->label('Templates')
                    ->icon('heroicon-o-squares-2x2')
                    ->color('gray')
                    ->url(fn (Theme $record): string => PresetResource::getUrl('index', ['filters' => ['theme' => ['value' => $record->id]]])),
                EditAction::make(),
            ]);
    }
}
