<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Zendesk connection
    |--------------------------------------------------------------------------
    |
    | Anonymous requests only need the subdomain. Authenticated operations use
    | either an API token with a username (basic) or an OAuth access token.
    |
    */
    'subdomain' => env('ZENDESK_SUBDOMAIN'),
    'username' => env('ZENDESK_USERNAME'),
    'token' => env('ZENDESK_TOKEN'),
    // Null defers to services.zendesk.auth, then automatic authentication.
    'auth' => env('ZENDESK_AUTH_METHOD'),

    /*
    |--------------------------------------------------------------------------
    | HTTP client
    |--------------------------------------------------------------------------
    */
    'scheme' => env('ZENDESK_SCHEME', 'https'),
    'hostname' => env('ZENDESK_HOSTNAME', 'zendesk.com'),
    'port' => (int) env('ZENDESK_PORT', 443),
    'connect_timeout' => (float) env('ZENDESK_CONNECT_TIMEOUT', 5),
    'timeout' => (float) env('ZENDESK_TIMEOUT', 30),
];
