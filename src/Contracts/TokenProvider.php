<?php

namespace AlexanderPoellmann\LaravelZendesk\Contracts;

/**
 * Supplies the OAuth access token sent as a Bearer token on authenticated requests.
 */
interface TokenProvider
{
    /**
     * Return a usable access token, fetching a new one if needed.
     */
    public function token(): string;

    /**
     * Drop any stored token so the next token() call fetches a new one.
     */
    public function forget(): void;
}
