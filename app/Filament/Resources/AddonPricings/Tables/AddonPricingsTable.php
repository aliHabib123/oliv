<?php

namespace App\Filament\Resources\AddonPricings\Tables;

use App\Models\Addon;
use App\Models\Country;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class AddonPricingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('addon.name')
                    ->label('Add-on')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('country.name')
                    ->label('Country')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('country.currency')
                    ->label('Currency')
                    ->sortable(),

                TextColumn::make('addon.billing_type')
                    ->label('Charged')
                    ->badge()
                    ->formatStateUsing(fn ($record) => $record->addon->chargeLabel()),

                TextColumn::make('price')
                    ->label('One-time Price')
                    ->money(fn ($record) => $record->country->currency ?? 'USD')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('monthly_price')
                    ->label('Monthly Price')
                    ->placeholder('—')
                    ->money(fn ($record) => $record->country->currency ?? 'USD')
                    ->sortable(),

                TextColumn::make('yearly_price')
                    ->label('Yearly Price')
                    ->placeholder('—')
                    ->money(fn ($record) => $record->country->currency ?? 'USD')
                    ->sortable(),

                TextColumn::make('stripe_monthly_price_id')
                    ->label('Stripe Monthly ID')
                    ->limit(20)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('stripe_yearly_price_id')
                    ->label('Stripe Yearly ID')
                    ->limit(20)
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),

                TextColumn::make('updated_at')
                    ->label('Last Updated')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('addon_id')
                    ->label('Add-on')
                    ->options(Addon::pluck('name', 'id'))
                    ->searchable(),

                SelectFilter::make('country_code')
                    ->label('Country')
                    ->options(Country::pluck('name', 'code'))
                    ->searchable(),

                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('addon.name');
    }
}
