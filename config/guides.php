<?php

/*
 * Setup guides (card 5.5): addresses and names the guides tell clients to use.
 */
return [
    // Where clients send files and questions, e.g. a payment provider's Apple Pay certificate request.
    'support_email' => env('GUIDES_SUPPORT_EMAIL', 'support@yottocode.com'),

    // The address clients invite as Owner in Firebase and as Admin in App Store Connect and Google Play Console.
    'invite_email' => env('GUIDES_INVITE_EMAIL', 'support@yottocode.com'),

    // The YottoCode app's sales channel name as clients see it in Shopify (Products > Sales channels).
    'shopify_channel' => env('GUIDES_SHOPIFY_CHANNEL', 'YottoCode'),
];
