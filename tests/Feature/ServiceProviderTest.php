<?php

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory as ZendeskClientFactoryContract;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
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

/** Every public method of Zendesk except the raw-client proxy, keyed by name. */
function packageOperations(): array
{
    return [
        'anonymousClient' => fn (Zendesk $zendesk) => $zendesk->anonymousClient(),
        'authenticatedClient' => fn (Zendesk $zendesk) => $zendesk->authenticatedClient(),
        'createOrUpdateUser' => fn (Zendesk $zendesk) => $zendesk->createOrUpdateUser('John', 'Doe', 'john@example.com'),
        'uploadAttachment' => fn (Zendesk $zendesk) => $zendesk->uploadAttachment(__FILE__, 'text/plain', 'test.txt'),
        'uploadAnonymousAttachment' => fn (Zendesk $zendesk) => $zendesk->uploadAnonymousAttachment(__FILE__, 'text/plain', 'test.txt'),
        'uploadAuthenticatedAttachment' => fn (Zendesk $zendesk) => $zendesk->uploadAuthenticatedAttachment(__FILE__, 'text/plain', 'test.txt'),
        'createTicket' => fn (Zendesk $zendesk) => $zendesk->createTicket('Help', 'Body'),
        'createTicketFromData' => fn (Zendesk $zendesk) => $zendesk->createTicketFromData(new TicketData('Help', 'Body')),
        'createAnonymousRequest' => fn (Zendesk $zendesk) => $zendesk->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body'),
        'createAnonymousRequestFromData' => fn (Zendesk $zendesk) => $zendesk->createAnonymousRequestFromData(new AnonymousRequestData(
            new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body',
        )),
        'findTicket' => fn (Zendesk $zendesk) => $zendesk->findTicket(42),
        'listTickets' => fn (Zendesk $zendesk) => $zendesk->listTickets(),
        'updateTicket' => fn (Zendesk $zendesk) => $zendesk->updateTicket(42, ['status' => 'solved']),
        'deleteTicket' => fn (Zendesk $zendesk) => $zendesk->deleteTicket(42),
        'ticket' => fn (Zendesk $zendesk) => $zendesk->ticket(42),
        'findUser' => fn (Zendesk $zendesk) => $zendesk->findUser(55),
        'currentUser' => fn (Zendesk $zendesk) => $zendesk->currentUser(),
        'withoutRetries' => fn (Zendesk $zendesk) => $zendesk->withoutRetries(fn () => null),
    ];
}

it('lists every public method of Zendesk in the authentication test', function (): void {
    $methods = collect((new ReflectionClass(Zendesk::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === Zendesk::class)
        ->map(fn (ReflectionMethod $method): string => $method->getName())
        ->reject(fn (string $name): bool => in_array($name, ['__construct', '__call', 'authenticate'], true))
        ->sort()
        ->values()
        ->all();

    expect($methods)->toBe(collect(packageOperations())->keys()->sort()->values()->all());
});

it('does not carry authenticate() past a package method to a later raw client call', function (Closure $operation): void {
    $this->fakeZendesk(array_fill(0, 2, ['ticket' => ['id' => 42], 'tickets' => [], 'request' => ['id' => 42], 'user' => ['id' => 55]]));
    $zendesk = zendesk();

    try {
        $operation($zendesk->authenticate());
    } catch (ZendeskException) {
        // Only what the next raw client call sends matters here.
    }

    $zendesk->tickets()->find(7);

    expect(end($this->zendeskHistory)['request']->getHeaderLine('Authorization'))->toBe('');
})->with(fn (): array => array_map(fn (Closure $operation): array => [$operation], packageOperations()));
