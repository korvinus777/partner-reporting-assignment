<?php

/*
|--------------------------------------------------------------------------
| Partner report feeds
|--------------------------------------------------------------------------
|
| The array key is the value stored in partner_reports.partner. It is also
| the value the dashboard sends as ?partner= to /reports/partners-summary.
|
| 'campaigns' maps a partner tracking code to our campaign id. A code that
| is not listed is still imported, with campaign = NULL ("unassigned"), so
| the daily totals keep matching the partner portal.
|
*/

return [
    // Northbank ZA reports Net Commission in ZAR. It is stored in ZAR cents.
    'northbank-za' => [
        'campaigns' => [
            'NB-A' => 101,
            'NB-B' => 202,
        ],
    ],
];
