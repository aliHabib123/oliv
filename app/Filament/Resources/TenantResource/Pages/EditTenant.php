<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Support\Onboarding\OnboardingLink;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;

    /** Fields only staff may change; the form hides them from everyone else. */
    public const STAFF_ONLY_FIELDS = [
        'status',
        'shopify_shop_domain',
        'shopify_storefront_token',
        'shopify_admin_token',
        'shopify_client_secret',
    ];

    /** What a client's own users may see of their record; nothing else reaches the browser. */
    public const CLIENT_VISIBLE_FIELDS = [
        'name',
        'app_key',
        'shopify_shop_domain',
        'shopify_client_id',
        'home_layout',
    ];

    protected function getHeaderActions(): array
    {
        return [
            // Staff issue a fresh onboarding link when the client lost theirs or it expired.
            Action::make('onboardingLink')
                ->label('Onboarding link')
                ->icon('heroicon-o-link')
                ->visible(fn (): bool => TenantResource::isStaff())
                ->authorize(fn (): bool => TenantResource::isStaff())
                ->action(function (Tenant $record): void {
                    Notification::make()
                        ->title('Onboarding link, valid for '.config('onboarding.link_ttl_hours', 72).' hours')
                        ->body(OnboardingLink::start($record))
                        ->success()
                        ->persistent()
                        ->send();
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // EditRecord fills the Livewire state with every attribute of the record, hidden fields
        // included, so tokens would sit in the page snapshot. Clients get an allowlist instead.
        if (! TenantResource::isStaff()) {
            $data = array_intersect_key($data, array_flip(self::CLIENT_VISIBLE_FIELDS));
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Defence in depth: never trust posted state for staff-only fields.
        if (! TenantResource::isStaff()) {
            $data = array_diff_key($data, array_flip(self::STAFF_ONLY_FIELDS));
        }

        return $data;
    }
}
