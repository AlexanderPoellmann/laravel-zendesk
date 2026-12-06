<?php

use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\RecordingTokenProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

const ZENDESK_CHECK_SECRETS = ['client-secret-value', 'access-token-value', 'cached-token-value', 'fixed-token-value', 'api-token-value', 'client-id-value', 'agent@example.com'];

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('cache.default', 'array');
    config()->set('laravel-zendesk', [
        'subdomain' => 'acme',
        'auth' => 'client_credentials',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
        'username' => 'agent@example.com',
        'token' => 'fixed-token-value',
    ]);
    ZendeskConnection::flushState();
});

/** Run zendesk:check and return its exit code and output. */
function runZendeskCheck(): array
{
    // Pin the terminal width: the detail rows only get their dot leaders when the value fits,
    // so long values (such as a provider class name) would otherwise depend on the console.
    $columns = getenv('COLUMNS');
    putenv('COLUMNS=200');

    try {
        $messages = captureZendeskDeprecations(function () use (&$code): void {
            $code = Artisan::call('zendesk:check');
        });
    } finally {
        putenv($columns === false ? 'COLUMNS' : 'COLUMNS='.$columns);
    }

    return [$code, Artisan::output(), $messages];
}

function fakeZendeskMe(int $status = 200): void
{
    Http::fake([
        '*/oauth/tokens' => Http::response(['access_token' => 'access-token-value', 'token_type' => 'bearer', 'expires_in' => 1800]),
        '*/api/v2/users/me.json' => $status === 200
            ? Http::response(['user' => ['id' => 501, 'name' => 'Integration Admin', 'email' => 'integration@acme.test', 'role' => 'admin']])
            : Http::response(['error' => 'Couldn\'t authenticate you'], $status),
    ]);
}

/**
 * Cache a valid token, as a previous release with another client secret would have, and return
 * the cache key and the encrypted entry.
 *
 * @return array{0: string, 1: string}
 */
function cacheZendeskCheckToken(): array
{
    $provider = app(ZendeskConnection::class)->tokenProvider();
    assert($provider instanceof ClientCredentialsTokenProvider);
    $entry = Crypt::encryptString((string) json_encode(['token' => 'cached-token-value', 'expires_at' => now()->getTimestamp() + 1200]));
    Cache::put($provider->cacheKey(), $entry, 1200);

    return [$provider->cacheKey(), $entry];
}

function expectNoZendeskSecrets(string $output): void
{
    foreach (ZENDESK_CHECK_SECRETS as $secret) {
        expect($output)->not->toContain($secret);
    }
}

it('is registered', function (): void {
    expect(Artisan::all())->toHaveKey('zendesk:check');
});

it('checks client_credentials: configuration, token and authenticated user', function (): void {
    fakeZendeskMe();

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(0)
        ->and($output)->toContain('Zendesk configuration')
        ->and($output)->toMatch('/Subdomain \.+ acme/')
        ->and($output)->toMatch('#Origin \.+ https://acme\.zendesk\.com#')
        ->and($output)->toMatch('/Auth method \.+ client_credentials/')
        ->and($output)->toMatch('/Scope \.+ read write/')
        ->and($output)->toMatch('/Token lifetime \.+ 1800 s/')
        ->and($output)->toMatch('/Connect timeout \.+ 5 s/')
        ->and($output)->toMatch('/Timeout \.+ 30 s/')
        ->and($output)->toMatch('/Max retry duration \.+ 20 s/')
        ->and($output)->toMatch('/Access token \.+ obtained/')
        ->and($output)->toMatch('/Access token \.+ obtained, fetched now \(not from cache\)/')
        ->and($output)->toMatch('/ID \.+ 501/')
        ->and($output)->toMatch('/Name \.+ Integration Admin/')
        ->and($output)->toMatch('/Email \.+ integration@acme\.test/')
        ->and($output)->toMatch('/Role \.+ admin/')
        ->and($output)->toContain('Zendesk is reachable and the credentials work.');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acme.zendesk.com/api/v2/users/me.json'
        && $request->header('Authorization') === ['Bearer access-token-value']);
    expectNoZendeskSecrets($output);
});

it('checks a fixed token', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    fakeZendeskMe();

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(0)
        ->and($output)->toMatch('/Auth method \.+ token/')
        ->and($output)->toMatch('/Token provider \.+ \(fixed token\)/')
        ->and($output)->toMatch('/Access token \.+ obtained/')
        ->and($output)->toMatch('/Access token \.+ obtained \(fixed token\)/')
        ->and($output)->not->toContain('Scope');

    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer fixed-token-value']);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/oauth/tokens'));
    expectNoZendeskSecrets($output);
});

it('checks api_token and prints the deprecation hint', function (): void {
    config()->set('laravel-zendesk.auth', 'api_token');
    config()->set('laravel-zendesk.token', 'api-token-value');
    fakeZendeskMe();

    [$code, $output, $deprecations] = runZendeskCheck();

    expect($code)->toBe(0)
        ->and($output)->toMatch('/Auth method \.+ api_token/')
        ->and($output)->toContain('ZENDESK_AUTH_METHOD=api_token is deprecated: Zendesk deactivates all API tokens on 2027-04-30.')
        ->and($output)->not->toContain('Access token')
        ->and($output)->toMatch('/ID \.+ 501/')
        ->and($deprecations)->toHaveCount(1);

    expectNoZendeskSecrets($output);
});

it('fails when the token request fails', function (): void {
    Http::fake(['*/oauth/tokens' => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed.'], 401)]);

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException: Zendesk operation [fetch access token] failed: POST https://acme.zendesk.com/oauth/tokens returned 401 Unauthorized (invalid_client): Client authentication failed.')
        ->and($output)->not->toContain('Authenticated user');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/'));
    expectNoZendeskSecrets($output);
});

it('does not trust a cached token: a wrong client secret fails although a valid token is cached', function (): void {
    [$key, $entry] = cacheZendeskCheckToken();
    Http::fake(['*/oauth/tokens' => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed.'], 401)]);

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException: Zendesk operation [fetch access token] failed: POST https://acme.zendesk.com/oauth/tokens returned 401 Unauthorized (invalid_client): Client authentication failed.')
        ->and($output)->not->toContain('Access token')
        ->and($output)->not->toContain('Authenticated user')
        ->and(Cache::get($key))->toBe($entry);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/'));
    expectNoZendeskSecrets($output);
});

it('loads the user with the fresh token and leaves the cached one in place', function (): void {
    [$key, $entry] = cacheZendeskCheckToken();
    fakeZendeskMe();

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(0)
        ->and($output)->toMatch('/Access token \.+ obtained, fetched now \(not from cache\)/')
        ->and($output)->toMatch('/Name \.+ Integration Admin/')
        ->and(Cache::get($key))->toBe($entry);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/oauth/tokens'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acme.zendesk.com/api/v2/users/me.json'
        && $request->header('Authorization') === ['Bearer access-token-value']);
    Http::assertNotSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer cached-token-value']);

    // The scoped connection still uses the cached token.
    expect(app(ZendeskConnection::class)->tokenProvider()?->token())->toBe('cached-token-value');
    expectNoZendeskSecrets($output);
});

it('fails when users/me rejects the fresh token and does not fall back to the cached one', function (): void {
    [$key, $entry] = cacheZendeskCheckToken();
    fakeZendeskMe(401);

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException: Zendesk operation [find current user] failed: GET https://acme.zendesk.com/api/v2/users/me.json returned 401 Unauthorized')
        ->and(Cache::get($key))->toBe($entry);

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer cached-token-value']);
    expectNoZendeskSecrets($output);
});

it('names a custom token provider and that its token may be cached', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.token_provider', RecordingTokenProvider::class);
    fakeZendeskMe();

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(0)
        ->and($output)->toMatch('/Access token \.+ obtained from '.preg_quote(RecordingTokenProvider::class, '/').' \(may be cached\)/');

    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer provided-token']);
});

it('fails on a 401 from users/me', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    fakeZendeskMe(401);

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException: Zendesk operation [find current user] failed: GET https://acme.zendesk.com/api/v2/users/me.json returned 401 Unauthorized')
        ->and($output)->not->toContain('Zendesk is reachable');

    expectNoZendeskSecrets($output);
});

it('fails on a configuration error without sending a request', function (string $key, mixed $value, string $message): void {
    config()->set("laravel-zendesk.{$key}", $value);
    Http::fake();

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException: '.$message)
        ->and($output)->not->toMatch('/Origin \.+/');

    Http::assertNothingSent();
    expectNoZendeskSecrets($output);
})->with([
    'subdomain with domain' => ['subdomain', 'acme.zendesk.com', 'Invalid Zendesk subdomain [acme.zendesk.com] (laravel-zendesk.subdomain, ZENDESK_SUBDOMAIN). Set only the subdomain: ZENDESK_SUBDOMAIN=acme.'],
    'missing client secret' => ['client_secret', null, 'Missing Zendesk configuration value [laravel-zendesk.client_secret]. Set ZENDESK_CLIENT_SECRET.'],
    'invalid timeout' => ['timeout', 'abc', 'Invalid Zendesk timeout [abc] (laravel-zendesk.timeout, ZENDESK_TIMEOUT).'],
    'invalid token lifetime' => ['token_lifetime', '60', 'Invalid Zendesk token lifetime [60]'],
]);

it('fails when no response arrives', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.max_retry_duration', 0);
    Http::fake(['*' => $this->zendeskCurlFailure(6, 'cURL error 6: Could not resolve host: acme.zendesk.com')]);

    [$code, $output] = runZendeskCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException: Zendesk operation [find current user] failed: GET https://acme.zendesk.com/api/v2/users/me.json got no response: cURL error 6: Could not resolve host: acme.zendesk.com');

    expectNoZendeskSecrets($output);
});
