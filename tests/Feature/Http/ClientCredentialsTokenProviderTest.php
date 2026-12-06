<?php

use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\RateLimitedException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('cache.default', 'array');
    config()->set('laravel-zendesk', [
        'subdomain' => 'example',
        'scheme' => 'https',
        'hostname' => 'zendesk.com',
        'port' => 443,
        'connect_timeout' => 5,
        'timeout' => 30,
        'auth' => 'client_credentials',
        'client_id' => 'client-id',
        'client_secret' => 'client-secret-value',
        'scope' => 'read write',
        'token_lifetime' => 1800,
    ]);
    $this->waits = $this->fakeZendeskWaits();
});

/** Fake the token endpoint with one response per token request, and every API call with 200. */
function fakeZendeskTokens(array ...$responses): void
{
    $sequence = Http::sequence();

    foreach ($responses as $response) {
        $sequence->push($response[0], $response[1] ?? 200);
    }

    Http::fake([
        '*/oauth/tokens' => $sequence,
        '*' => Http::response(['user' => ['id' => 1]]),
    ]);
}

function tokenResponse(string $token, ?int $expiresIn = 1800): array
{
    return [array_filter([
        'access_token' => $token,
        'token_type' => 'bearer',
        'scope' => 'read write',
        'expires_in' => $expiresIn,
    ], fn (mixed $value): bool => $value !== null)];
}

function zendeskTokenRequests(): int
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/oauth/tokens'))->count();
}

function zendeskTokenProvider(): ClientCredentialsTokenProvider
{
    $provider = app(ZendeskConnection::class)->tokenProvider();
    assert($provider instanceof ClientCredentialsTokenProvider);

    return $provider;
}

it('fetches a token without credentials and sends it as a Bearer token', function (): void {
    $tokenOptions = null;
    Http::fake(function (Request $request, array $options) use (&$tokenOptions) {
        if (str_ends_with($request->url(), '/oauth/tokens')) {
            $tokenOptions = $options;

            return Http::response(tokenResponse('access-1')[0]);
        }

        return Http::response(['user' => ['id' => 1]]);
    });

    app(ZendeskConnection::class)->authenticated()->get('users/me.json');

    $recorded = Http::recorded();
    [$tokenRequest] = $recorded[0];
    [$apiRequest] = $recorded[1];

    expect($recorded)->toHaveCount(2)
        ->and($tokenRequest->method())->toBe('POST')
        ->and($tokenRequest->url())->toBe('https://example.zendesk.com/oauth/tokens')
        ->and($tokenRequest->data())->toBe([
            'grant_type' => 'client_credentials',
            'client_id' => 'client-id',
            'client_secret' => 'client-secret-value',
            'scope' => 'read write',
            'expires_in' => 1800,
        ])
        ->and($tokenRequest->hasHeader('Authorization'))->toBeFalse()
        ->and($tokenRequest->header('Content-Type'))->toBe(['application/json'])
        ->and($tokenRequest->header('Accept'))->toBe(['application/json'])
        ->and($tokenOptions['timeout'])->toBe(30.0)
        ->and($tokenOptions['connect_timeout'])->toBe(5.0)
        ->and($tokenOptions['allow_redirects'])->toBeFalse()
        ->and($apiRequest->url())->toBe('https://example.zendesk.com/api/v2/users/me.json')
        ->and($apiRequest->header('Authorization'))->toBe(['Bearer access-1']);
});

it('posts to the token endpoint outside /api/v2 on a custom port', function (): void {
    config()->set('laravel-zendesk.port', 8443);
    fakeZendeskTokens(tokenResponse('access-1'));

    app(ZendeskConnection::class)->authenticated();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com:8443/oauth/tokens');
});

it('sends the configured scope and token lifetime', function (): void {
    config()->set('laravel-zendesk.scope', 'tickets:read users:read');
    config()->set('laravel-zendesk.token_lifetime', '600');
    fakeZendeskTokens(tokenResponse('access-1'));

    app(ZendeskConnection::class)->authenticated();

    Http::assertSent(fn (Request $request): bool => $request['scope'] === 'tickets:read users:read'
        && $request['expires_in'] === 600);
});

it('defaults the scope and token lifetime', function (): void {
    config()->set('laravel-zendesk.scope', null);
    config()->set('laravel-zendesk.token_lifetime', null);
    fakeZendeskTokens(tokenResponse('access-1'));

    app(ZendeskConnection::class)->authenticated();

    Http::assertSent(fn (Request $request): bool => $request['scope'] === 'read write'
        && $request['expires_in'] === 1800);
});

it('reuses the cached token in a new connection', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));

    app(ZendeskConnection::class)->authenticated()->get('users/me.json');
    app()->forgetScopedInstances();
    app(ZendeskConnection::class)->authenticated()->get('users/me.json');

    expect(zendeskTokenRequests())->toBe(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'users/me.json')
        && $request->header('Authorization') === ['Bearer access-1']);
    Http::assertNotSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer access-2']);
});

it('stores the token and its expiry encrypted under a key without the secret', function (): void {
    $this->freezeTime();
    fakeZendeskTokens(tokenResponse('access-1'));
    $provider = zendeskTokenProvider();

    $provider->token();
    $raw = Cache::store('array')->get($provider->cacheKey());

    expect($provider->cacheKey())->toBe('laravel-zendesk:access-token:'.hash('sha256', "example\nclient-id\nread write"))
        ->and($provider->cacheKey())->not->toContain('client-secret-value')
        ->and($raw)->toBeString()
        ->and($raw)->not->toContain('access-1')
        ->and(json_decode(Crypt::decryptString($raw), true))->toBe(['token' => 'access-1', 'expires_at' => now()->getTimestamp() + 1740])
        ->and(print_r($provider, true))->not->toContain('client-secret-value')
        ->and(print_r($provider, true))->not->toContain('access-1');
});

it('uses the configured token cache store', function (): void {
    config()->set('cache.stores.zendesk-tokens', ['driver' => 'array']);
    config()->set('laravel-zendesk.token_cache_store', 'zendesk-tokens');
    fakeZendeskTokens(tokenResponse('access-1'));
    $provider = zendeskTokenProvider();

    $provider->token();

    expect(Cache::store('zendesk-tokens')->has($provider->cacheKey()))->toBeTrue()
        ->and(Cache::store('array')->has($provider->cacheKey()))->toBeFalse();
});

it('caches the token until 60 seconds before the expiry Zendesk returns', function (): void {
    $this->freezeTime();
    fakeZendeskTokens(tokenResponse('access-1', 600), tokenResponse('access-2', 600));
    $provider = zendeskTokenProvider();

    expect($provider->token())->toBe('access-1');

    $this->travel(539)->seconds(); // 61 seconds before expiry

    expect($provider->token())->toBe('access-1')
        ->and(zendeskTokenRequests())->toBe(1);

    $this->travel(2)->seconds(); // 59 seconds before expiry

    expect($provider->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(2);
});

it('caches for the requested lifetime when Zendesk returns no expiry', function (): void {
    $this->freezeTime();
    config()->set('laravel-zendesk.token_lifetime', 900);
    fakeZendeskTokens(tokenResponse('access-1', null), tokenResponse('access-2', null));
    $provider = zendeskTokenProvider();

    $provider->token();
    $this->travel(839)->seconds();

    expect($provider->token())->toBe('access-1');

    $this->travel(2)->seconds();

    expect($provider->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(2);
});

it('does not cache a token that expires within 60 seconds', function (int $expiresIn): void {
    fakeZendeskTokens(tokenResponse('access-1', $expiresIn), tokenResponse('access-2', $expiresIn));
    $provider = zendeskTokenProvider();

    expect($provider->token())->toBe('access-1')
        ->and(Cache::store('array')->has($provider->cacheKey()))->toBeFalse()
        ->and($provider->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(2);
})->with([60, 30, 0]);

it('requests a new token when subdomain, client ID or scope change', function (string $key, string $value): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    $first = zendeskTokenProvider();
    $first->token();

    app()->forgetScopedInstances();
    config()->set("laravel-zendesk.{$key}", $value);
    $second = zendeskTokenProvider();

    expect($second->token())->toBe('access-2')
        ->and($second->cacheKey())->not->toBe($first->cacheKey())
        ->and(zendeskTokenRequests())->toBe(2);
})->with([
    'subdomain' => ['subdomain', 'other'],
    'client ID' => ['client_id', 'other-client'],
    'scope' => ['scope', 'read'],
]);

it('does not key the cache by the client secret', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    $first = zendeskTokenProvider();
    $first->token();

    app()->forgetScopedInstances();
    config()->set('laravel-zendesk.client_secret', 'rotated-secret');

    expect(zendeskTokenProvider()->cacheKey())->toBe($first->cacheKey())
        ->and(zendeskTokenProvider()->token())->toBe('access-1');
});

it('deletes an unusable cache entry and fetches a new token', function (Closure $payload): void {
    fakeZendeskTokens(tokenResponse('access-1', 30));
    $provider = zendeskTokenProvider();
    Cache::store('array')->put($provider->cacheKey(), $payload(), 3600);

    // expires_in 30 is not cached, so a remaining entry would be the old one.
    expect($provider->token())->toBe('access-1')
        ->and(Cache::store('array')->has($provider->cacheKey()))->toBeFalse()
        ->and(zendeskTokenRequests())->toBe(1);
})->with([
    'not encrypted' => [fn (): string => 'plain-token'],
    'previous APP_KEY' => [fn (): string => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('stale-token')],
    'not a string' => [fn (): array => ['token' => 'plain-token']],
    'empty token' => [fn (): string => Crypt::encryptString(json_encode(['token' => '', 'expires_at' => now()->addHour()->getTimestamp()]))],
    'token without expiry' => [fn (): string => Crypt::encryptString(json_encode(['token' => 'stale-token']))],
    'token alone' => [fn (): string => Crypt::encryptString('stale-token')],
    'expired by the clock' => [fn (): string => Crypt::encryptString(json_encode(['token' => 'stale-token', 'expires_at' => now()->subSecond()->getTimestamp()]))],
]);

it('replaces an undecryptable cache entry with the new token', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'));
    $provider = zendeskTokenProvider();
    Cache::store('array')->put($provider->cacheKey(), 'corrupt', 3600);

    expect($provider->token())->toBe('access-1')
        ->and(json_decode(Crypt::decryptString(Cache::store('array')->get($provider->cacheKey())), true)['token'])->toBe('access-1');
});

/** Put a token into the cache as another worker would. */
function cacheZendeskToken(ClientCredentialsTokenProvider $provider, string $token, int $ttl = 1740): void
{
    $entry = json_encode(['token' => $token, 'expires_at' => now()->getTimestamp() + $ttl]);
    Cache::store('array')->put($provider->cacheKey(), Crypt::encryptString($entry), $ttl);
}

it('forgets the rejected token from memory and cache', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    $provider = zendeskTokenProvider();
    $provider->token();

    $provider->forget('access-1');

    expect(Cache::store('array')->has($provider->cacheKey()))->toBeFalse()
        ->and($provider->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(2);
});

it('keeps a fresh token another worker cached when forgetting a rejected one', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-3'));
    $provider = zendeskTokenProvider();
    $provider->token();
    cacheZendeskToken($provider, 'access-2');

    $provider->forget('access-1');

    expect(Cache::store('array')->has($provider->cacheKey()))->toBeTrue()
        ->and($provider->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(1);
});

it('keeps the remembered token when another one is rejected', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    $provider = zendeskTokenProvider();
    $provider->token();

    $provider->forget('some-other-token');
    Cache::store('array')->flush();

    expect($provider->token())->toBe('access-1')
        ->and(zendeskTokenRequests())->toBe(1);
});

it('forgets an unreadable cache entry whatever token was rejected', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'));
    $provider = zendeskTokenProvider();
    Cache::store('array')->put($provider->cacheKey(), 'corrupt', 3600);

    $provider->forget('access-0');

    expect(Cache::store('array')->has($provider->cacheKey()))->toBeFalse();
});

it('remembers the token so that further requests in the scope skip the cache', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    $provider = zendeskTokenProvider();
    $provider->token();
    $reads = 0;
    Event::listen(CacheHit::class, function () use (&$reads): void {
        $reads++;
    });
    Event::listen(CacheMissed::class, function () use (&$reads): void {
        $reads++;
    });

    expect($provider->token())->toBe('access-1')
        ->and($provider->token())->toBe('access-1')
        ->and($reads)->toBe(0);
});

it('reads the cache once for two requests in one scope', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    zendeskTokenProvider()->token();
    app()->forgetScopedInstances();
    $reads = 0;
    Event::listen(CacheHit::class, function (CacheHit $event) use (&$reads): void {
        $reads++;
    });

    app(ZendeskConnection::class)->authenticated()->get('users/me.json');
    app(ZendeskConnection::class)->authenticated()->get('users/me.json');

    expect($reads)->toBe(1)
        ->and(zendeskTokenRequests())->toBe(1);
});

it('starts a new scope with an empty memory', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    zendeskTokenProvider()->token();
    Cache::store('array')->flush();
    app()->forgetScopedInstances();

    expect(zendeskTokenProvider()->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(2);
});

it('stops using the remembered token 60 seconds before it expires', function (): void {
    $this->freezeTime();
    fakeZendeskTokens(tokenResponse('access-1', 600));
    $provider = zendeskTokenProvider();
    $provider->token();
    // Another worker caches a different token: only a read of the cache would return it.
    cacheZendeskToken($provider, 'access-cached', 3600);

    $this->travel(539)->seconds(); // 61 seconds before expiry: still remembered

    expect($provider->token())->toBe('access-1');

    $this->travel(2)->seconds(); // 59 seconds before expiry: read again

    expect($provider->token())->toBe('access-cached')
        ->and(zendeskTokenRequests())->toBe(1);
});

/** Assert that nothing in the exception shows the secret, a token or the request body. */
function expectNoTokenSecrets(Throwable $exception): void
{
    $visible = $exception->getMessage().json_encode($exception->context());

    if (method_exists($exception, 'responseBody')) {
        expect($exception->responseBody())->toBe('');
    }

    foreach (['client-secret-value', 'leaked-token', 'grant_type', 'client_id'] as $secret) {
        expect($visible)->not->toContain($secret);
    }

    expect($exception->getPrevious())->toBeNull();
}

it('rejects the client with an AuthenticationException without retrying', function (int $status, array $body, string $code, string $message): void {
    fakeZendeskTokens([$body, $status], tokenResponse('access-1'));
    $provider = zendeskTokenProvider();

    $exception = $this->thrownBy(fn () => $provider->token());

    expect($exception)->toBeInstanceOf(AuthenticationException::class)
        ->and($exception->errorCode())->toBe($code)
        ->and($exception->status())->toBe($status)
        ->and($exception->details())->toBe([])
        ->and($exception->getMessage())->toBe($message)
        ->and($exception->context())->toBe([
            'operation' => 'fetch access token',
            'method' => 'POST',
            'url' => 'https://example.zendesk.com/oauth/tokens',
            'status' => $status,
            'error_code' => $code,
        ])
        ->and(zendeskTokenRequests())->toBe(1)
        ->and($this->waits->getArrayCopy())->toBe([])
        ->and(Cache::store('array')->has($provider->cacheKey()))->toBeFalse();

    expectNoTokenSecrets($exception);
})->with([
    '401 invalid_client' => [401, [
        'error' => 'invalid_client',
        'error_description' => 'Client authentication failed.',
    ], 'invalid_client', 'Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 401 Unauthorized (invalid_client): Client authentication failed.'],
    '400 invalid_scope' => [400, [
        'error' => 'invalid_scope',
        'error_description' => 'The requested scope is invalid.',
    ], 'invalid_scope', 'Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 400 Bad Request (invalid_scope): The requested scope is invalid.'],
    'error echoing the secret' => [400, [
        'error' => 'invalid_request',
        'error_description' => "Unexpected client_secret\nclient-secret-value",
        'access_token' => 'leaked-token',
    ], 'invalid_request', 'Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 400 Bad Request (invalid_request): Unexpected client_secret [redacted]'],
]);

it('rejects the client without error fields', function (): void {
    fakeZendeskTokens([['message' => 'leaked-token'], 403]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->token());

    expect($exception)->toBeInstanceOf(AuthenticationException::class)
        ->and($exception->errorCode())->toBeNull()
        ->and($exception->getMessage())->toBe('Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 403 Forbidden');

    expectNoTokenSecrets($exception);
});

it('retries the token request after a retryable failure', function (int|string $failure): void {
    $sequence = Http::sequence();

    foreach ([1, 2] as $attempt) {
        $failure === 'connection'
            ? $sequence->pushResponse(TestCase::zendeskCurlFailure(28))
            : $sequence->push(['message' => 'leaked-token'], $failure);
    }

    Http::fake(['*/oauth/tokens' => $sequence->push(tokenResponse('access-1')[0])]);

    expect(zendeskTokenProvider()->token())->toBe('access-1')
        ->and(zendeskTokenRequests())->toBe(3)
        ->and($this->waits->getArrayCopy())->toHaveCount(2);
})->with(['connection' => 'connection', '408' => 408, '429' => 429, '500' => 500, '503' => 503]);

it('gives up on the token request after 3 attempts', function (int|string $failure, string $class, string $message): void {
    $sequence = Http::sequence();

    foreach (range(1, 4) as $attempt) {
        $failure === 'connection'
            ? $sequence->pushResponse(TestCase::zendeskCurlFailure(28, 'cURL error 28: Operation timed out sending client-secret-value'))
            : $sequence->push('<html>leaked-token</html>', $failure, ['Content-Type' => 'text/html']);
    }

    Http::fake(['*/oauth/tokens' => $sequence]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->token());

    expect($exception::class)->toBe($class)
        ->and($exception->getMessage())->toBe($message)
        ->and(zendeskTokenRequests())->toBe(3);

    expectNoTokenSecrets($exception);
})->with([
    'connection failure' => ['connection', ConnectionException::class, 'Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens got no response: cURL error 28: Operation timed out sending [redacted]'],
    '429' => [429, RateLimitedException::class, 'Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 429 Too Many Requests'],
    '502 error page' => [502, ServerException::class, 'Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 502 Bad Gateway'],
]);

it('reports whether a failed token request may have reached Zendesk', function (int $errno, bool $unknown): void {
    Http::fake(['*/oauth/tokens' => TestCase::zendeskCurlFailure($errno)]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->token());

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->outcomeUnknown())->toBe($unknown);
})->with([[6, false], [7, false], [28, true]]);

it('stops retrying the token request when Retry-After exceeds max_retry_wait', function (): void {
    config()->set('laravel-zendesk.max_retry_wait', 5);
    Http::fake(['*/oauth/tokens' => Http::sequence()
        ->push([], 429, ['Retry-After' => '6', 'X-Zendesk-Request-Id' => 'req-1'])
        ->push(tokenResponse('access-1')[0])]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->token());

    expect($exception)->toBeInstanceOf(RateLimitedException::class)
        ->and($exception->retryAfter())->toBe(6)
        ->and($exception->getMessage())->toBe('Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 429 Too Many Requests [request req-1]')
        ->and($exception->context())->toBe([
            'operation' => 'fetch access token',
            'method' => 'POST',
            'url' => 'https://example.zendesk.com/oauth/tokens',
            'status' => 429,
            'request_id' => 'req-1',
            'retry_after' => 6,
        ])
        ->and(zendeskTokenRequests())->toBe(1)
        ->and($this->waits->getArrayCopy())->toBe([]);
});

it('stops retrying the token request when the next attempt would start after max_retry_duration', function (): void {
    $this->freezeTime();
    Http::fake(['*/oauth/tokens' => function () {
        $this->travel(15)->seconds();

        return Http::response([], 503);
    }]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->token());

    expect($exception)->toBeInstanceOf(ServerException::class)
        ->and(zendeskTokenRequests())->toBe(2);
});

/**
 * Fake the token endpoint with the callback and return the timeout each token request was sent with.
 *
 * @return ArrayObject<int, float>
 */
function recordZendeskTokenTimeouts(Closure $respond): ArrayObject
{
    $timeouts = new ArrayObject;

    Http::fake(['*/oauth/tokens' => function (Request $request, array $options) use ($respond, $timeouts) {
        $timeouts->append($options['timeout']);

        return $respond();
    }]);

    return $timeouts;
}

it('gives each token request retry only the time left of max_retry_duration as its timeout', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    $timeouts = recordZendeskTokenTimeouts(function () {
        $this->travel(5)->seconds();

        return Http::response([], 503, ['Retry-After' => '1']);
    });

    expect(fn () => zendeskTokenProvider()->token())->toThrow(ServerException::class);

    // Retry 1 starts at 6 s: 20 - 5 - 1 = 14 s left. Retry 2 starts at 12 s: 20 - 11 - 1 = 8 s left.
    expect($timeouts->getArrayCopy())->toBe([30.0, 14.0, 8.0])
        ->and($this->waits->getArrayCopy())->toBe([1000, 1000]);
});

it('does not retry the token request when less than one second of max_retry_duration would be left', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    $timeouts = recordZendeskTokenTimeouts(function () {
        $this->travel(9001)->milliseconds();

        return Http::response([], 503, ['Retry-After' => '10']);
    });

    expect(fn () => zendeskTokenProvider()->token())->toThrow(ServerException::class);

    expect($timeouts->getArrayCopy())->toBe([30.0])
        ->and($this->waits->getArrayCopy())->toBe([]);
});

it('does not retry the token request with max_retry_duration 0', function (): void {
    config()->set('laravel-zendesk.max_retry_duration', 0);
    Http::fake(['*/oauth/tokens' => Http::sequence()->push([], 503)->push(tokenResponse('access-1')[0])]);

    expect(fn () => zendeskTokenProvider()->token())->toThrow(ServerException::class);
    expect(zendeskTokenRequests())->toBe(1)
        ->and($this->waits->getArrayCopy())->toBe([]);
});

it('waits for Retry-After before retrying the token request', function (): void {
    Http::fake(['*/oauth/tokens' => Http::sequence()->push([], 503, ['Retry-After' => '3'])->push(tokenResponse('access-1')[0])]);

    expect(zendeskTokenProvider()->token())->toBe('access-1')
        ->and($this->waits->getArrayCopy())->toBe([3000]);
});

it('reports a token response without an access token without its body', function (mixed $body): void {
    Http::fake(['*/oauth/tokens' => Http::response($body)]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->token());

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->getMessage())->toBe('Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 200 OK without [access_token]')
        ->and($exception->status())->toBe(200)
        ->and(zendeskTokenRequests())->toBe(1);

    expectNoTokenSecrets($exception);
})->with([
    'refresh token only' => [['token_type' => 'bearer', 'refresh_token' => 'leaked-token']],
    'empty access token' => [['access_token' => '', 'refresh_token' => 'leaked-token']],
    'not JSON' => ['access_token=leaked-token'],
]);

it('rejects a token lifetime outside the Zendesk range', function (int $lifetime): void {
    expect(fn () => new ClientCredentialsTokenProvider(
        request: fn () => Http::createPendingRequest(),
        cache: Cache::store('array'),
        encrypter: app('encrypter'),
        tokenUrl: 'https://example.zendesk.com/oauth/tokens',
        subdomain: 'example',
        clientId: 'client-id',
        clientSecret: 'client-secret-value',
        scope: 'read write',
        lifetime: $lifetime,
    ))->toThrow(ConfigurationException::class, 'Use whole seconds from 300 to 172800.');
})->with([299, 172801]);

it('fetches a fresh token without reading or writing the cache or its memory', function (): void {
    fakeZendeskTokens(tokenResponse('cached-1'), tokenResponse('fresh-1'));
    $provider = zendeskTokenProvider();
    expect($provider->token())->toBe('cached-1');
    $cached = Cache::store('array')->get($provider->cacheKey());

    expect($provider->fetchFresh())->toBe('fresh-1')
        ->and(Cache::store('array')->get($provider->cacheKey()))->toBe($cached)
        ->and($provider->token())->toBe('cached-1')
        ->and(zendeskTokenRequests())->toBe(2);

    // The memory still holds the cached token: with the cache emptied, token() returns it without a request.
    Cache::store('array')->flush();

    expect($provider->token())->toBe('cached-1')
        ->and(zendeskTokenRequests())->toBe(2);
});

it('reports a rejected fresh token request like any token request', function (): void {
    Http::fake(['*/oauth/tokens' => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed.'], 401)]);

    $exception = $this->thrownBy(fn () => zendeskTokenProvider()->fetchFresh());

    expect($exception)->toBeInstanceOf(AuthenticationException::class)
        ->and($exception->getMessage())->toBe('Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens returned 401 Unauthorized (invalid_client): Client authentication failed.');

    expectNoTokenSecrets($exception);
});
