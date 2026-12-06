<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('ships client_credentials as the default auth method and no port', function (): void {
    $config = require __DIR__.'/../../config/laravel-zendesk.php';

    expect($config['auth'])->toBe('client_credentials')
        ->and($config['port'])->toBeNull()
        ->and($config['scheme'])->toBe('https');
});

it('ships the timeouts uncast and a 20-second max_retry_duration', function (): void {
    $config = require __DIR__.'/../../config/laravel-zendesk.php';

    expect($config['timeout'])->toBe(30)
        ->and($config['connect_timeout'])->toBe(5)
        ->and($config['max_retry_duration'])->toBe(20)
        ->and(file_get_contents(__DIR__.'/../../config/laravel-zendesk.php'))->not->toContain('(float)')
        ->and(file_get_contents(__DIR__.'/../../config/laravel-zendesk.php'))->not->toContain('(int)');
});

it('uses the default port of the scheme when no port is set', function (string $scheme, string $origin): void {
    config()->set('laravel-zendesk.scheme', $scheme);
    config()->set('laravel-zendesk.port', null);
    Http::fake(['*/api/v2/*' => Http::response(['ticket' => ['id' => 42]])]);

    zendesk()->tickets()->find(42);

    Http::assertSent(fn (Request $request): bool => $request->url() === "{$origin}/api/v2/tickets/42.json"
        && $request->toPsrRequest()->getUri()->getPort() === null);
})->with([
    'https' => ['https', 'https://example.zendesk.com'],
    'http' => ['http', 'http://example.zendesk.com'],
]);

it('does not read services.zendesk', function (): void {
    config()->set('laravel-zendesk.subdomain', null);
    config()->set('services.zendesk', [
        'subdomain' => 'legacy',
        'username' => 'legacy@example.com',
        'token' => 'legacy-token',
        'auth' => 'basic',
    ]);
    Http::fake();

    expect(fn () => zendesk()->tickets()->find(42))
        ->toThrow(ConfigurationException::class, 'Missing Zendesk configuration value [laravel-zendesk.subdomain]. Set ZENDESK_SUBDOMAIN.');
    Http::assertNothingSent();
});

it('never sends credentials on an anonymous request after an authenticated one', function (string $auth, array $config, string $authorization): void {
    config()->set('laravel-zendesk.auth', $auth);

    foreach ($config as $key => $value) {
        config()->set("laravel-zendesk.{$key}", $value);
    }

    $this->fakeZendesk([['ticket' => ['id' => 42]], ['request' => ['id' => 99]]]);

    zendesk()->tickets()->find(42);
    zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body'));

    [$authenticated, $anonymous] = $this->zendeskRequests();
    expect($authenticated->header('Authorization'))->toBe([$authorization])
        ->and($anonymous->hasHeader('Authorization'))->toBeFalse();
})->with([
    'token' => ['token', [], 'Bearer test-token'],
    'api_token' => ['api_token', ['username' => 'agent@example.com', 'token' => 'api-token'], 'Basic '.base64_encode('agent@example.com/token:api-token')],
]);
