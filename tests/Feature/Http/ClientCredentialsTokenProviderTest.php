<?php

use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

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

it('stores the token encrypted under a key without the secret', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'));
    $provider = zendeskTokenProvider();

    $provider->token();
    $raw = Cache::store('array')->get($provider->cacheKey());

    expect($provider->cacheKey())->toBe('laravel-zendesk:access-token:'.hash('sha256', "example\nclient-id\nread write"))
        ->and($provider->cacheKey())->not->toContain('client-secret-value')
        ->and($raw)->toBeString()
        ->and($raw)->not->toContain('access-1')
        ->and(Crypt::decryptString($raw))->toBe('access-1')
        ->and(print_r($provider, true))->not->toContain('client-secret-value');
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
    'empty token' => [fn (): string => Crypt::encryptString('')],
]);

it('replaces an undecryptable cache entry with the new token', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'));
    $provider = zendeskTokenProvider();
    Cache::store('array')->put($provider->cacheKey(), 'corrupt', 3600);

    expect($provider->token())->toBe('access-1')
        ->and(Crypt::decryptString(Cache::store('array')->get($provider->cacheKey())))->toBe('access-1');
});

it('forgets the cached token', function (): void {
    fakeZendeskTokens(tokenResponse('access-1'), tokenResponse('access-2'));
    $provider = zendeskTokenProvider();
    $provider->token();

    $provider->forget();

    expect(Cache::store('array')->has($provider->cacheKey()))->toBeFalse()
        ->and($provider->token())->toBe('access-2')
        ->and(zendeskTokenRequests())->toBe(2);
});

it('reports token endpoint errors without the secret or a token', function (int $status, array $body, array $expected): void {
    fakeZendeskTokens([$body, $status]);
    $provider = zendeskTokenProvider();

    expect(fn () => $provider->token())->toThrow(function (ZendeskException $exception) use ($expected): void {
        expect($exception)->not->toBeInstanceOf(ConfigurationException::class);

        foreach ($expected as $fragment) {
            expect($exception->getMessage())->toContain($fragment);
        }

        foreach (['client-secret-value', 'leaked-token', 'grant_type'] as $secret) {
            expect($exception->getMessage())->not->toContain($secret);
        }
    });

    expect(Cache::store('array')->has($provider->cacheKey()))->toBeFalse();
})->with([
    '401 invalid_client' => [401, [
        'error' => 'invalid_client',
        'error_description' => 'Client authentication failed.',
    ], ['Zendesk operation [fetch access token] failed with HTTP status 401: invalid_client (Client authentication failed.).']],
    '400 invalid_scope' => [400, [
        'error' => 'invalid_scope',
        'error_description' => 'The requested scope is invalid.',
    ], ['Zendesk operation [fetch access token] failed with HTTP status 400: invalid_scope (The requested scope is invalid.).']],
    'error echoing the secret' => [400, [
        'error' => 'invalid_request',
        'error_description' => 'Unexpected client_secret client-secret-value',
        'access_token' => 'leaked-token',
    ], ['HTTP status 400: invalid_request (Unexpected client_secret [redacted]).']],
    'no error fields' => [503, ['message' => 'leaked-token'], ['Zendesk operation [fetch access token] failed with HTTP status 503.']],
    '200 without access_token' => [200, [
        'token_type' => 'bearer',
        'refresh_token' => 'leaked-token',
    ], ['Zendesk operation [fetch access token] returned HTTP status 200 without [access_token].']],
]);

it('reports a non-JSON error page by its status', function (): void {
    Http::fake(['*/oauth/tokens' => Http::response('<html>Bad gateway</html>', 502)]);

    expect(fn () => zendeskTokenProvider()->token())
        ->toThrow(ZendeskException::class, 'Zendesk operation [fetch access token] failed with HTTP status 502.');
});

it('wraps a connection failure on the token endpoint', function (): void {
    Http::fake(['*/oauth/tokens' => Http::failedConnection('Connection refused')]);

    expect(fn () => zendeskTokenProvider()->token())
        ->toThrow(ZendeskException::class, 'Zendesk operation [fetch access token] failed: Connection refused');
});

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
