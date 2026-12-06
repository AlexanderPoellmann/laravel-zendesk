<?php

namespace AlexanderPoellmann\LaravelZendesk\Auth;

use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;

enum AuthMethod: string
{
    /** OAuth confidential client, client_credentials grant. */
    case ClientCredentials = 'client_credentials';

    /** A fixed OAuth access token, or a custom TokenProvider. */
    case Token = 'token';

    /** Email and API token via Basic auth. Deprecated: Zendesk deactivates API tokens on 2027-04-30. */
    case ApiToken = 'api_token';

    /**
     * Parse the laravel-zendesk.auth config value. Null or empty selects client_credentials.
     *
     * @throws ConfigurationException
     */
    public static function fromConfig(mixed $value): self
    {
        if ($value === null) {
            return self::ClientCredentials;
        }

        if (! is_string($value)) {
            throw ConfigurationException::unsupportedAuthMethod(get_debug_type($value));
        }

        $method = strtolower(trim($value));

        if ($method === '') {
            return self::ClientCredentials;
        }

        return self::tryFrom($method) ?? throw match ($method) {
            'basic' => ConfigurationException::removedAuthMethod($method, 'Use [api_token] instead, or better switch to [client_credentials]: Zendesk deactivates API tokens on 2027-04-30.'),
            'oauth' => ConfigurationException::removedAuthMethod($method, 'Use [token] instead.'),
            'auto' => ConfigurationException::removedAuthMethod($method, 'Set one of [client_credentials], [token] or [api_token] explicitly; [client_credentials] is recommended.'),
            default => ConfigurationException::unsupportedAuthMethod($method),
        };
    }
}
