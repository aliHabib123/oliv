<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Enums\StoreAssetKind;
use App\Filament\Resources\TenantResource;
use App\Models\StoreListing;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\StoreListing\StoreCategories;
use App\Services\StoreListing\StoreListingAssets;
use App\Services\StoreListing\StoreListingExport;
use App\Services\StoreListing\StoreListings;
use App\Support\ClientTime;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

/**
 * Card 10.9: the Store listing tab on a client, staff only: what the client wrote for their store
 * pages (read-only; empty parts fall back to what we know, else we write them), their pictures, a
 * zip of the pictures and the text per store as plain text or fastlane-shaped JSON.
 */
class ClientStoreListing extends Page
{
    use InteractsWithRecord;

    protected static string $resource = TenantResource::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $navigationLabel = 'Store listing';

    protected static ?string $title = 'Store listing';

    protected string $view = 'filament.resources.tenant-resource.pages.client-store-listing';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public static function canAccess(array $parameters = []): bool
    {
        return TenantResource::isStaff();
    }

    public function getTitle(): string
    {
        return 'Store listing: '.$this->getRecord()->name;
    }

    public function getSubheading(): ?string
    {
        return 'Optional for the client. Anything they left empty, we write.';
    }

    protected function getHeaderActions(): array
    {
        $tenant = $this->tenant();
        $exports = [];

        foreach (StoreListingExport::STORES as $store => $name) {
            $exports[] = Action::make("export-{$store}-txt")
                ->label("{$name}: text")
                ->url(route('store-listing.export', ['tenant' => $tenant->id, 'store' => $store, 'format' => 'txt']));
            $exports[] = Action::make("export-{$store}-json")
                ->label("{$name}: fastlane JSON")
                ->url(route('store-listing.export', ['tenant' => $tenant->id, 'store' => $store, 'format' => 'json']));
        }

        return [
            Action::make('downloadPictures')
                ->label('Download pictures (zip)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->url(route('store-listing.zip', ['tenant' => $tenant->id]))
                ->visible(fn (): bool => array_merge(...array_values(StoreListingAssets::byKind($tenant))) !== []),
            ActionGroup::make($exports)
                ->label('Export text')
                ->icon('heroicon-o-document-text')
                ->button(),
        ];
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return $this->getRecord();
    }

    protected function getViewData(): array
    {
        $tenant = $this->tenant();
        $listing = StoreListings::of($tenant);
        $values = StoreListingExport::values($tenant);
        $languages = StoreListingExport::languages($tenant, $values);

        return [
            'listing' => $listing,
            'updated' => $listing?->updated_at ? ClientTime::format($listing->updated_at, $tenant->timezoneName()) : null,
            'updatedBy' => $listing?->editor?->name,
            'languages' => array_map(fn (string $code): array => [
                'code' => $code,
                'name' => ClientLanguages::name($code),
                'dir' => ClientLanguages::direction($code),
                'texts' => array_map(fn (string $field): array => [
                    'label' => self::LABELS[$field],
                    'max' => StoreListing::MAX[$field],
                    'text' => $values[$field][$code] ?? null,
                ], StoreListing::TEXTS),
            ], $languages),
            'details' => [
                'App Store category' => StoreCategories::appleLabel($values['apple_category']),
                'Google Play category' => StoreCategories::googleLabel($values['google_category']),
                'Support email' => $values['support_email'],
                'Support page' => $values['support_url'],
                'Privacy policy' => $values['privacy_url'],
                'Website' => $values['marketing_url'],
            ],
            'questions' => [
                'Collects personal data beyond sign-in and orders' => self::answer($values['collects_personal_data'], $values['personal_data_details']),
                'Ads in the app' => self::answer($values['has_ads']),
                'Sells anything only for adults' => self::answer($values['age_restricted'], $values['age_restriction_details']),
            ],
            'assets' => StoreListingAssets::byKind($tenant),
            'kinds' => StoreAssetKind::cases(),
        ];
    }

    private const LABELS = [
        'name' => 'App name',
        'subtitle' => 'Subtitle (App Store)',
        'short_description' => 'Short description (Google Play)',
        'description' => 'Full description',
        'keywords' => 'Keywords (App Store)',
    ];

    private static function answer(?bool $answer, ?string $details = null): ?string
    {
        return match ($answer) {
            true => 'Yes'.(filled($details) ? ": {$details}" : ''),
            false => 'No',
            null => null,
        };
    }
}
