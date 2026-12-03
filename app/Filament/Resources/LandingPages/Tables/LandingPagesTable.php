<?php

namespace App\Filament\Resources\LandingPages\Tables;

use App\Filament\Resources\LandingPages\LandingPageActions;
use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Resources\LandingPages\LandingPageStatus;
use App\Models\LandingPage;
use App\Support\LocalizedText;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The client's landing pages: title, link, status, dates and last change, newest change first.
 */
class LandingPagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Title')
                    ->state(fn (LandingPage $record): string => self::title($record))
                    ->description(fn (LandingPage $record): ?string => LandingPageStatus::hasUnpublishedChanges($record) ? 'Unpublished changes' : null)
                    ->weight('medium')
                    ->wrap(),
                TextColumn::make('handle')
                    ->label('Link')
                    ->searchable()
                    ->extraAttributes(['class' => 'yc-landing-handle'])
                    ->copyable()
                    ->copyMessage('Link copied')
                    ->icon('heroicon-m-link')
                    ->iconColor('gray'),
                TextColumn::make('page_status')
                    ->label('Status')
                    ->state(fn (LandingPage $record): string => LandingPageStatus::label($record))
                    ->color(fn (LandingPage $record): string => LandingPageStatus::color($record))
                    ->badge(),
                TextColumn::make('dates')
                    ->label('Dates')
                    ->state(fn (LandingPage $record): string => LandingPageStatus::dates($record, $record->wasEverPublished() ? null : $record->editorContent()))
                    ->color('gray')
                    ->wrap(),
                TextColumn::make('updated_at')
                    ->label('Last change')
                    ->since()
                    ->color('gray')
                    ->sortable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('tenant'))
            ->defaultSort('updated_at', 'desc')
            ->recordUrl(fn (LandingPage $record): string => LandingPageResource::getUrl('edit', ['record' => $record]))
            ->recordActions([
                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (LandingPage $record): string => LandingPageResource::getUrl('edit', ['record' => $record])),
                ActionGroup::make([
                    LandingPageActions::copyLink(),
                    LandingPageActions::publish(),
                    LandingPageActions::unpublish(),
                    LandingPageActions::delete(),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-document-text')
            ->emptyStateHeading('No landing pages yet')
            ->emptyStateDescription('Make a page for an event or a sale, with a banner, sections and the products you pick. Link to it from your home screen or a push notification.')
            ->paginated([10, 25, 50]);
    }

    public static function title(LandingPage $record): string
    {
        return LocalizedText::pick($record->editorContent()['title'] ?? null, $record->tenant?->defaultLanguage() ?? 'en') ?? $record->handle;
    }
}
