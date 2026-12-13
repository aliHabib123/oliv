<?php

namespace App\Filament\Schemas;

use App\Enums\AppStatus;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Services\PublishChecklist;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;

/**
 * App status on the Client form (card 5.3), staff only, next to Firebase and the app icon: where
 * the client's app is on its way to the stores. EditTenant saves it through AppStatusChanger, which
 * emails the client's owner on a change. Above it, the client's Ready to publish checklist (card 5.4):
 * when every line is ticked, Setting up moves to Ready to publish on its own.
 */
class AppStatusSettings
{
    public static function make(): Section
    {
        return Section::make('App status')
            ->key('app-status')
            ->description('The client sees this on their Overview. Their owner gets an email in the client\'s language whenever it changes. Setting up moves to Ready to publish by itself once every line of the checklist is ticked, and staff are notified. Only YottoCode staff can change it.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                // Card 5.4: what the client has done; all ticked moves Setting up to Ready to publish.
                View::make('filament.partials.publish-checklist')
                    ->key('publish-checklist')
                    ->viewData(fn (Tenant $record): array => ['lines' => array_map(
                        fn (array $line): array => [...$line, 'guide' => GuideLink::forChecklistLine($line['key'])],
                        app(PublishChecklist::class)->lines($record),
                    )]),

                // Card 5.5: what the client follows to open their store accounts and invite us.
                GuideLink::inForm(Guide::DeveloperAccounts, 'guide-developer-accounts', label: 'Guide for the client'),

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
