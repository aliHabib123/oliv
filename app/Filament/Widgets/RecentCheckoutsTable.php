<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ScopesToClient;
use App\Models\CheckoutSession;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class RecentCheckoutsTable extends BaseWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Recent Checkouts')
            ->query(
                // Native checkout sessions. Own client's only; staff see all, unlinked accounts none.
                ScopesToClient::apply(CheckoutSession::query())
                    ->with('shopifyOrderMapping')
                    ->latest()
                    ->limit(10)
            )
            ->columns([
                Tables\Columns\TextColumn::make('session_uuid')
                    ->label('Checkout ID')
                    ->limit(20)
                    ->searchable(),

                Tables\Columns\TextColumn::make('customer_email')
                    ->label('Customer')
                    ->formatStateUsing(fn (?string $state, CheckoutSession $record): string => $record->customer_email_is_guest_fallback || ! $state ? 'Guest' : $state)
                    ->default('Guest')
                    ->searchable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        CheckoutSession::STATUS_ORDER_CREATED => 'Order created',
                        CheckoutSession::STATUS_FAILED => 'Failed',
                        CheckoutSession::STATUS_EXPIRED => 'Expired',
                        default => 'In progress',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CheckoutSession::STATUS_ORDER_CREATED => 'success',
                        CheckoutSession::STATUS_FAILED => 'danger',
                        CheckoutSession::STATUS_EXPIRED => 'gray',
                        default => 'warning',
                    }),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Total')
                    ->money(fn (CheckoutSession $record): string => $record->currency ?: 'USD')
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),

                Tables\Columns\TextColumn::make('shopifyOrderMapping.created_at')
                    ->label('Completed')
                    ->dateTime()
                    ->placeholder('Not yet'),
            ]);
    }
}
