<?php

/*
| Which installed modules boot in this deployment. The manager's provider reads this
| once, at boot. See docs/MODULE_ARCHITECTURE.md and ADR 0018.
|
| A module boots when it is required, or its manifest sets default_enabled, or MODULES_ENABLED
| names it. MODULES_DISABLED overrides the last two, and cannot switch off a required module.
*/

return [
    'paths' => [base_path('modules'), ...array_filter(explode(',', (string) env('MODULES_EXTRA_PATHS', '')))],

    // One broken optional module is left out and reported rather than taking down every store.
    'isolate_failures' => true,

    // The core's own classes need these, and module-manager-filament is the page that toggles modules.
    'required' => [
        'module-manager',
        'module-manager-filament',
        'tenancy',
        'users-roles',
        'payment-contracts',
        'payment-core',
        'shipping-contracts',
        'shipping-core',
    ],

    // Default-enabled foundation, contracts, and shipping provider modules that ship with the
    // application, merged with MODULES_ENABLED. MODULES_DISABLED can still switch any of these off.
    'enabled' => array_values(array_unique([
        'affiliate-contracts',
        'passkeys',
        'shipping-dhl',
        'shipping-easypost',
        'shipping-fedex',
        'shipping-royalmail',
        'shipping-shipengine',
        'shipping-shippo',
        'shipping-ups',
        ...array_filter(explode(',', (string) env('MODULES_ENABLED', ''))),
    ])),
    'disabled' => array_values(array_filter(explode(',', (string) env('MODULES_DISABLED', '')))),

    'cache' => (bool) env('MODULES_CACHE', false),
    'cache_path' => base_path('bootstrap/cache/liberu-modules.php.cache'),
];
