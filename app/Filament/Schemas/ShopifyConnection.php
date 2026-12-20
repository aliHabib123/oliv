<?php

namespace App\Filament\Schemas;

use App\Enums\ShopifyConnectionState;
use App\Filament\Guides\Guide;
use App\Models\Tenant;
use App\Services\Setup\SetupEditing;
use App\Services\Shopify\ShopifyConnectException;
use App\Services\Shopify\ShopifyConnectFlow;
use App\Support\ClientTime;
use App\Support\Onboarding\OnboardingLink;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Livewire\Component as LivewireComponent;

/**
 * Card 6.3: the client's Shopify connection on Store details (the client's owner and admins) and
 * on the Client form (staff). Shows the connected store and its state; "Reconnect Shopify" runs
 * the same OAuth connect as onboarding step 1 (ShopifyConnectFlow) and Shopify sends the user back
 * to this page. Who may reconnect is the onboarding rule: the client's owner or staff.
 */
class ShopifyConnection
{
    /**
     * @param  Closure(): ?Tenant  $tenant  evaluated by Filament (so `?Tenant $record` works)
     * @param  Closure(): string  $returnUrl  the page Shopify sends the user back to
     */
    public static function make(Closure $tenant, Closure $returnUrl): Section
    {
        $client = fn (Component|Action $component): ?Tenant => $component->evaluate($tenant);

        return Section::make('Shopify')
            ->key('shopify-connection')
            ->description('The Shopify store your app sells from.')
            ->afterHeader([
                Text::make(fn (Text $component): string => self::state($client($component))->label())
                    ->badge()
                    ->color(fn (Text $component): string => self::state($client($component))->color()),
            ])
            ->schema([
                // Card 10.12: closed after submitting (a broken connection can still be fixed), or reopened.
                SetupStepNotice::make('shopify', $tenant),
                Text::make(fn (Text $component): string => self::summary($client($component))),
                Text::make(fn (Text $component): string => self::state($client($component))->description()),
                Text::make('Only your account owner can reconnect Shopify.')
                    ->visible(fn (Text $component): bool => ! self::mayReconnect($client($component))),
                // Card 8.3: why the last try from this page didn't finish, until the next try.
                Text::make(fn (Text $component): string => 'Last try didn’t finish: '.self::lastFailure($client($component)))
                    ->key('shopify-connection-failure')
                    ->color('danger')
                    ->visible(fn (Text $component): bool => self::mayReconnect($client($component)) && self::lastFailure($client($component)) !== null),
                Actions::make([self::reconnectAction($client, $returnUrl)])->key('shopify-connection-actions'),
            ]);
    }

    public static function state(?Tenant $tenant): ShopifyConnectionState
    {
        return $tenant?->shopifyConnectionState() ?? ShopifyConnectionState::NotConnected;
    }

    public static function summary(?Tenant $tenant): string
    {
        if (blank($tenant?->shopify_shop_domain)) {
            return 'Store: none yet.';
        }

        $since = ClientTime::format($tenant->shopify_connected_at, $tenant->timezoneName());

        return "Store: {$tenant->shopify_shop_domain}".($since ? ", connected on {$since}." : '.');
    }

    /** Card 8.3: why this client's last connect from the portal, in this browser, didn't finish. */
    public static function lastFailure(?Tenant $tenant): ?string
    {
        return $tenant !== null ? ShopifyConnectFlow::lastFailure(app('session.store'), $tenant) : null;
    }

    public static function mayReconnect(?Tenant $tenant): bool
    {
        return $tenant !== null && OnboardingLink::mayReconnect(auth()->user(), $tenant);
    }

    /**
     * Card 10.12: the store step is closed for the signed-in user (sent to YottoCode). Only the same
     * store can be connected again, and only while its connection needs fixing.
     */
    public static function sameStoreOnly(?Tenant $tenant): bool
    {
        return $tenant !== null && ! app(SetupEditing::class)->mayEdit(auth()->user(), $tenant, 'shopify');
    }

    /** Whether "Reconnect Shopify" shows: allowed, and while closed only to fix a broken connection. */
    private static function showsReconnect(?Tenant $tenant): bool
    {
        return self::mayReconnect($tenant)
            && (! self::sameStoreOnly($tenant) || self::state($tenant) !== ShopifyConnectionState::Connected);
    }

    /**
     * @param  Closure(Component|Action): ?Tenant  $client
     */
    private static function reconnectAction(Closure $client, Closure $returnUrl): Action
    {
        return Action::make('reconnectShopify')
            ->label(fn (Action $action): string => match (true) {
                self::lastFailure($client($action)) !== null => 'Try again',
                blank($client($action)?->shopify_shop_domain) => 'Connect Shopify',
                default => 'Reconnect Shopify',
            })
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (Action $action): bool => self::showsReconnect($client($action)))
            ->authorize(fn (Action $action): bool => self::showsReconnect($client($action)))
            ->modalHeading(fn (Action $action): string => blank($client($action)?->shopify_shop_domain) ? 'Connect Shopify' : 'Reconnect Shopify')
            ->modalDescription(fn (Action $action): string => self::sameStoreOnly($client($action))
                ? 'You sign in to Shopify and approve YottoCode, then come back here. Your app was sent to YottoCode with this store, so you can only connect the same store again.'
                : 'You sign in to Shopify and approve YottoCode, then come back here. To move your app to a different store, enter that store\'s address.')
            ->modalSubmitActionLabel('Continue to Shopify')
            ->fillForm(fn (Action $action): array => ['shop_domain' => $client($action)?->shopify_shop_domain])
            ->schema([
                // Card 8.3: what to check before going to Shopify, with the guide for when it goes wrong.
                View::make('guides.partials.shopify-before-connect')
                    ->key('shopify-before-connect')
                    ->viewData(fn (): array => [
                        'helpUrl' => Guide::Shopify->canRead() ? Guide::Shopify->url('trouble') : null,
                        'helpNewTab' => true,
                    ]),
                TextInput::make('shop_domain')
                    ->label('Shopify store address')
                    ->placeholder('your-store.myshopify.com')
                    ->required()
                    ->maxLength(255)
                    // Card 10.12: the same store only (ShopifyConnectFlow refuses another on the server).
                    ->readOnly(fn (TextInput $component): bool => self::sameStoreOnly($client($component))),
            ])
            ->action(function (array $data, Action $action, LivewireComponent $livewire) use ($client, $returnUrl): void {
                $tenant = $client($action);

                try {
                    $url = app(ShopifyConnectFlow::class)->begin(
                        app('session.store'),
                        $tenant,
                        (string) $data['shop_domain'],
                        auth()->user(),
                        (string) $action->evaluate($returnUrl),
                    );
                } catch (ShopifyConnectException $e) {
                    Notification::make()->danger()->title('Shopify was not reconnected')->body($e->getMessage())->send();

                    return;
                }

                $livewire->redirect($url);
            });
    }
}
