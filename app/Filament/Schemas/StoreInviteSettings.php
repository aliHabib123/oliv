<?php

namespace App\Filament\Schemas;

use App\Enums\StoreAccount;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

/**
 * App store accounts on the Client form (card 10.2), staff only, next to Firebase: the client's
 * invites to their Apple Developer and Google Play Console accounts (StoreAccount). Staff mark each
 * invite accepted, or not received with a reason the client sees on Setup. The client's App store
 * accounts step is done when both are accepted. Each action saves right away.
 */
class StoreInviteSettings
{
    public const DEFAULT_REASON = 'We haven\'t received your invite. Check that you sent it to the email address in the guide with the role it asks for, then send it again.';

    public static function make(): Section
    {
        return Section::make('App store accounts')
            ->key('store-invites')
            ->description('The client invites YottoCode to their Apple Developer and Google Play Console accounts and tells us on Setup. Accept the invite, then mark it here. Only YottoCode staff see this.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                GuideLink::inForm(Guide::DeveloperAccounts, 'guide-store-invites', label: 'Guide for the client'),
                ...array_map(fn (StoreAccount $store): Text => Text::make(fn (?Tenant $record): string => self::summary($record, $store))
                    ->key('store-invite-'.$store->value), StoreAccount::cases()),
                Actions::make(array_merge(...array_map(
                    fn (StoreAccount $store): array => [self::acceptAction($store), self::notReceivedAction($store)],
                    StoreAccount::cases(),
                )))->key('store-invite-actions'),
            ])
            ->columnSpanFull();
    }

    public static function summary(?Tenant $tenant, StoreAccount $store): string
    {
        if ($tenant === null) {
            return '';
        }

        $date = fn (string $column): string => $tenant->getAttribute($column)?->format('j M Y') ?? '';

        return $store->label().': '.match (SetupChecklist::storeInvite($tenant, $store)['status']) {
            SetupStatus::Done => 'invite accepted on '.$date($store->acceptedColumn()).'.',
            SetupStatus::NeedsAttention => 'sent back as not received. The client sees: "'.$tenant->getAttribute($store->problemColumn()).'"',
            SetupStatus::Waiting => 'the client sent the invite on '.$date($store->invitedColumn()).' ('.$store->inviteHow().'). Accept it, then press "Invite accepted".',
            default => 'not invited yet.',
        };
    }

    private static function acceptAction(StoreAccount $store): Action
    {
        return self::staffAction($store->value.'InviteAccepted')
            ->label($store->label().': invite accepted')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (Tenant $record): bool => TenantResource::isStaff() && $record->getAttribute($store->acceptedColumn()) === null)
            ->requiresConfirmation()
            ->modalHeading($store->label().' invite accepted')
            ->modalDescription('Only once you have accepted the invite and can open the client\'s account. The client sees this store ticked on Setup.')
            ->action(function (Tenant $record) use ($store): void {
                $record->forceFill([$store->acceptedColumn() => now(), $store->problemColumn() => null])->save();

                Notification::make()->success()->title($store->label().' invite marked accepted')->send();
            });
    }

    private static function notReceivedAction(StoreAccount $store): Action
    {
        return self::staffAction($store->value.'InviteNotReceived')
            ->label($store->label().': not received')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            // Only an invite the client sent and we haven't accepted: accepted stays accepted, and a store
            // the client hasn't invited us to yet has nothing to send back.
            ->visible(fn (Tenant $record): bool => TenantResource::isStaff() && SetupChecklist::storeInvite($record, $store)['status'] === SetupStatus::Waiting)
            ->modalHeading($store->label().' invite not received')
            ->modalDescription('The client\'s invite for this store goes back to them with your reason, and they send it again.')
            ->schema([
                Textarea::make('reason')
                    ->label('What the client needs to do')
                    ->helperText('Shown to the client on Setup, word for word. Write it for them.')
                    ->default(self::DEFAULT_REASON)
                    ->required()
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->action(function (Tenant $record, array $data) use ($store): void {
                $record->forceFill([
                    $store->invitedColumn() => null,
                    $store->problemColumn() => trim((string) $data['reason']),
                ])->save();

                Notification::make()->success()->title($store->label().' invite sent back to the client')->send();
            });
    }

    private static function staffAction(string $name): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => TenantResource::isStaff());
    }
}
