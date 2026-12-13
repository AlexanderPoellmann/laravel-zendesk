<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use Spatie\LaravelData\Support\DataConfig;

it('finds a ticket with its requester', function (Closure $find): void {
    $ticket = ['id' => 42, 'requester_id' => 7, 'extra' => 'a'];
    $user = ['id' => 7, 'name' => 'Doe, Jane', 'email' => 'jane@example.com', 'extra' => 'b'];
    $this->fakeZendesk([['ticket' => $ticket, 'users' => [['id' => 1, 'name' => 'Agent'], $user]]]);

    $found = $find();

    expect($found->requester())->toBeInstanceOf(UserResponse::class)
        ->and($found->requester()?->email)->toBe('jane@example.com')
        ->and($found->requester()?->raw())->toBe($user)
        ->and($found->raw())->toBe($ticket)
        ->and($found->toArray())->toBe(TicketResponse::from($ticket)->toArray())
        ->and($found->toArray())->not->toHaveKey('requester')
        ->and($found->toJson())->not->toContain('jane@example.com');
})->with([
    'tickets()->find()' => [fn () => zendesk()->tickets()->find(42, ['include' => ['users']])],
    'ticket()->find()' => [fn () => zendesk()->ticket(42)->find(['include' => ['users']])],
]);

it('finds a ticket without its requester', function (array $response): void {
    $this->fakeZendesk([$response]);

    expect(zendesk()->tickets()->find(42)->requester())->toBeNull();
})->with([
    'not sideloaded' => [['ticket' => ['id' => 42, 'requester_id' => 7]]],
    'requester not among the users' => [['ticket' => ['id' => 42, 'requester_id' => 7], 'users' => [['id' => 8]]]],
    'no requester' => [['ticket' => ['id' => 42], 'users' => [['id' => 7]]]],
]);

it('lists tickets with their requesters', function (): void {
    $payload = [
        'tickets' => [['id' => 1, 'requester_id' => 7], ['id' => 2, 'requester_id' => 8], ['id' => 3, 'requester_id' => 7]],
        'users' => [['id' => 7, 'name' => 'Jane']],
        'count' => 3,
    ];
    $this->fakeZendesk([$payload]);

    $page = zendesk()->tickets()->list(['include' => ['users']]);

    expect(array_map(fn (TicketResponse $ticket): ?string => $ticket->requester()?->name, $page->tickets))->toBe(['Jane', null, 'Jane'])
        ->and($page->raw())->toBe($payload)
        ->and($page->toJson())->not->toContain('Jane');
});

it('lists tickets without sideloaded users and without a result type', function (): void {
    $this->fakeZendesk([['tickets' => [['id' => 1, 'requester_id' => 7]]]]);

    $page = zendesk()->tickets()->list();

    expect($page->tickets)->toHaveCount(1)
        ->and($page->tickets[0]->requester())->toBeNull();
});

it('creates a ticket list with from() as before', function (): void {
    $payload = [
        'tickets' => [['id' => 1, 'subject' => 'Help', 'extra' => 'a'], ['id' => 2, 'result_type' => 'user']],
        'results' => [['id' => 3, 'result_type' => 'ticket']],
        'count' => '2',
        'next_page' => 'https://example.zendesk.com/api/v2/tickets.json?page=2',
        'meta' => ['has_more' => true],
    ];

    $list = TicketListResponse::from($payload);

    expect($list->toArray())->toBe([
        'tickets' => [TicketResponse::from($payload['tickets'][0])->toArray(), TicketResponse::from($payload['tickets'][1])->toArray()],
        'count' => 2,
        'next_page' => 'https://example.zendesk.com/api/v2/tickets.json?page=2',
        'previous_page' => null,
        'meta' => ['has_more' => true],
        'links' => [],
    ])
        ->and($list->raw())->toBe($payload)
        ->and($list->tickets[0]->raw())->toBe(['id' => 1, 'subject' => 'Help', 'extra' => 'a']);
});

it('offers laravel-data the same creation methods as before', function (): void {
    $methods = app(DataConfig::class)->getDataClass(TicketListResponse::class)->methods;

    expect($methods->keys()->sort()->values()->all())->toBe(['fromApi', 'fromArray'])
        ->and((new ReflectionMethod(TicketListResponse::class, 'fromApi'))->getNumberOfParameters())->toBe(1)
        ->and(app(DataConfig::class)->getDataClass(TicketResponse::class)->methods->keys()->all())->toBe(['fromArray']);
});
