<?php

use Rushing\PrismCassette\Support\CassetteKey;

/*
 * Merged into the `cassette` config of rushing/laravel-cassette. Modes and stores live there.
 */
return [
    /*
    |--------------------------------------------------------------------------
    | Providers to Arm
    |--------------------------------------------------------------------------
    | Prism provider keys to intercept. '*' means all registered providers.
    | Specific keys (e.g. 'openai', 'anthropic') are overridden one-by-one via
    | PrismManager::extend().
    */
    'providers' => env('CASSETTE_PROVIDERS', '*'),

    /*
    |--------------------------------------------------------------------------
    | Key Resolver
    |--------------------------------------------------------------------------
    | FQCN of a CassetteKeyResolver. Determines how each Prism request is
    | hashed into a cassette lookup key.
    */
    'key_resolver' => CassetteKey::class,
];
