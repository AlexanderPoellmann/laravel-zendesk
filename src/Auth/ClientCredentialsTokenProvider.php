<?php

namespace AlexanderPoellmann\LaravelZendesk\Auth;

use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Http\Deadline;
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
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * Fetches OAuth access tokens with the client_credentials grant and caches them encrypted.
 *
 * Zendesk issues no refresh token for this grant, so an expired token is simply replaced
 * by a new one. Concurrent workers may each fetch a token; there is no lock.
 *
 * The cache entry is the token and its expiry, encrypted together as JSON. After the first read
 * or fetch, this instance keeps both in memory and uses them without the cache until the token
 * expires or forget() drops it. ZendeskConnection is scoped, so every request, Octane request
 * and queue job starts with a new instance and an empty memory.
 *
 * The token request is retried like a read (RetryPolicy) and, inside withTimeout(), ends by the
 * deadline. Its exceptions never carry a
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

    /** @var array{token: string, expires_at: int}|null The token in use and when to stop using it, as a Unix timestamp. */
    private ?array $remembered = null;

    /**
     * @param  Closure(): PendingRequest  $request  A new JSON request without credentials or base URL.
     * @param  int  $maxRetryWait  The longest Retry-After, in seconds, a retry waits for.
     * @param  int  $maxRetryDuration  Seconds after the first attempt after which no retry starts; 0 disables retries.
     * @param  (Closure(): ?Deadline)|null  $deadline  The deadline now in force, asked for on every fetch: this provider outlives a withTimeout() callback.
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
        int $maxRetryDuration = 20,
        private readonly ?Closure $deadline = null,
    ) {
        if ($lifetime < self::MIN_LIFETIME || $lifetime > self::MAX_LIFETIME) {
            throw ConfigurationException::invalidTokenLifetime((string) $lifetime, self::MIN_LIFETIME, self::MAX_LIFETIME);
        }

        $this->retries = new RetryPolicy($maxRetryWait, $maxRetryDuration);
    }

    /**
     * The token in memory, else the cached one, else a new one from Zendesk.
     */
    public function token(): string
    {
        if ($this->remembered !== null && self::now() < $this->remembered['expires_at']) {
            return $this->remembered['token'];
        }

        $this->remembered = $this->cachedToken();

        if ($this->remembered !== null) {
            return $this->remembered['token'];
        }

        [$token, $expiresIn] = $this->fetchToken();
        $ttl = ($expiresIn ?? $this->lifetime) - self::EXPIRY_MARGIN;

        if ($ttl > 0) {
            $entry = ['token' => $token, 'expires_at' => self::now() + $ttl];
            $this->cache->put($this->cacheKey(), $this->encrypter->encryptString((string) json_encode($entry)), $ttl);
            $this->remembered = $entry;
        }

        return $token;
    }

    /**
     * A new token from Zendesk, sent with the configured client secret: neither read from nor
     * written to the cache or this instance's memory, so the token in use stays as it is.
     *
     * @internal For zendesk:check, which must prove the configured secret works even while
     *           a token fetched with a previous secret is still cached.
     */
    public function fetchFresh(): string
    {
        return $this->fetchToken()[0];
    }

    /**
     * Drop the token from memory and from the cache, but only where it is still $rejected: a
     * fresh token another worker has cached meanwhile is kept. An entry that cannot be read is
     * dropped as well.
     *
     * Reading and deleting the entry are two cache operations, not one atomic step.
     */
    public function forget(#[SensitiveParameter] string $rejected): void
    {
        if ($this->remembered !== null && hash_equals($this->remembered['token'], $rejected)) {
            $this->remembered = null;
        }

        $key = $this->cacheKey();
        $payload = $this->cache->get($key);

        if ($payload === null) {
            return;
        }

        $entry = $this->decode($payload);

        if ($entry === null || hash_equals($entry['token'], $rejected)) {
            $this->cache->forget($key);
        }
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
            'remembered' => $this->remembered === null ? null : ['token' => '[redacted]', 'expires_at' => $this->remembered['expires_at']],
        ];
    }

    /** @return array{token: string, expires_at: int}|null */
    private function cachedToken(): ?array
    {
        $key = $this->cacheKey();
        $payload = $this->cache->get($key);

        if ($payload === null) {
            return null;
        }

        $entry = $this->decode($payload);

        if ($entry !== null && self::now() < $entry['expires_at']) {
            return $entry;
        }

        // Unreadable, or expired by the clock although the store still holds it: drop it.
        $this->cache->forget($key);

        return null;
    }

    /**
     * A cache entry as token and expiry; null when it is corrupt, encrypted with a previous
     * APP_KEY, or not in this format.
     *
     * @return array{token: string, expires_at: int}|null
     */
    private function decode(mixed $payload): ?array
    {
        if (! is_string($payload)) {
            return null;
        }

        try {
            $json = $this->encrypter->decryptString($payload);
        } catch (DecryptException) {
            return null;
        }

        $entry = json_decode($json, true);
        $token = is_array($entry) ? ($entry['token'] ?? null) : null;
        $expiresAt = is_array($entry) ? ($entry['expires_at'] ?? null) : null;

        if (! is_string($token) || $token === '' || ! is_int($expiresAt)) {
            return null;
        }

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    private static function now(): int
    {
        return Carbon::now()->getTimestamp();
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
     * 408, 429 or 5xx, never after another 4xx. The first attempt gets the full timeout, each
     * retry at most the time left of max_retry_duration. With a deadline, no attempt goes past it,
     * and none starts with less than Deadline::MIN_REQUEST_SECONDS left.
     */
    private function sendTokenRequest(): Response
    {
        $deadline = $this->deadline === null ? null : ($this->deadline)();
        $startedAt = RetryPolicy::now();
        // Seconds left for the current retry; null for the first attempt.
        $left = null;

        for ($attempt = 1; ; $attempt++) {
            $deadline?->assertTimeLeft(self::OPERATION, self::METHOD, $this->tokenUrl);
            $request = ($this->request)();

            if ($left !== null) {
                $request = RetryPolicy::limitTimeout($request, $left);
            }

            $request = $deadline?->limit($request) ?? $request;

            try {
                $response = $request->send(self::METHOD, $this->tokenUrl, ['json' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => $this->scope,
                    'expires_in' => $this->lifetime,
                ]]);
            } catch (HttpConnectionException $exception) {
                $left = $this->retries->waitBeforeRetry($attempt, null, $startedAt, $deadline);

                if ($left !== null) {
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

            $left = RetryPolicy::isRetryableStatus($response->status())
                ? $this->retries->waitBeforeRetry($attempt, $response, $startedAt, $deadline)
                : null;

            if ($left !== null) {
                continue;
            }

            throw ErrorMapper::tokenResponse(self::OPERATION, self::METHOD, $this->tokenUrl, $response, $this->clientSecret);
        }
    }
}
