<?php

namespace App\Filament\Resources\Addons\Tables;

use App\Enums\AddonBillingType;
use App\Models\Addon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables;
use Filament\Tables\Table;

class AddonsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('key')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->label('Key'),

                Tables\Columns\TextColumn::make('billing_type')
                    ->label('Charged')
                    ->badge()
                    ->formatStateUsing(fn (Addon $record) => $record->chargeLabel())
                    ->color(fn (Addon $record) => match (true) {
                        $record->priced_on_request => 'gray',
                        $record->isOneTime() => 'warning',
                        default => 'info',
                    }),

                Tables\Columns\IconColumn::make('is_active')
                    ->boolean()
                    ->label('Active'),

                Tables\Columns\TextColumn::make('sort_order')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('creator.name')
                    ->label('Created By')
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active Status'),

                Tables\Filters\SelectFilter::make('billing_type')
                    ->label('Charged')
                    ->options(AddonBillingType::options()),

                Tables\Filters\TernaryFilter::make('priced_on_request')
                    ->label('Priced on request'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort(fn ($query) => $query->ordered());
    }
}
