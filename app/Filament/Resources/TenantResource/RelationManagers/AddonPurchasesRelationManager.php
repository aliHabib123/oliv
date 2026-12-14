<?php

namespace App\Filament\Resources\TenantResource\RelationManagers;

use App\Filament\Resources\TenantResource;
use App\Models\AddonPurchase;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Card 7.2: the extras a client paid for, at sign-up or from their Extras page. Staff only. */
class AddonPurchasesRelationManager extends RelationManager
{
    protected static string $relationship = 'addonPurchases';

    protected static ?string $title = 'Extras bought';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TenantResource::isStaff();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('addon_name')
                    ->label('Extra'),

                Tables\Columns\TextColumn::make('quantity')
                    ->formatStateUsing(fn (AddonPurchase $record) => $record->quantityLabel()),

                Tables\Columns\TextColumn::make('amount')
                    ->formatStateUsing(fn (AddonPurchase $record) => $record->formattedAmount()),

                Tables\Columns\TextColumn::make('source')
                    ->label('Bought')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === AddonPurchase::SOURCE_SIGN_UP ? 'At sign-up' : 'Extras page'),

                Tables\Columns\TextColumn::make('user.name')
                    ->label('By')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('paid_at')
                    ->label('Paid')
                    ->dateTime()
                    ->sortable(),

                Tables\Columns\TextColumn::make('stripe_checkout_session_id')
                    ->label('Stripe Checkout session')
                    ->copyable()
                    ->limit(24)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('paid_at', 'desc');
    }
}
