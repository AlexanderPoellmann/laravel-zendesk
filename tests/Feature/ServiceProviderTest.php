<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk as ZendeskFacade;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use AlexanderPoellmann\LaravelZendesk\ZendeskServiceProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

it('registers the package services and facade', function (): void {
    expect(zendesk())->toBeInstanceOf(Zendesk::class)
        ->and(app(ZendeskConnection::class))->toBeInstanceOf(ZendeskConnection::class)
        ->and(app(RequestRunner::class))->toBeInstanceOf(RequestRunner::class)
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

it('recreates the service, its connection and its runner for a new scope', function (): void {
    $zendesk = zendesk();
    $connection = app(ZendeskConnection::class);
    $runner = app(RequestRunner::class);

    app()->forgetScopedInstances();
    ZendeskFacade::clearResolvedInstances();

    expect(zendesk())->not->toBe($zendesk)
        ->and(app(ZendeskConnection::class))->not->toBe($connection)
        ->and(app(RequestRunner::class))->not->toBe($runner)
        ->and(ZendeskFacade::getFacadeRoot())->toBe(zendesk());
});

it('sends every request through a ZendeskConnection subclass bound as scoped', function (): void {
    app()->scoped(ZendeskConnection::class, CustomisedZendeskConnection::class);
    app()->forgetScopedInstances();
    ZendeskFacade::clearResolvedInstances();
    $this->fakeZendesk([['ticket' => ['id' => 42]], ['request' => ['id' => 7]]]);

    zendesk()->tickets()->find(42);
    zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body'));

    $requests = $this->zendeskRequests();
    expect($requests)->toHaveCount(2)
        ->and($requests[0]->header('X-Custom'))->toBe(['yes'])
        ->and($requests[0]->header('Authorization'))->toBe(['Bearer test-token'])
        ->and($requests[1]->header('X-Custom'))->toBe(['yes'])
        ->and($requests[1]->hasHeader('Authorization'))->toBeFalse();
});

it('gives the escape hatches the subclass requests as well', function (): void {
    app()->scoped(ZendeskConnection::class, CustomisedZendeskConnection::class);
    app()->forgetScopedInstances();
    ZendeskFacade::clearResolvedInstances();
    Http::fake(['*/api/v2/*' => Http::response(['tags' => []])]);

    zendesk()->http()->get('tickets/42/tags.json');

    Http::assertSent(fn (Request $request): bool => $request->header('X-Custom') === ['yes']);
});

class CustomisedZendeskConnection extends ZendeskConnection
{
    public function anonymous(): PendingRequest
    {
        return parent::anonymous()->withHeaders(['X-Custom' => 'yes']);
    }
}
