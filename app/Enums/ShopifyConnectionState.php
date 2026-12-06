<?php

namespace App\Enums;

/**
 * Whether a client's Shopify store is connected (card 6.3), read from what is stored on the client;
 * no call to Shopify. Shown on Store details and on the Client form next to "Reconnect Shopify".
 */
enum ShopifyConnectionState: string
{
    case Connected = 'connected';
    case NeedsReconnect = 'needs_reconnect';
    case NotConnected = 'not_connected';

    public function label(): string
    {
        return match ($this) {
            self::Connected => 'Connected',
            self::NeedsReconnect => 'Needs reconnecting',
            self::NotConnected => 'Not connected',
        };
    }

    /** What it means for the client, in plain words. */
    public function description(): string
    {
        return match ($this) {
            self::Connected => 'Your app reads products and places orders in this store.',
            self::NeedsReconnect => 'Your app can\'t reach this store until Shopify is reconnected.',
            self::NotConnected => 'Connect your Shopify store so your app can show your products.',
        };
    }

    /** Filament colour for the badge. */
    public function color(): string
    {
        return match ($this) {
            self::Connected => 'success',
            self::NeedsReconnect => 'warning',
            self::NotConnected => 'gray',
        };
    }
}
