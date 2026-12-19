<?php

return [

    /*
    | Languages the app supports (its own screens are translated into them), each with its name
    | in itself. Staff-level: a client can offer the store's published languages that are listed
    | here (a regional variant such as en-GB counts as its language) and turns each on or off on
    | Settings > Languages (card 9.2); see App\Services\ClientLanguages. Also the languages a
    | shopper may ask the store for (Accept-Language).
    */
    'supported_languages' => [
        'en' => 'English',
        'ar' => 'العربية',
        'fr' => 'Français',
        'es' => 'Español',
        'it' => 'Italiano',
    ],

    /* A client whose languages are not known yet (or whose store lists none of the above). */
    'default_language' => 'en',

    /* Where clients write to YottoCode: named in the app status emails and set as their reply-to. */
    'support_email' => env('YOTTOCODE_SUPPORT_EMAIL') ?: 'info@yottocode.com',

    /* Country whose plan prices the sign-up page shows until the visitor picks another. */
    'pricing_country' => env('YOTTOCODE_PRICING_COUNTRY') ?: 'AE',

    /*
    | Days a client's app keeps working after their first failed subscription renewal (status
    | past_due). Paying ends the grace; after it the app API answers 404 until they pay.
    */
    'billing_grace_days' => (int) env('YOTTOCODE_BILLING_GRACE_DAYS', 7),

];
