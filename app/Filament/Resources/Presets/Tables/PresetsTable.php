<?php

namespace App\Filament\Resources\Presets\Tables;

use App\Filament\Pages\PresetEditor;
use App\Models\Preset;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class PresetsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('theme.name')
                    ->label('Theme')
                    ->placeholder('No theme yet')
                    ->sortable(),
                TextColumn::make('best_for')
                    ->label('Best for')
                    ->placeholder('Not set')
                    ->toggleable(),
                TextColumn::make('style')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                ImageColumn::make('preview_image')
                    ->disk('public'),
                IconColumn::make('is_active')
                    ->boolean(),
                TextColumn::make('created_by')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('theme')
                    ->relationship('theme', 'name'),
            ])
            ->recordActions([
                Action::make('editContent')
                    ->label('Edit content')
                    ->url(fn (Preset $record): string => PresetEditor::getUrl(['preset' => $record->id])),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
