<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Enums\AppStatus;
use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Pages\SendNotification;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\AppAssetsSettings;
use App\Filament\Schemas\StoreReset;
use App\Models\Tenant;
use App\Services\AppStatusChanger;
use App\Services\Billing\ClientStatus;
use App\Services\ClientLanguages;
use App\Support\Onboarding\OnboardingLink;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class EditTenant extends EditRecord
{
    use RemembersMissingUploads;

    protected static string $resource = TenantResource::class;

    /** Fields only staff may change; the form hides them from everyone else. */
    public const STAFF_ONLY_FIELDS = [
        'status',
        'shopify_shop_domain',
        'shopify_storefront_token',
        'shopify_admin_token',
        'shopify_client_secret',
        'languages',
        'default_language',
        'firebase_service_account',
        'firebase_android_config',
        'firebase_ios_config',
        'app_icon',
        'app_splash',
        'app_splash_color',
        'app_status',
        'app_status_reason',
    ];

    /** What a client's own users may see of their record; nothing else reaches the browser. */
    public const CLIENT_VISIBLE_FIELDS = [
        'name',
        'app_key',
        'shopify_shop_domain',
        'shopify_client_id',
        'home_layout',
    ];

    /** Card 6.9: the client status the form opened with (staff only). */
    #[Locked]
    public ?string $statusOnOpen = null;

    /** Card 5.4: [status, reason] the App status section opened with (staff only). */
    #[Locked]
    public ?array $appStatusOnOpen = null;

    protected function getHeaderActions(): array
    {
        return [
            // Card 8.10: staff send this client's pushes from the Push notifications page (with Advanced data).
            Action::make('pushNotifications')
                ->label('Push notifications')
                ->icon('heroicon-o-bell')
                ->color('gray')
                ->visible(fn (): bool => TenantResource::isStaff())
                ->url(fn (Tenant $record): string => SendNotification::getUrl(['client' => $record->id])),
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

            // Card 6.6: staff may reset a client's store at any time, Live included.
            // Reloads the page afterwards, so the form shows what's left and no stale state is saved back.
            StoreReset::action(fn (?Tenant $record): ?Tenant => $record, staffOnly: true)
                ->after(fn () => $this->redirect(TenantResource::getUrl('edit', ['record' => $this->record]))),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // EditRecord fills the Livewire state with every attribute of the record, hidden fields
        // included, so tokens would sit in the page snapshot. Clients get an allowlist instead.
        if (! TenantResource::isStaff()) {
            return array_intersect_key($data, array_flip(self::CLIENT_VISIBLE_FIELDS));
        }

        // The form edits codes; the record keeps {code, name} (English when nothing is stored).
        $data['languages'] = ClientLanguages::codesOf($this->record);
        $data['default_language'] = $this->record->defaultLanguage();
        $this->statusOnOpen = $this->record->status;
        $data['app_status'] = $this->record->appStatus()->value;
        $this->appStatusOnOpen = [$data['app_status'], $this->record->app_status_reason];

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Card 6.6: a save during a store reset would write back the data the reset is deleting.
        if ($this->record->fresh()?->storeResetPending()) {
            Notification::make()->danger()->title('Not saved')
                ->body('This client\'s store is being reset. Reload the page once it has finished.')->send();
            $this->halt();
        }

        // Defence in depth: never trust posted state for staff-only fields.
        if (! TenantResource::isStaff()) {
            $data = array_diff_key($data, array_flip(self::STAFF_ONLY_FIELDS));
        }

        // Card 6.9: an untouched status is not saved (Stripe may have moved it since); a change must be
        // a suspend or a resume of the client as it is now, never a billing status of staff's choosing.
        if (array_key_exists('status', $data)) {
            $current = $this->record->fresh();

            if ($data['status'] === $this->statusOnOpen || $data['status'] === $current->status) {
                unset($data['status']);
            } elseif (! array_key_exists((string) $data['status'], ClientStatus::staffOptions($current))) {
                Notification::make()->danger()->title('Not saved')
                    ->body('Staff can only suspend a client or resume a suspended one. Reload the page to see its current status.')->send();
                $this->halt();
            } else {
                $this->statusOnOpen = (string) $data['status'];
            }
        }

        // Card 6.1: an icon or splash path must be a new upload or the client's own stored image.
        AppAssetsSettings::assertOwnPaths($this->record, $data);

        if (isset($data['languages'])) {
            // Saving the form as it opened keeps "nothing stored", so the store's languages are still read later.
            if (! ClientLanguages::hasStored($this->record) && array_values($data['languages']) === ClientLanguages::codesOf($this->record)
                && ($data['default_language'] ?? null) === $this->record->defaultLanguage()) {
                unset($data['languages'], $data['default_language']);
            } else {
                $data['languages'] = ClientLanguages::named((array) $data['languages'], $this->record);
            }
        }

        return $data;
    }

    /**
     * Card 5.3: the app status goes through AppStatusChanger (never mass assigned), which emails the
     * client's owner when it changes. Staff only: mutateFormDataBeforeSave() drops it for clients.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $status = array_key_exists('app_status', $data) ? AppStatus::tryFrom((string) $data['app_status']) : null;
        $reason = $data['app_status_reason'] ?? null;
        unset($data['app_status'], $data['app_status_reason']);

        // Left as the form opened: the status may have moved on its own since (card 5.4: e.g. this
        // save's app icon completes the Ready to publish checklist), and an untouched picker must
        // not move it back.
        $untouched = $status !== null && $this->appStatusOnOpen !== null
            && $this->appStatusOnOpen[0] === $status->value
            && (! $status->needsReason() || $this->appStatusOnOpen[1] === $reason);

        $record = parent::handleRecordUpdate($record, $data);

        if ($status !== null && ! $untouched && TenantResource::isStaff()) {
            app(AppStatusChanger::class)->change($record, $status, is_string($reason) ? $reason : null);
        }

        if ($status !== null) {
            $this->appStatusOnOpen = [$status->value, $status->needsReason() ? $reason : null];
        }

        return $record;
    }
}
