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
     * Zendesk rejected this token with 401: drop it, so the next token() call returns another one.
     *
     * Drop the stored token only if it is still $rejected. Another worker may already have
     * replaced it with a fresh token, which must be kept.
     */
    public function forget(#[\SensitiveParameter] string $rejected): void;
}
