<?php

namespace AlexanderPoellmann\LaravelZendesk\Auth;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Http\ErrorMapper;
use AlexanderPoellmann\LaravelZendesk\Http\RetryPolicy;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException as HttpRequestException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

/**
 * Fetches OAuth access tokens with the client_credentials grant and caches them encrypted.
 *
 * Zendesk issues no refresh token for this grant, so an expired token is simply replaced
 * by a new one. Concurrent workers may each fetch a token; there is no lock.
 *
 * The token request is retried like a read (RetryPolicy). Its exceptions never carry a
 * request or response body and chain no HTTP client exception: the request holds the
 * client secret, and a response may hold a token.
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

    private const string METHOD = 'POST';

    private readonly RetryPolicy $retries;

    /**
     * @param  Closure(): PendingRequest  $request  A new JSON request without credentials or base URL.
     * @param  int  $maxRetryWait  The longest Retry-After, in seconds, a retry waits for.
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
        int $maxRetryWait = 10,
    ) {
        if ($lifetime < self::MIN_LIFETIME || $lifetime > self::MAX_LIFETIME) {
            throw ConfigurationException::invalidTokenLifetime((string) $lifetime, self::MIN_LIFETIME, self::MAX_LIFETIME);
        }

        $this->retries = new RetryPolicy($maxRetryWait);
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
        $response = $this->sendTokenRequest();

        // Decoded with flags 0, so an app-wide JSON_THROW_ON_ERROR default cannot turn
        // an unexpected body into a JsonException.
        $json = ErrorMapper::decode($response->body());
        $token = is_array($json) ? ($json['access_token'] ?? null) : null;

        if (! is_array($json) || ! is_string($token) || $token === '') {
            throw UnexpectedResponseException::tokenResponseWithout(self::OPERATION, self::METHOD, $this->tokenUrl, $response, 'access_token');
        }

        $expiresIn = $json['expires_in'] ?? null;

        return [$token, is_int($expiresIn) || (is_string($expiresIn) && ctype_digit($expiresIn)) ? (int) $expiresIn : null];
    }

    /**
     * Send the token request and return its 2xx response: retried after a connection failure,
     * 408, 429 or 5xx, never after another 4xx.
     */
    private function sendTokenRequest(): Response
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = ($this->request)()->send(self::METHOD, $this->tokenUrl, ['json' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => $this->scope,
                    'expires_in' => $this->lifetime,
                ]]);
            } catch (HttpConnectionException $exception) {
                if ($this->retries->waitBeforeRetry($attempt, null)) {
                    continue;
                }

                throw ErrorMapper::tokenConnectionFailure(self::OPERATION, self::METHOD, $this->tokenUrl, $exception, $this->clientSecret);
            } catch (HttpRequestException $exception) {
                // Only when a transport error carried a response; the response is used, the exception dropped.
                $response = $exception->response;
            }

            if ($response->successful()) {
                return $response;
            }

            if (RetryPolicy::isRetryableStatus($response->status()) && $this->retries->waitBeforeRetry($attempt, $response)) {
                continue;
            }

            throw ErrorMapper::tokenResponse(self::OPERATION, self::METHOD, $this->tokenUrl, $response, $this->clientSecret);
        }
    }
}
