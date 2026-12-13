<?php

namespace App\Filament\Schemas;

use App\Enums\ShopifyConnectionState;
use App\Models\Tenant;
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
                Text::make(fn (Text $component): string => self::summary($client($component))),
                Text::make(fn (Text $component): string => self::state($client($component))->description()),
                Text::make('Only your account owner can reconnect Shopify.')
                    ->visible(fn (Text $component): bool => ! self::mayReconnect($client($component))),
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

    public static function mayReconnect(?Tenant $tenant): bool
    {
        return $tenant !== null && OnboardingLink::mayReconnect(auth()->user(), $tenant);
    }

    /**
     * @param  Closure(Component|Action): ?Tenant  $client
     */
    private static function reconnectAction(Closure $client, Closure $returnUrl): Action
    {
        return Action::make('reconnectShopify')
            ->label(fn (Action $action): string => blank($client($action)?->shopify_shop_domain) ? 'Connect Shopify' : 'Reconnect Shopify')
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (Action $action): bool => self::mayReconnect($client($action)))
            ->authorize(fn (Action $action): bool => self::mayReconnect($client($action)))
            ->modalHeading('Reconnect Shopify')
            ->modalDescription('You sign in to Shopify and approve YottoCode, then come back here. To move your app to a different store, enter that store\'s address.')
            ->modalSubmitActionLabel('Continue to Shopify')
            ->fillForm(fn (Action $action): array => ['shop_domain' => $client($action)?->shopify_shop_domain])
            ->schema([
                TextInput::make('shop_domain')
                    ->label('Shopify store address')
                    ->placeholder('your-store.myshopify.com')
                    ->required()
                    ->maxLength(255),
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
