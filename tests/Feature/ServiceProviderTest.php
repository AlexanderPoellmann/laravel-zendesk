<?php

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory as ZendeskClientFactoryContract;
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk as ZendeskFacade;
use AlexanderPoellmann\LaravelZendesk\Support\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use AlexanderPoellmann\LaravelZendesk\ZendeskServiceProvider;
use Illuminate\Support\ServiceProvider;
use Zendesk\API\HttpClient;

it('registers the package services and facade', function (): void {
    expect(app(ZendeskClientFactoryContract::class))->toBeInstanceOf(ZendeskClientFactory::class)
        ->and(zendesk())->toBeInstanceOf(Zendesk::class)
        ->and(ZendeskFacade::getFacadeRoot())->toBe(zendesk());
});

it('merges and publishes the package config file', function (): void {
    config()->set('laravel-zendesk', []);

    (new ZendeskServiceProvider(app()))->register();

    $vendorConfig = realpath(__DIR__.'/../../config/laravel-zendesk.php');
    $published = collect(ServiceProvider::pathsToPublish(ZendeskServiceProvider::class, 'zendesk-config'))
        ->mapWithKeys(fn (string $target, string $source): array => [realpath($source) => $target]);

    expect(config('laravel-zendesk'))->toBe(require $vendorConfig)
        ->and(config('laravel-zendesk.hostname'))->toBe('zendesk.com')
        ->and($published->all())->toBe([$vendorConfig => config_path('laravel-zendesk.php')]);
});

it('recreates the service and its clients for a new scope', function (): void {
    $zendesk = zendesk();
    $factory = app(ZendeskClientFactoryContract::class);
    $anonymous = $zendesk->anonymousClient();
    $authenticated = $zendesk->authenticatedClient();

    app()->forgetScopedInstances();
    ZendeskFacade::clearResolvedInstances();

    expect(zendesk())->not->toBe($zendesk)
        ->and(app(ZendeskClientFactoryContract::class))->not->toBe($factory)
        ->and(zendesk()->anonymousClient())->not->toBe($anonymous)
        ->and(zendesk()->authenticatedClient())->not->toBe($authenticated)
        ->and(ZendeskFacade::getFacadeRoot())->toBe(zendesk());
});

it('authenticates only the next backwards compatible raw client call', function (): void {
    $authenticatedTickets = Mockery::mock();
    $anonymousTickets = Mockery::mock();

    $authenticatedClient = Mockery::mock(HttpClient::class);
    $authenticatedClient->shouldReceive('tickets')->once()->andReturn($authenticatedTickets);

    $anonymousClient = Mockery::mock(HttpClient::class);
    $anonymousClient->shouldReceive('tickets')->once()->andReturn($anonymousTickets);

    $factory = Mockery::mock(ZendeskClientFactoryContract::class);
    $factory->shouldReceive('authenticated')->once()->andReturn($authenticatedClient);
    $factory->shouldReceive('anonymous')->once()->andReturn($anonymousClient);

    app()->instance(ZendeskClientFactoryContract::class, $factory);

    $zendesk = app(Zendesk::class);

    expect($zendesk->authenticate()->tickets())->toBe($authenticatedTickets)
        ->and($zendesk->tickets())->toBe($anonymousTickets);
});
