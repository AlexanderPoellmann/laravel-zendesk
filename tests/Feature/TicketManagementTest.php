<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use Illuminate\Support\Facades\Http;

it('rejects malformed ticket entries instead of returning a partial page', function (mixed $entry): void {
    $this->fakeZendesk([['tickets' => [['id' => 1], $entry, ['id' => 2]]]]);

    expect(fn () => zendesk()->tickets()->list())->toThrow(UnexpectedResponseException::class, 'Zendesk operation [list tickets] failed');
})->with([null, false, 42, 'invalid']);

it('finds a ticket and forwards query parameters', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42, 'status' => 'open']]]);

    $ticket = zendesk()->tickets()->find(42, ['include' => ['users']]);

    expect($ticket->id)->toBe(42)->and($ticket->status)->toBe('open');
    $request = $this->assertZendeskRequest('GET', 'tickets/42.json');
    expect($request->toPsrRequest()->getUri()->getQuery())->toBe('include=users');
});

it('joins sideloads into one comma-separated include parameter', function (array $query, string $expected): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->find(42, $query);

    expect($this->assertZendeskRequest('GET', 'tickets/42.json')->toPsrRequest()->getUri()->getQuery())->toBe($expected);
})->with([
    'include' => [['include' => ['users', 'groups']], 'include=users,groups'],
    'sideload' => [['sort' => 'id', 'sideload' => ['users']], 'sort=id&include=users'],
    'both' => [['sideload' => ['users'], 'include' => ['groups']], 'include=users,groups'],
]);

it('rejects a sideload that is not a list without sending a request', function (): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->tickets()->find(42, ['include' => 'users']))
        ->toThrow(InvalidArgumentException::class, 'The Zendesk query parameter [include] must be a list of names');
    Http::assertNothingSent();
});

it('rejects a query value without a string form without sending a request', function (): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->tickets()->list(['page' => ['size' => 25]]))
        ->toThrow(InvalidArgumentException::class, 'The Zendesk query parameter [page] must be a string, number, boolean or null, array given.');
    Http::assertNothingSent();
});

it('lists a page of tickets with cursor pagination metadata', function (): void {
    $this->fakeZendesk([[
        'tickets' => [['id' => 1], ['id' => 2]],
        'meta' => ['has_more' => true, 'after_cursor' => 'cursor'],
        'links' => ['next' => 'https://example.zendesk.com/api/v2/tickets.json?page[after]=cursor'],
    ]]);

    $response = zendesk()->tickets()->list(['page[size]' => 25]);

    expect($response->tickets)->toHaveCount(2)
        ->and($response->tickets[0])->toBeInstanceOf(TicketResponse::class)
        ->and($response->tickets[0]->id)->toBe(1)
        ->and($response->tickets[1]->id)->toBe(2)
        ->and($response->meta)->toBe(['has_more' => true, 'after_cursor' => 'cursor'])
        ->and($response->links['next'])->toContain('page[after]=cursor');
    $request = $this->assertZendeskRequest('GET', 'tickets.json');
    expect($request->toPsrRequest()->getUri()->getQuery())->toBe('page%5Bsize%5D=25');
});

it('preserves offset pagination metadata for an empty page', function (): void {
    $this->fakeZendesk([[
        'tickets' => [],
        'count' => 25,
        'next_page' => null,
        'previous_page' => 'https://example.zendesk.com/api/v2/tickets.json?page=1',
    ]]);

    $response = zendesk()->tickets()->list(['page' => 2]);

    expect($response->tickets)->toBe([])
        ->and($response->count)->toBe(25)
        ->and($response->next_page)->toBeNull()
        ->and($response->previous_page)->toContain('page=1')
        ->and($response->meta)->toBe([])
        ->and($response->links)->toBe([]);
    $this->assertZendeskRequest('GET', 'tickets.json');
});

it('updates a ticket with a private comment', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42, 'status' => 'pending']]]);
    $attributes = ['status' => 'pending', 'comment' => ['body' => 'Waiting for details.', 'public' => false]];

    $ticket = zendesk()->tickets()->update(42, $attributes);

    expect($ticket->id)->toBe(42)->and($ticket->status)->toBe('pending');
    $this->assertZendeskRequest('PUT', 'tickets/42.json', payload: ['ticket' => $attributes]);
});

it('deletes a ticket with an empty response', function (): void {
    $this->fakeZendesk([Http::response(null, 204)]);

    zendesk()->tickets()->delete(42);

    $request = $this->assertZendeskRequest('DELETE', 'tickets/42.json');
    expect($request->body())->toBe('');
});
