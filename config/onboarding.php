<?php

return [

    /*
    | Onboarding links are temporary signed URLs. Every step page issues fresh
    | links, so this is how long a link may sit unused before it stops working.
    */
    'link_ttl_hours' => (int) env('ONBOARDING_LINK_TTL_HOURS', 72),

];
