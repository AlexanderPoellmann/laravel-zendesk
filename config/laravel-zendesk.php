<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Zendesk connection
    |--------------------------------------------------------------------------
    |
    | Anonymous operations, such as anonymous requests and uploads, only need the
    | subdomain. Authenticated operations use one of three modes (auth):
    |
    | client_credentials  An OAuth confidential client: the package fetches
    |                     access tokens with client_id and client_secret (see
    |                     "OAuth" below). The default and the recommended mode.
    | token               A fixed OAuth access token in token, or the class in
    |                     token_provider that supplies one.
    | api_token           The agent's email address in username and an API token
    |                     in token, sent as Basic auth. Deprecated: Zendesk
    |                     deactivates all API tokens on 2027-04-30.
    |
    */
    'subdomain' => env('ZENDESK_SUBDOMAIN'),
    'auth' => env('ZENDESK_AUTH_METHOD', 'client_credentials'),
    // api_token only: the agent's email address.
    'username' => env('ZENDESK_USERNAME'),
    // token: the OAuth access token. api_token: the API token.
    'token' => env('ZENDESK_TOKEN'),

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
    // A plain hostname: no scheme, port or path.
    'hostname' => env('ZENDESK_HOSTNAME', 'zendesk.com'),
    // Null uses the scheme's default port: 443 for https, 80 for http.
    'port' => env('ZENDESK_PORT'),
    // Seconds, greater than 0. Not cast here, so an invalid value is reported
    // instead of becoming 0, which Guzzle reads as "no timeout".
    'connect_timeout' => env('ZENDESK_CONNECT_TIMEOUT', 5),
    'timeout' => env('ZENDESK_TIMEOUT', 30),
    // The longest Retry-After, in seconds, that a retried read or token
    // request waits for. A longer one ends the retries at once.
    'max_retry_wait' => env('ZENDESK_MAX_RETRY_WAIT', 10),
    // Seconds from the start of the first attempt by which every retry of a
    // read or token request ends: a retry starts only with at least 1 second
    // left after its wait, and that time left is its timeout. 0 turns retries off.
    'max_retry_duration' => env('ZENDESK_MAX_RETRY_DURATION', 20),
];
