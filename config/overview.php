<?php

return [

    /*
    | Staff Overview, "Clients needing attention": a paid order that could not be created
    | in the store is always flagged. Other failed checkouts (mostly shoppers' declined
    | payments) are flagged once a client has at least this many in the last 24 hours.
    */
    'checkout_failures_threshold' => (int) env('OVERVIEW_CHECKOUT_FAILURES_THRESHOLD', 3),

];
