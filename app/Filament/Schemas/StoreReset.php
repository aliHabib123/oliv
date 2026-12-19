<?php

namespace App\Filament\Schemas;

use App\Models\Tenant;
use App\Services\ClientStoreReset;
use App\Support\Onboarding\OnboardingLink;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Livewire\Component as LivewireComponent;

/**
 * Card 6.6: "Reset store", in the danger zone of Store details (the client's owner, until the app
 * is live on either platform, card 10.4) and in the Client form's header (staff, at any time).
 * The user types the client's name to confirm; ClientStoreReset queues the reset. The owner goes to step 1 of onboarding, which
 * waits for the reset to finish; staff stay on the Client form.
 */
class StoreReset
{
    public const NAME_MISMATCH = 'Type the store name exactly as shown.';

    /**
     * The danger zone section for Store details.
     *
     * @param  Closure(): ?Tenant  $tenant
     */
    public static function section(Closure $tenant): Section
    {
        $client = fn (Component|Action $component): ?Tenant => $component->evaluate($tenant);

        return Section::make('Reset store')
            ->key('store-reset')
            ->description('Start again from the first setup step. Everything you set up is deleted: home screen, welcome screens, landing pages, branding and uploaded images, categories, payment providers, the Shopify connection, and your shoppers\' devices, carts and checkouts. Your login, your team and your plan stay.')
            ->extraAttributes(['class' => 'yc-danger-zone'])
            ->schema([
                Text::make(fn (Text $component): string => self::unavailableReason($client($component)) ?? '')
                    ->visible(fn (Text $component): bool => self::unavailableReason($client($component)) !== null),
                Actions::make([self::action($tenant)])->key('store-reset-actions'),
            ]);
    }

    /**
     * @param  Closure(): ?Tenant  $tenant  evaluated by Filament (so `?Tenant $record` works)
     * @param  bool  $staffOnly  the Client form's copy: offered to staff only (clients use Store details)
     */
    public static function action(Closure $tenant, bool $staffOnly = false): Action
    {
        $client = fn (Action $action): ?Tenant => $action->evaluate($tenant);
        $allowed = fn (Action $action): bool => (! $staffOnly || (bool) auth()->user()?->hasRole('super_admin'))
            && self::mayRequest($client($action));

        return Action::make('resetStore')
            ->label('Reset store')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalHeading(fn (Action $action): string => 'Reset '.($client($action)?->name ?? 'store').'?')
            ->modalDescription('Everything set up for this app is deleted for good and setup starts again at step 1. The login, the team and the plan stay. This can\'t be undone.')
            ->modalSubmitActionLabel('Delete everything and start again')
            ->schema(fn (Action $action): array => [
                TextInput::make('confirmation')
                    ->label('Type the store name to confirm')
                    ->helperText('Store name: '.($client($action)?->name ?? ''))
                    ->required()
                    ->autocomplete(false)
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($action, $client): void {
                        if (! is_string($value) || trim($value) !== (string) $client($action)?->name) {
                            $fail(self::NAME_MISMATCH);
                        }
                    }),
            ])
            ->action(function (Action $action, LivewireComponent $livewire) use ($client): void {
                $tenant = $client($action);
                $user = auth()->user();

                if (! $tenant instanceof Tenant || ! app(ClientStoreReset::class)->request($tenant, $user)) {
                    Notification::make()->danger()->title('The store was not reset')
                        ->body('A reset may already be running, or the app is live. Reload the page and try again.')->send();

                    return;
                }

                if ($user->hasRole('super_admin')) {
                    Notification::make()->success()->title('Reset started')
                        ->body("{$tenant->name} is being reset. You'll get a notification when it's done.")->send();

                    return;
                }

                $livewire->redirect(OnboardingLink::start($tenant));
            });
    }

    public static function mayRequest(?Tenant $tenant): bool
    {
        return $tenant !== null && ClientStoreReset::mayRequest(auth()->user(), $tenant);
    }

    /** Why the signed-in user can't reset this store now, in their words; null when they can. */
    public static function unavailableReason(?Tenant $tenant): ?string
    {
        if ($tenant === null || self::mayRequest($tenant)) {
            return null;
        }

        if ($tenant->storeResetPending()) {
            return 'Your store is being reset. This page is out of date until it finishes.';
        }

        if (! OnboardingLink::isOwner(auth()->user(), $tenant)) {
            return 'Only your account owner can reset the store.';
        }

        if ($tenant->hasLivePlatform()) {
            return 'Your app is live in a store, so the store can\'t be reset here. Contact us if you need to start again.';
        }

        return null;
    }
}
