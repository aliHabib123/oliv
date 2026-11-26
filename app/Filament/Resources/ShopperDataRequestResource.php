<?php

namespace App\Filament\Resources;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\ShopperDataRequestResource\Pages;
use App\Jobs\ProcessShopperDataRequest;
use App\Models\ShopperDataRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff only (card 3.14): privacy requests from clients' stores. Staff download a data
 * request's export and give it to the client; erasures are listed as a record that they ran.
 */
class ShopperDataRequestResource extends Resource
{
    protected static ?string $model = ShopperDataRequest::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::SYSTEM;

    protected static ?string $navigationLabel = 'Privacy requests';

    protected static ?string $modelLabel = 'privacy request';

    protected static ?string $slug = 'privacy-requests';

    protected static ?int $navigationSort = 97;

    public const TYPE_LABELS = [
        ShopperDataRequest::TYPE_EXPORT => 'Customer data request',
        ShopperDataRequest::TYPE_ERASE_CUSTOMER => 'Erase a customer',
        ShopperDataRequest::TYPE_ERASE_CLIENT => 'Erase all customers',
    ];

    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('#'),
                Tables\Columns\TextColumn::make('tenant.name')->label('Client')->searchable(),
                Tables\Columns\TextColumn::make('type')->formatStateUsing(fn (string $state): string => self::TYPE_LABELS[$state] ?? $state),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn (string $state): string => match ($state) {
                    ShopperDataRequest::STATUS_COMPLETED => 'success',
                    ShopperDataRequest::STATUS_FAILED => 'danger',
                    ShopperDataRequest::STATUS_SKIPPED => 'gray',
                    default => 'warning',
                }),
                Tables\Columns\TextColumn::make('summary')
                    ->label('Rows')
                    ->state(fn (ShopperDataRequest $record): ?string => collect($record->summary ?? [])->filter()->map(fn (int $count, string $table) => "{$table}: {$count}")->implode(', ') ?: null)
                    ->wrap(),
                Tables\Columns\TextColumn::make('created_at')->label('Received')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('completed_at')->label('Completed')->dateTime(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('type')->options(self::TYPE_LABELS),
                Tables\Filters\SelectFilter::make('status')->options([
                    ShopperDataRequest::STATUS_PENDING => 'Pending',
                    ShopperDataRequest::STATUS_COMPLETED => 'Completed',
                    ShopperDataRequest::STATUS_FAILED => 'Failed',
                    ShopperDataRequest::STATUS_SKIPPED => 'Skipped (repeat)',
                ]),
            ])
            ->actions([
                Action::make('download')
                    ->label('Download export')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (ShopperDataRequest $record): bool => $record->export !== null)
                    ->action(fn (ShopperDataRequest $record): StreamedResponse => response()->streamDownload(
                        function () use ($record): void {
                            echo json_encode($record->export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        },
                        "privacy-request-{$record->id}.json",
                        ['Content-Type' => 'application/json'],
                    )),
                Action::make('retry')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (ShopperDataRequest $record): bool => $record->status === ShopperDataRequest::STATUS_FAILED)
                    ->requiresConfirmation()
                    ->action(function (ShopperDataRequest $record): void {
                        $record->update(['status' => ShopperDataRequest::STATUS_PENDING]);
                        ProcessShopperDataRequest::dispatch($record->id);

                        Notification::make()->title('Privacy request queued again')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShopperDataRequests::route('/'),
        ];
    }
}
