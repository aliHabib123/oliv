<?php

namespace App\Filament\Resources\TenantResource\RelationManagers;

use App\Filament\Resources\TenantResource;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Services\Categories\StoreCategories;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Card 8.8: every Home screen the client has, staff only and read-only. The client's editor shows only the
 * Home layout they chose (the one Home, or a tab per current top-level category); Home screens of categories
 * that are no longer top-level, or kept from an earlier layout, are listed here so staff can still see them.
 */
class HomeTabsRelationManager extends RelationManager
{
    protected static string $relationship = 'homeTabs';

    protected static ?string $title = 'Home screens';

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
        /** @var Tenant $client */
        $client = $this->getOwnerRecord();
        $chosen = app(StoreCategories::class)->selection($client);

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('category_title')
                    ->label('Home screen')
                    ->state(fn (HomeTab $record): string => $record->label()),

                Tables\Columns\TextColumn::make('category_handle')
                    ->label('Collection handle')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->state(fn (HomeTab $record): string => match ($record->editorState()) {
                        HomeTab::STATE_PUBLISHED => 'Published',
                        HomeTab::STATE_DRAFT => 'Draft changes',
                        default => 'Not started',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Published' => 'success',
                        'Draft changes' => 'info',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('top_level')
                    ->label('In the client’s editor')
                    ->state(fn (HomeTab $record): string => match (true) {
                        $record->category_handle === null => 'Home',
                        $chosen === [] || in_array($record->category_gid, $chosen, true) => 'Top-level category',
                        default => 'Kept, not a top-level category now',
                    }),

                Tables\Columns\TextColumn::make('draft_updated_at')
                    ->label('Draft saved')
                    ->since()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('published_at')
                    ->label('Published')
                    ->dateTime()
                    ->placeholder('Never'),
            ])
            ->defaultSort('is_default', 'desc');
    }
}
