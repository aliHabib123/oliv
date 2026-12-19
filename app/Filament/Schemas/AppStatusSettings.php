<?php

namespace App\Filament\Schemas;

use App\Enums\AppStatus;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Pages\Setup;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;

/**
 * App status on the Client form (card 5.3), staff only, next to Firebase and the app icon: where
 * the client's app is on its way to the stores. EditTenant saves it through AppStatusChanger, which
 * emails the client's owner on a change. Above it, the client's Setup list (card 8.2, read-only):
 * when every step is done the client presses "Submit my app", which moves Setting up to Submitted (card 10.3).
 */
class AppStatusSettings
{
    public static function make(): Section
    {
        return Section::make('App status')
            ->key('app-status')
            ->description('The client sees this on their Overview. Their owner gets an email in the client\'s language whenever it changes. The client moves Setting up to Submitted with "Submit my app" once every step of their Setup list is done, and staff are notified. Only YottoCode staff can change it.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                // Card 8.2: the client's Setup list as they see it, without their buttons; all done
                // lets the client submit their app (card 10.3).
                View::make('filament.partials.setup-checklist')
                    ->key('setup-checklist')
                    ->viewData(fn (Tenant $record): array => ['interactive' => false, 'steps' => array_map(
                        fn (array $step): array => [
                            ...$step,
                            'guide' => GuideLink::forChecklistLine($step['key']),
                            // Card 10.2: each store account's own status (accepted on App store accounts above).
                            ...($step['key'] === 'app_stores' ? ['stores' => Setup::stores($record, buttons: false)] : []),
                        ],
                        app(SetupChecklist::class)->steps($record),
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
