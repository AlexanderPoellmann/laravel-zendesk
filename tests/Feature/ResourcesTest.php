<?php

use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk as ZendeskFacade;
use AlexanderPoellmann\LaravelZendesk\Resources\Requests;
use AlexanderPoellmann\LaravelZendesk\Resources\Tickets;
use AlexanderPoellmann\LaravelZendesk\Resources\Uploads;
use AlexanderPoellmann\LaravelZendesk\Resources\Users;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Support\Facades\Http;

dataset('resources', [
    'tickets' => ['tickets', Tickets::class],
    'users' => ['users', Users::class],
    'requests' => ['requests', Requests::class],
    'uploads' => ['uploads', Uploads::class],
]);

it('is reachable from the service, the helper and the facade', function (string $method, string $class): void {
    expect(app(Zendesk::class)->{$method}())->toBeInstanceOf($class)
        ->and(zendesk()->{$method}())->toBeInstanceOf($class)
        ->and(ZendeskFacade::{$method}())->toBeInstanceOf($class);
})->with('resources');

it('holds no state between calls', function (string $method, string $class): void {
    // Octane and queue workers reuse the scoped service, so a resource holds nothing but the
    // actions it delegates to, and every call returns a new instance.
    $properties = (new ReflectionClass($class))->getProperties();

    expect($properties)->not->toBeEmpty()
        ->and(array_filter($properties, fn (ReflectionProperty $property): bool => ! $property->isReadOnly() || $property->isStatic()))->toBe([])
        ->and(zendesk()->{$method}())->not->toBe(zendesk()->{$method}());
})->with('resources');

it('rejects an ID below 1 without sending a request', function (Closure $operation, string $message): void {
    $this->fakeZendesk([]);

    expect($operation)->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    'tickets()->find() 0' => [fn () => zendesk()->tickets()->find(0), 'A Zendesk ticket ID must be positive, [0] given.'],
    'tickets()->find() -1' => [fn () => zendesk()->tickets()->find(-1), 'A Zendesk ticket ID must be positive, [-1] given.'],
    'tickets()->update() 0' => [fn () => zendesk()->tickets()->update(0, ['status' => 'solved']), 'A Zendesk ticket ID must be positive, [0] given.'],
    'tickets()->update() -1' => [fn () => zendesk()->tickets()->update(-1, ['status' => 'solved']), 'A Zendesk ticket ID must be positive, [-1] given.'],
    'tickets()->delete() 0' => [fn () => zendesk()->tickets()->delete(0), 'A Zendesk ticket ID must be positive, [0] given.'],
    'tickets()->delete() -1' => [fn () => zendesk()->tickets()->delete(-1), 'A Zendesk ticket ID must be positive, [-1] given.'],
    'users()->find() 0' => [fn () => zendesk()->users()->find(0), 'A Zendesk user ID must be positive, [0] given.'],
    'users()->find() -1' => [fn () => zendesk()->users()->find(-1), 'A Zendesk user ID must be positive, [-1] given.'],
    'ticket() 0' => [fn () => zendesk()->ticket(0), 'A Zendesk ticket ID must be positive, [0] given.'],
    'ticket() -1' => [fn () => zendesk()->ticket(-1), 'A Zendesk ticket ID must be positive, [-1] given.'],
]);
