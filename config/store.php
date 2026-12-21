<?php

return [
    // fake | woocommerce. Testing, staging and local always use fake.
    'driver' => env('STORE_DRIVER', 'fake'),

    // Staging connected to a TEST website only: send order statuses (Record verified) to it for real; prices and stock stay fake.
    'order_status_live' => (bool) env('STORE_ORDER_STATUS_LIVE', false),

    // Staging joined to its own test website (webiqs, owner 2026-12-21: staging with staging, production with production):
    // stock statuses and pre-order days go to it for real too.
    'catalog_live' => (bool) env('STORE_CATALOG_LIVE', false),

    // Which website order statuses IQS sets as an order moves here: record-verified only unless more are listed, any of
    // record-verified, no-response, on-hold, call-verified, courier-processin (Courier Processing), completed, returned, cancelled.
    'order_statuses' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_ORDER_STATUSES', 'record-verified'))))),

    // What a product change may send to the website: any of price, stock_status, content. Stock only unless set, so a
    // wrong price or text typed here never reaches customers; the website stays the place for prices and texts.
    'push_fields' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_PUSH_FIELDS', 'stock_status'))))),

    // What a product changed on the website brings here (its "Product updated" webhook): all (the website is the master,
    // as when products were first brought in), or name,pictures only: price and stock are kept as they are here,
    // because those now go from here to the website.
    'pull_fields' => env('STORE_PULL_FIELDS', 'all'),

    'woocommerce' => [
        'url' => env('WOO_URL'),
        'key' => env('WOO_KEY'),
        'secret' => env('WOO_SECRET'),
        'webhook_secret' => env('WOO_WEBHOOK_SECRET'),
    ],
];
