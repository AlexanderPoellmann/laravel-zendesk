<?php

use AlexanderPoellmann\LaravelZendesk\Auth\AuthMethod;
use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Auth\StaticTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Contracts\TokenProvider;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\RecordingTokenProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    ZendeskConnection::flushState();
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
    ]);
});

afterEach(function (): void {
    ZendeskConnection::flushState();
});

it('is registered as a scoped binding', function (): void {
    $connection = app(ZendeskConnection::class);

    expect(app(ZendeskConnection::class))->toBe($connection);

    app()->forgetScopedInstances();

    expect(app(ZendeskConnection::class))->not->toBe($connection);
});

it('sends anonymous JSON requests to the API base URL without credentials', function (): void {
    $options = null;
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response(['request' => ['id' => 1]], 201);
    });

    app(ZendeskConnection::class)->anonymous()->post('requests.json', ['request' => ['subject' => 'Help']]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://example.zendesk.com/api/v2/requests.json'
        && ! $request->hasHeader('Authorization')
        && $request->header('Accept') === ['application/json']
        && $request->header('Content-Type') === ['application/json']
        && $request->data() === ['request' => ['subject' => 'Help']]);

    expect($options['timeout'])->toBe(30.0)
        ->and($options['connect_timeout'])->toBe(5.0);
});

it('includes the port in the base URL only when it is not the scheme default', function (string $scheme, mixed $port, string $expected): void {
    config()->set('laravel-zendesk.scheme', $scheme);
    config()->set('laravel-zendesk.port', $port);
    Http::fake();

    app(ZendeskConnection::class)->anonymous()->get('tickets.json');

    Http::assertSent(fn (Request $request): bool => $request->url() === $expected);
})->with([
    'https default' => ['https', 443, 'https://example.zendesk.com/api/v2/tickets.json'],
    'https custom' => ['https', 8443, 'https://example.zendesk.com:8443/api/v2/tickets.json'],
    'http default' => ['http', 80, 'http://example.zendesk.com/api/v2/tickets.json'],
    'http custom' => ['http', 8080, 'http://example.zendesk.com:8080/api/v2/tickets.json'],
    'no port' => ['https', null, 'https://example.zendesk.com/api/v2/tickets.json'],
    'http no port' => ['http', null, 'http://example.zendesk.com/api/v2/tickets.json'],
    'scheme case' => ['HTTPS', 443, 'https://example.zendesk.com/api/v2/tickets.json'],
]);

it('rejects an unsupported scheme', function (): void {
    config()->set('laravel-zendesk.scheme', 'ftp');

    expect(fn () => app(ZendeskConnection::class)->anonymous())
        ->toThrow(ConfigurationException::class, 'Unsupported Zendesk scheme [ftp]');
});

it('needs only the subdomain for anonymous requests', function (): void {
    // An invalid auth method and no credentials: anonymous use must not read them.
    config()->set('laravel-zendesk', ['subdomain' => 'example', 'auth' => 'auto']);
    Http::fake();

    app(ZendeskConnection::class)->anonymous()->get('tickets.json');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com/api/v2/tickets.json'
        && ! $request->hasHeader('Authorization'));
});

it('requires the subdomain', function (string $mode): void {
    config()->set('laravel-zendesk.subdomain', ' ');

    expect(fn () => app(ZendeskConnection::class)->{$mode}())
        ->toThrow(ConfigurationException::class, 'Missing Zendesk configuration value [laravel-zendesk.subdomain]. Set ZENDESK_SUBDOMAIN.');
})->with(['anonymous', 'authenticated']);

it('names the env variable of each missing setting', function (string $auth, array $config, string $key, string $env): void {
    config()->set('laravel-zendesk.auth', $auth);

    foreach ($config as $configKey => $value) {
        config()->set("laravel-zendesk.{$configKey}", $value);
    }

    config()->set("laravel-zendesk.{$key}", null);

    captureZendeskDeprecations(function () use ($key, $env): void {
        expect(fn () => app(ZendeskConnection::class)->authenticated())
            ->toThrow(ConfigurationException::class, "Missing Zendesk configuration value [laravel-zendesk.{$key}]. Set {$env}");
    });
})->with([
    'client_credentials client_id' => ['client_credentials', [], 'client_id', 'ZENDESK_CLIENT_ID'],
    'client_credentials client_secret' => ['client_credentials', [], 'client_secret', 'ZENDESK_CLIENT_SECRET'],
    'token token' => ['token', [], 'token', 'ZENDESK_TOKEN'],
    'api_token username' => ['api_token', ['token' => 'api-token'], 'username', 'ZENDESK_USERNAME'],
    'api_token token' => ['api_token', ['username' => 'agent@example.com'], 'token', 'ZENDESK_TOKEN'],
]);

it('validates the token lifetime', function (mixed $lifetime): void {
    config()->set('laravel-zendesk.token_lifetime', $lifetime);

    expect(fn () => app(ZendeskConnection::class)->authenticated())
        ->toThrow(ConfigurationException::class, 'ZENDESK_TOKEN_LIFETIME). Use whole seconds from 300 to 172800.');
})->with([
    'too short' => [299],
    'too long' => [172801],
    'zero' => [0],
    'not a number' => ['abc'],
    'fraction' => ['600.5'],
]);

it('rejects an undefined token cache store', function (): void {
    config()->set('laravel-zendesk.token_cache_store', 'missing-store');

    expect(fn () => app(ZendeskConnection::class)->authenticated())
        ->toThrow(ConfigurationException::class, 'The Zendesk token cache store [missing-store]');
});

it('exposes the auth method and token provider of each mode', function (string $auth, AuthMethod $method, ?string $provider): void {
    config()->set('laravel-zendesk.auth', $auth);
    config()->set('laravel-zendesk.username', 'agent@example.com');
    config()->set('laravel-zendesk.token', 'fixed-token');

    captureZendeskDeprecations(function () use ($method, $provider): void {
        $connection = app(ZendeskConnection::class);

        expect($connection->authMethod())->toBe($method)
            ->and($connection->tokenProvider() === null ? null : $connection->tokenProvider()::class)->toBe($provider)
            ->and($connection->tokenProvider())->toBe($connection->tokenProvider());
    });
})->with([
    'default' => ['', AuthMethod::ClientCredentials, ClientCredentialsTokenProvider::class],
    'client_credentials' => ['client_credentials', AuthMethod::ClientCredentials, ClientCredentialsTokenProvider::class],
    'token' => ['token', AuthMethod::Token, StaticTokenProvider::class],
    'api_token' => ['api_token', AuthMethod::ApiToken, null],
]);

it('sends the email and API token as Basic auth for api_token', function (): void {
    config()->set('laravel-zendesk.auth', 'api_token');
    config()->set('laravel-zendesk.username', 'agent@example.com');
    config()->set('laravel-zendesk.token', 'api-token');
    Http::fake();

    captureZendeskDeprecations(fn () => app(ZendeskConnection::class)->authenticated()->get('tickets/42.json'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com/api/v2/tickets/42.json'
        && $request->header('Authorization') === ['Basic '.base64_encode('agent@example.com/token:api-token')]);
});

it('triggers the api_token deprecation once per process', function (): void {
    config()->set('laravel-zendesk.auth', 'api_token');
    config()->set('laravel-zendesk.username', 'agent@example.com');
    config()->set('laravel-zendesk.token', 'api-token');

    $messages = captureZendeskDeprecations(function (): void {
        app(ZendeskConnection::class)->authenticated();
        app(ZendeskConnection::class)->authenticated();
        app()->forgetScopedInstances();
        app(ZendeskConnection::class)->authenticated();
    });

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('api_token')
        ->and($messages[0])->toContain('2027-04-30')
        ->and($messages[0])->toContain('[client_credentials]');
});

it('does not trigger the deprecation for other modes or anonymous use', function (): void {
    config()->set('laravel-zendesk.token', 'fixed-token');

    $messages = captureZendeskDeprecations(function (): void {
        config()->set('laravel-zendesk.auth', 'api_token');
        app(ZendeskConnection::class)->anonymous();
        app()->forgetScopedInstances();

        config()->set('laravel-zendesk.auth', 'token');
        app(ZendeskConnection::class)->authenticated();
    });

    expect($messages)->toBe([]);
});

it('does not fail the suite when the deprecation is not captured', function (): void {
    config()->set('laravel-zendesk.auth', 'api_token');
    config()->set('laravel-zendesk.username', 'agent@example.com');
    config()->set('laravel-zendesk.token', 'api-token');

    expect(app(ZendeskConnection::class)->authenticated()->getOptions()['auth'])
        ->toBe(['agent@example.com/token', 'api-token']);
});

it('sends a fixed token as a Bearer token', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.token', 'fixed-token');
    Http::fake();

    app(ZendeskConnection::class)->authenticated()->get('users/me.json');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer fixed-token']);
});

it('keeps a fixed token when it is forgotten', function (): void {
    $provider = new StaticTokenProvider('fixed-token');
    $provider->forget('fixed-token');

    expect($provider->token())->toBe('fixed-token')
        ->and(print_r($provider, true))->not->toContain('fixed-token');
});

it('copies itself with another token provider and leaves the original unchanged', function (): void {
    Http::fake();
    $connection = app(ZendeskConnection::class);
    $original = $connection->tokenProvider();

    $copy = $connection->withTokenProvider(new StaticTokenProvider('other-token'));
    $copy->authenticated()->get('users/me.json');

    expect($copy)->not->toBe($connection)
        ->and($copy->tokenProvider())->toBeInstanceOf(StaticTokenProvider::class)
        ->and($connection->tokenProvider())->toBe($original)
        ->and($original)->toBeInstanceOf(ClientCredentialsTokenProvider::class);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com/api/v2/users/me.json'
        && $request->header('Authorization') === ['Bearer other-token']);
});

it('refuses another token provider with api_token', function (): void {
    config()->set('laravel-zendesk.auth', 'api_token');

    expect(fn () => captureZendeskDeprecations(fn () => app(ZendeskConnection::class)->withTokenProvider(new StaticTokenProvider('other-token'))))
        ->toThrow(LogicException::class, 'A token provider is not used with the api_token auth method.');
});

it('uses the configured token provider class instead of the fixed token', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.token', 'fixed-token');
    config()->set('laravel-zendesk.token_provider', RecordingTokenProvider::class);
    Http::fake();

    $connection = app(ZendeskConnection::class);
    $connection->authenticated()->get('users/me.json');

    expect($connection->tokenProvider())->toBeInstanceOf(RecordingTokenProvider::class);
    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer provided-token']);
});

it('rejects a token provider that cannot be used', function (string $class): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.token_provider', $class);

    expect(fn () => app(ZendeskConnection::class)->authenticated())
        ->toThrow(ConfigurationException::class, "The Zendesk token provider [{$class}]");
})->with([
    'not a provider' => [stdClass::class],
    'missing class' => ['App\\Missing\\TokenProvider'],
]);

it('applies Http::fake() called after the connection was resolved', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.token', 'fixed-token');

    $connection = app(ZendeskConnection::class);
    $connection->anonymous();
    $connection->authenticated();

    Http::fake(['example.zendesk.com/api/v2/tickets/42.json' => Http::response(['ticket' => ['id' => 42]])]);

    expect($connection->authenticated()->get('tickets/42.json')->json('ticket.id'))->toBe(42)
        ->and($connection->anonymous()->get('tickets/42.json')->json('ticket.id'))->toBe(42);

    Http::assertSentCount(2);
});

it('does not follow redirects', function (string $auth): void {
    config()->set('laravel-zendesk.auth', $auth);
    config()->set('laravel-zendesk.token', 'fixed-token');
    $options = [];
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options[] = $requestOptions['allow_redirects'] ?? 'unset';

        return str_ends_with($request->url(), '/oauth/tokens')
            ? Http::response(['access_token' => 'access-1', 'expires_in' => 1800])
            : Http::response('', 302, ['Location' => 'https://elsewhere.example/']);
    });

    $connection = app(ZendeskConnection::class);
    $authenticated = $connection->authenticated()->get('tickets.json');
    $anonymous = $connection->anonymous()->get('tickets.json');

    expect($options)->toBe(array_fill(0, $auth === 'client_credentials' ? 3 : 2, false))
        ->and($authenticated->status())->toBe(302)
        ->and($anonymous->status())->toBe(302);
})->with(['client_credentials', 'token']);

it('prevents stray requests in tests', function (): void {
    expect(fn () => app(ZendeskConnection::class)->anonymous()->get('tickets.json'))
        ->toThrow(StrayRequestException::class);
});

/**
 * What print_r() and var_dump() print for the value; both use __debugInfo().
 *
 * @return list<string>
 */
function zendeskDebugOutput(mixed $value): array
{
    ob_start();
    var_dump($value);

    return [print_r($value, true), (string) ob_get_clean()];
}

it('redacts the API token and leaves out the config when dumped', function (): void {
    config()->set('laravel-zendesk.auth', 'api_token');
    config()->set('laravel-zendesk.username', 'agent@example.com');
    config()->set('laravel-zendesk.token', 'api-token-value');
    $connection = app(ZendeskConnection::class);
    captureZendeskDeprecations(fn () => $connection->authenticated());

    expect($connection->__debugInfo())->toBe([
        'origin' => 'https://example.zendesk.com',
        'subdomain' => 'example',
        'timeout' => 30.0,
        'connectTimeout' => 5.0,
        'authMethod' => AuthMethod::ApiToken,
        'tokenProvider' => null,
        'maxRetryWait' => null,
        'maxRetryDuration' => null,
        'basicCredentials' => ['username' => 'agent@example.com', 'token' => '[redacted]'],
    ]);

    foreach (zendeskDebugOutput($connection) as $printed) {
        expect($printed)->not->toContain('api-token-value')
            ->and($printed)->not->toContain('client-secret-value')
            ->and($printed)->not->toContain('Repository')
            ->and($printed)->not->toContain('Container')
            ->and($printed)->toContain('[redacted]');
    }
});

it('shows the redacted token provider when dumped', function (string $auth, array $config, string $secret, string $provider): void {
    config()->set('laravel-zendesk.auth', $auth);

    foreach ($config as $key => $value) {
        config()->set("laravel-zendesk.{$key}", $value);
    }

    $connection = app(ZendeskConnection::class);
    $connection->tokenProvider();

    expect($connection->__debugInfo()['tokenProvider'])->toBeInstanceOf($provider)
        ->and($connection->__debugInfo()['basicCredentials'])->toBeNull();

    foreach (zendeskDebugOutput($connection) as $printed) {
        expect($printed)->not->toContain($secret)
            ->and($printed)->toContain('[redacted]');
    }
})->with([
    'client_credentials' => ['client_credentials', [], 'client-secret-value', ClientCredentialsTokenProvider::class],
    'fixed token' => ['token', ['token' => 'fixed-token-value'], 'fixed-token-value', StaticTokenProvider::class],
]);

it('shows only the class name of a custom token provider without __debugInfo()', function (): void {
    config()->set('laravel-zendesk.auth', 'token');
    config()->set('laravel-zendesk.token_provider', RecordingTokenProvider::class);
    $connection = app(ZendeskConnection::class);
    $connection->tokenProvider()->forget('rejected-token-value');

    expect($connection->__debugInfo()['tokenProvider'])->toBe(RecordingTokenProvider::class.' [properties left out: no __debugInfo()]');

    foreach (zendeskDebugOutput($connection) as $printed) {
        expect($printed)->not->toContain('rejected-token-value');
    }
});

it('shows a custom token provider through its own __debugInfo()', function (): void {
    $provider = new class implements TokenProvider
    {
        private string $token = 'provider-token-value';

        public function token(): string
        {
            return $this->token;
        }

        public function forget(#[SensitiveParameter] string $rejected): void {}

        public function __debugInfo(): array
        {
            return ['source' => 'vault'];
        }
    };
    config()->set('laravel-zendesk.auth', 'token');
    $connection = app(ZendeskConnection::class)->withTokenProvider($provider);

    expect($connection->__debugInfo()['tokenProvider'])->toBe($provider);

    foreach (zendeskDebugOutput($connection) as $printed) {
        expect($printed)->not->toContain('provider-token-value')
            ->and($printed)->toContain('vault');
    }
});
