<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Support\ZendeskClientFactory;

it('honours the services authentication method when package authentication is unset', function (): void {
    config()->set('laravel-zendesk.auth', null);
    config()->set('services.zendesk.auth', 'oauth');
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->findTicket(42);

    expect(trim($this->zendeskHistory[0]['request']->getHeaderLine('Authorization')))->toBe('Bearer test-token');
});

it('gives explicit package authentication precedence over services authentication', function (string $auth): void {
    config()->set('laravel-zendesk.auth', $auth);
    config()->set('services.zendesk.auth', 'oauth');
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->findTicket(42);

    $this->assertZendeskRequest('GET', 'tickets/42.json');
})->with(['basic', 'auto']);

it('automatically selects authentication when neither config defines a method', function (?string $username): void {
    config()->set('laravel-zendesk.auth', null);
    config()->set('laravel-zendesk.username', $username);
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->findTicket(42);

    expect(trim($this->zendeskHistory[0]['request']->getHeaderLine('Authorization')))->toBe(
        $username === null ? 'Bearer test-token' : 'Basic '.base64_encode($username.'/token:test-token'),
    );
})->with([null, 'agent@example.com']);

it('keeps anonymous and authenticated clients isolated', function (): void {
    $factory = new ZendeskClientFactory;

    $anonymous = $factory->anonymous();
    $authenticated = $factory->authenticated();

    expect($anonymous)->not->toBe($authenticated)
        ->and($factory->anonymous())->toBe($anonymous)
        ->and($factory->authenticated())->toBe($authenticated)
        ->and($anonymous->getAuth())->toBeNull()
        ->and($authenticated->getAuth())->not->toBeNull()
        ->and($anonymous->guzzle->getConfig('connect_timeout'))->toBe(5.0)
        ->and($anonymous->guzzle->getConfig('timeout'))->toBe(30.0);
});

it('never sends authentication on an anonymous request after an authenticated call', function (string $auth): void {
    config()->set('laravel-zendesk.auth', $auth);
    $this->fakeZendesk([
        ['ticket' => ['id' => 42]],
        ['request' => ['id' => 99]],
    ]);

    zendesk()->findTicket(42);
    zendesk()->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body');

    expect($this->zendeskHistory)->toHaveCount(2);
    $authenticated = $this->zendeskHistory[0]['request'];
    $anonymous = $this->zendeskHistory[1]['request'];
    expect(trim($authenticated->getHeaderLine('Authorization')))->toBe(
        $auth === 'basic' ? 'Basic '.base64_encode('agent@example.com/token:test-token') : 'Bearer test-token',
    )->and($anonymous->hasHeader('Authorization'))->toBeFalse();
})->with(['basic', 'oauth']);

it('rejects missing configuration before sending an authenticated request', function (array $config, string $missing): void {
    config()->set($config);

    expect(fn () => (new ZendeskClientFactory)->authenticated())
        ->toThrow(ZendeskException::class, "Missing Zendesk configuration value [{$missing}].");
})->with([
    'subdomain' => [['laravel-zendesk.subdomain' => null], 'subdomain'],
    'basic token' => [['laravel-zendesk.auth' => 'basic', 'laravel-zendesk.token' => null], 'token'],
    'oauth token' => [['laravel-zendesk.auth' => 'oauth', 'laravel-zendesk.token' => null], 'token'],
]);

it('rejects unsupported authentication methods', function (): void {
    config()->set('laravel-zendesk.auth', 'unsupported');

    expect(fn () => (new ZendeskClientFactory)->authenticated())
        ->toThrow(ZendeskException::class, 'Unsupported Zendesk authentication method [unsupported]');
});

it('supports oauth authentication without a username', function (): void {
    config()->set('laravel-zendesk.username');
    config()->set('laravel-zendesk.auth', 'oauth');

    $client = (new ZendeskClientFactory)->authenticated();

    expect($client->getAuth())->not->toBeNull();
});

it('fails early when basic authentication credentials are incomplete', function (): void {
    config()->set('laravel-zendesk.auth', 'basic');
    config()->set('laravel-zendesk.username');

    expect(fn () => (new ZendeskClientFactory)->authenticated())
        ->toThrow(ZendeskException::class, 'Missing Zendesk configuration value [username].');
});

it('keeps services config as a backwards compatible fallback', function (): void {
    config()->set('laravel-zendesk.subdomain');
    config()->set('laravel-zendesk.username');
    config()->set('laravel-zendesk.token');
    config()->set('services.zendesk.subdomain', 'legacy');
    config()->set('services.zendesk.username', 'legacy@example.com');
    config()->set('services.zendesk.token', 'legacy-token');

    $client = (new ZendeskClientFactory)->authenticated();

    expect($client->getSubdomain())->toBe('legacy')
        ->and($client->getAuth())->not->toBeNull();
});
