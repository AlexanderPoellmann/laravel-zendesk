<?php

namespace AlexanderPoellmann\LaravelZendesk\Auth;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use SensitiveParameter;

/**
 * A fixed OAuth access token (auth method "token").
 */
class StaticTokenProvider implements TokenProvider
{
    public function __construct(#[SensitiveParameter] private readonly string $token)
    {
        if (trim($token) === '') {
            throw ConfigurationException::missingSetting('token', 'ZENDESK_TOKEN', 'laravel-zendesk.token_provider');
        }
    }

    public function token(): string
    {
        return $this->token;
    }

    /** A fixed token cannot be refreshed, so there is nothing to forget. */
    public function forget(#[SensitiveParameter] string $rejected): void {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]'];
    }
}
