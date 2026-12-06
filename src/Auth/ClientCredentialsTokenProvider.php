<?php

namespace AlexanderPoellmann\LaravelZendesk\Auth;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

/**
 * Fetches OAuth access tokens with the client_credentials grant and caches them encrypted.
 *
 * Zendesk issues no refresh token for this grant, so an expired token is simply replaced
 * by a new one. Concurrent workers may each fetch a token; there is no lock.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/oauth/grant_type_tokens/
 */
class ClientCredentialsTokenProvider implements TokenProvider
{
    public const int MIN_LIFETIME = 300;

    public const int MAX_LIFETIME = 172800;

    /** Seconds a cached token is dropped before Zendesk expires it. */
    public const int EXPIRY_MARGIN = 60;

    private const string OPERATION = 'fetch access token';

    /**
     * @param  Closure(): PendingRequest  $request  A new JSON request without credentials or base URL.
     */
    public function __construct(
        private readonly Closure $request,
        private readonly CacheRepository $cache,
        private readonly StringEncrypter $encrypter,
        private readonly string $tokenUrl,
        private readonly string $subdomain,
        private readonly string $clientId,
        #[SensitiveParameter] private readonly string $clientSecret,
        private readonly string $scope,
        private readonly int $lifetime,
    ) {
        if ($lifetime < self::MIN_LIFETIME || $lifetime > self::MAX_LIFETIME) {
            throw ConfigurationException::invalidTokenLifetime((string) $lifetime, self::MIN_LIFETIME, self::MAX_LIFETIME);
        }
    }

    public function token(): string
    {
        $cached = $this->cachedToken();

        if ($cached !== null) {
            return $cached;
        }

        [$token, $expiresIn] = $this->fetchToken();
        $ttl = ($expiresIn ?? $this->lifetime) - self::EXPIRY_MARGIN;

        if ($ttl > 0) {
            $this->cache->put($this->cacheKey(), $this->encrypter->encryptString($token), $ttl);
        }

        return $token;
    }

    public function forget(): void
    {
        $this->cache->forget($this->cacheKey());
    }

    /**
     * Built from subdomain, client ID and scope, so changing any of them never reuses a token.
     * The client secret is deliberately not part of the key.
     */
    public function cacheKey(): string
    {
        return 'laravel-zendesk:access-token:'.hash('sha256', implode("\n", [$this->subdomain, $this->clientId, $this->scope]));
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'tokenUrl' => $this->tokenUrl,
            'subdomain' => $this->subdomain,
            'clientId' => $this->clientId,
            'clientSecret' => '[redacted]',
            'scope' => $this->scope,
            'lifetime' => $this->lifetime,
        ];
    }

    private function cachedToken(): ?string
    {
        $key = $this->cacheKey();
        $payload = $this->cache->get($key);

        if ($payload === null) {
            return null;
        }

        if (is_string($payload)) {
            try {
                $token = $this->encrypter->decryptString($payload);

                if ($token !== '') {
                    return $token;
                }
            } catch (DecryptException) {
                // Corrupt, or encrypted with a previous APP_KEY: drop it and fetch a new token.
            }
        }

        $this->cache->forget($key);

        return null;
    }

    /** @return array{0: string, 1: int|null} The token and the expires_in Zendesk returned, if any. */
    private function fetchToken(): array
    {
        // Responses are decoded with flags 0 throughout, so an app-wide JSON_THROW_ON_ERROR
        // default cannot turn an HTML error page into a JsonException.
        try {
            $response = ($this->request)()->post($this->tokenUrl, [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'scope' => $this->scope,
                'expires_in' => $this->lifetime,
            ]);
        } catch (ConnectionException $exception) {
            throw ZendeskException::requestFailed(self::OPERATION, $exception);
        }

        if (! $response->successful()) {
            throw new ZendeskException($this->failureMessage($response));
        }

        $token = $response->json('access_token', flags: 0);

        if (! is_string($token) || $token === '') {
            throw new ZendeskException(sprintf(
                'Zendesk operation [%s] returned HTTP status %d without [access_token].',
                self::OPERATION,
                $response->status(),
            ));
        }

        $expiresIn = $response->json('expires_in', flags: 0);

        return [$token, is_int($expiresIn) || (is_string($expiresIn) && ctype_digit($expiresIn)) ? (int) $expiresIn : null];
    }

    /** Status and Zendesk's error fields only: never the request body, the secret or a token. */
    private function failureMessage(Response $response): string
    {
        $message = sprintf('Zendesk operation [%s] failed with HTTP status %d', self::OPERATION, $response->status());
        $error = $this->errorField($response, 'error');
        $description = $this->errorField($response, 'error_description');

        if ($error !== null) {
            $message .= ": {$error}";
        }

        if ($description !== null) {
            $message .= $error === null ? ": {$description}" : " ({$description})";
        }

        return $message.'.';
    }

    private function errorField(Response $response, string $key): ?string
    {
        $value = $response->json($key, flags: 0);

        if (! is_string($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/[[:cntrl:]]+/', ' ', $value));
        $value = str_replace($this->clientSecret, '[redacted]', $value);

        return $value === '' ? null : mb_strimwidth($value, 0, 300, '...');
    }
}
