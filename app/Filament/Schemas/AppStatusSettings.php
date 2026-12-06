<?php

namespace App\Filament\Schemas;

use App\Enums\AppStatus;
use App\Filament\Resources\TenantResource;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/**
 * App status on the Client form (card 5.3), staff only, next to Firebase and the app icon: where
 * the client's app is on its way to the stores. EditTenant saves it through AppStatusChanger, which
 * emails the client's owner on a change.
 */
class AppStatusSettings
{
    public static function make(): Section
    {
        return Section::make('App status')
            ->key('app-status')
            ->description('The client sees this on their Overview. Their owner gets an email in the client\'s language whenever it changes. Only YottoCode staff can change it.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                Select::make('app_status')
                    ->label('Status')
                    ->options(AppStatus::options())
                    ->default(AppStatus::DEFAULT->value)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),

                Textarea::make('app_status_reason')
                    ->label('What the client needs to do')
                    ->helperText('Shown to the client and in the email, word for word. Write it for them, e.g. "Send us your Apple developer account invite."')
                    ->rows(3)
                    ->maxLength(1000)
                    ->required(fn (Get $get): bool => $get('app_status') === AppStatus::NeedsAction->value)
                    ->visible(fn (Get $get): bool => $get('app_status') === AppStatus::NeedsAction->value),
            ])
            ->columns(1)
            ->columnSpanFull();
    }
}
