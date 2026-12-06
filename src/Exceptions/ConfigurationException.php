<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

use Throwable;

/**
 * The package configuration is missing a value or holds one the package cannot use.
 */
class ConfigurationException extends ZendeskException
{
    public static function missingSetting(string $key, string $env, ?string $alternative = null): static
    {
        $hint = $alternative === null ? "Set {$env}." : "Set {$env} or {$alternative}.";

        return new static("Missing Zendesk configuration value [laravel-zendesk.{$key}]. {$hint}");
    }

    public static function removedAuthMethod(string $method, string $advice): static
    {
        return new static("The Zendesk authentication method [{$method}] is no longer supported (laravel-zendesk.auth, ZENDESK_AUTH_METHOD). {$advice}");
    }

    public static function unsupportedAuthMethod(string $method): static
    {
        return new static("Unsupported Zendesk authentication method [{$method}] (laravel-zendesk.auth, ZENDESK_AUTH_METHOD). Use [client_credentials], [token] or [api_token].");
    }

    public static function invalidTokenLifetime(string $value, int $min, int $max): static
    {
        return new static("Invalid Zendesk token lifetime [{$value}] (laravel-zendesk.token_lifetime, ZENDESK_TOKEN_LIFETIME). Use whole seconds from {$min} to {$max}.");
    }

    public static function invalidMaxRetryWait(string $value): static
    {
        return new static("Invalid Zendesk maximum retry wait [{$value}] (laravel-zendesk.max_retry_wait, ZENDESK_MAX_RETRY_WAIT). Use 0 or more whole seconds.");
    }

    public static function invalidTokenProvider(string $class, ?Throwable $previous = null): static
    {
        return new static(
            message: "The Zendesk token provider [{$class}] (laravel-zendesk.token_provider) cannot be resolved from the container or does not implement TokenProvider.",
            previous: $previous,
        );
    }

    public static function invalidTokenCacheStore(string $store, ?Throwable $previous = null): static
    {
        return new static(
            message: "The Zendesk token cache store [{$store}] (laravel-zendesk.token_cache_store, ZENDESK_TOKEN_CACHE_STORE) is not defined.",
            previous: $previous,
        );
    }

    public static function invalidScheme(string $scheme): static
    {
        return new static("Unsupported Zendesk scheme [{$scheme}] (laravel-zendesk.scheme, ZENDESK_SCHEME). Use [https] or [http].");
    }
}
