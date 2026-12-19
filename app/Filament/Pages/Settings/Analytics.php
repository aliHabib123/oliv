<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Guides\Guide;
use App\Filament\Pages\Setup;
use App\Services\Analytics\AppAnalytics;
use App\Services\Setup\SetupChecklist;
use BackedEnum;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * Card 8.11: app analytics, Google Analytics 4 through Firebase Analytics in the client's Firebase
 * project (AppAnalytics). An on/off switch, a short guide to link the Firebase project to a GA4
 * property, and the property id for reference. A before-publish step on Setup.
 */
class Analytics extends AppConfigurationPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Analytics';

    protected static ?string $title = 'Analytics';

    protected static ?string $slug = 'analytics';

    protected static ?int $navigationSort = 7;

    public static function fields(): array
    {
        return ['analytics.enabled', 'analytics.ga4_property_id'];
    }

    public static function optionalFields(): array
    {
        return ['analytics.ga4_property_id'];
    }

    public function getSubheading(): ?string
    {
        return 'See how shoppers use your app: what they view, add to their bag and buy. Reports are in Google Analytics, in your own account.';
    }

    /** Not saved yet: the switch starts on, the recommended choice. */
    protected function prepareForForm(array $config): array
    {
        $config['analytics']['enabled'] = AppAnalytics::chosen($config) ? AppAnalytics::switchedOn($config) : true;

        return $config;
    }

    protected function prepareForStorage(array $state): array
    {
        $id = trim((string) ($state['analytics']['ga4_property_id'] ?? ''));

        $state['analytics'] = [
            'enabled' => (bool) ($state['analytics']['enabled'] ?? false),
            'ga4_property_id' => $id === '' ? null : $id,
        ];

        return $state;
    }

    protected function savedMessage(): string
    {
        return 'Analytics saved';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                View::make('filament.pages.settings.analytics-status')
                    ->viewData(fn (): array => $this->statusViewData()),

                Section::make('Google Analytics')
                    ->description('Your app logs shopping events (product views, add to bag, checkout, purchases) to Google Analytics 4 through your Firebase project.')
                    ->schema([
                        Toggle::make('analytics.enabled')
                            ->label('Collect analytics in my app')
                            ->helperText('Turn it off and your app logs nothing. We use the setting the next time we build your app.')
                            ->live(),

                        TextInput::make('analytics.ga4_property_id')
                            ->label('GA4 property ID')
                            ->placeholder('e.g., 123456789')
                            ->maxLength(20)
                            ->helperText('For reference, so we can help with your reports. Step 3 of the guide below shows where to find it.')
                            ->required(fn (Get $get): bool => (bool) $get('analytics.enabled'))
                            ->validationMessages(['required' => 'Add your GA4 property ID, or turn analytics off.'])
                            ->rules([
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (filled($value) && ($problem = AppAnalytics::propertyIdProblem((string) $value)) !== null) {
                                        $fail($problem);
                                    }
                                },
                            ]),
                    ]),

                Section::make('Link your Firebase project to Google Analytics')
                    ->description('About 5 minutes, once. You need to be an Owner of the Firebase project.')
                    ->collapsible()
                    ->schema([
                        View::make('filament.pages.settings.analytics-guide')
                            ->viewData(fn (): array => ['projectId' => $this->tenant()->firebaseProjectId()]),
                    ]),
            ]);
    }

    /** @return array{connected: bool, chosen: bool, on: bool, firebaseUrl: ?string} */
    private function statusViewData(): array
    {
        $tenant = $this->tenant();
        $config = $this->configuration()->config ?? [];

        return [
            'connected' => SetupChecklist::firebaseConnected($tenant),
            'chosen' => AppAnalytics::chosen($config),
            'on' => AppAnalytics::switchedOn($config),
            'firebaseUrl' => match (true) {
                Setup::shownToClient() => Setup::getUrl(),
                Guide::Firebase->canRead() => Guide::Firebase->url(),
                default => null,
            },
        ];
    }
}
