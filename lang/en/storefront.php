<?php

// The app's own words around a client's content (card 3.18): drawn in the portal's phone previews
// and used as starting text a client can change (e.g. the welcome button). One file per language the
// app supports (config yottocode.supported_languages); a language without a file gets English in the
// previews and English starting text under its code (App\Services\ClientLanguages::builtInText).
// Keep lang/ar/storefront.php in step.
return [
    'welcome' => [
        'skip' => 'Skip',
        'next' => 'Next',
        'button_label' => 'Get started',
    ],
    'home' => [
        'see_all' => 'See all',
        'view_all' => 'View All',
        'shop' => 'Shop',
    ],
];
