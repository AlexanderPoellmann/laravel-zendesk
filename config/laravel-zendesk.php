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
    // New values (HTTP core): client_credentials, token, api_token.
    'auth' => env('ZENDESK_AUTH_METHOD'),

    /*
    |--------------------------------------------------------------------------
    | OAuth
    |--------------------------------------------------------------------------
    |
    | client_credentials fetches access tokens for an OAuth confidential client
    | and caches them encrypted until shortly before they expire.
    |
    */
    'client_id' => env('ZENDESK_CLIENT_ID'),
    'client_secret' => env('ZENDESK_CLIENT_SECRET'),
    'scope' => env('ZENDESK_SCOPE', 'read write'),
    // Requested token lifetime in seconds (300 to 172800).
    'token_lifetime' => env('ZENDESK_TOKEN_LIFETIME', 1800),
    // Cache store for access tokens. Null uses the default cache store.
    'token_cache_store' => env('ZENDESK_TOKEN_CACHE_STORE'),
    // For token: a container-resolvable class implementing TokenProvider,
    // used instead of the fixed token.
    'token_provider' => null,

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
    // HTTP core: the longest Retry-After, in seconds, that a retried read or
    // token request waits for. A longer one ends the retries at once.
    'max_retry_wait' => env('ZENDESK_MAX_RETRY_WAIT', 10),
];
