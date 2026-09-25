<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use GuzzleHttp\Psr7\Response;

it('rejects malformed ticket entries instead of returning a partial page', function (mixed $entry): void {
    $this->fakeZendesk([['tickets' => [['id' => 1], $entry, ['id' => 2]]]]);

    expect(fn () => zendesk()->listTickets())->toThrow(ZendeskException::class, 'list tickets');
})->with([null, false, 42, 'invalid']);

it('finds a ticket and forwards query parameters', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42, 'status' => 'open']]]);

    $ticket = zendesk()->findTicket(42, ['include' => ['users']]);

    expect($ticket->id)->toBe(42)->and($ticket->status)->toBe('open');
    $request = $this->assertZendeskRequest('GET', 'tickets/42.json');
    expect($request->getUri()->getQuery())->toBe('include=users');
});

it('lists a page of tickets with cursor pagination metadata', function (): void {
    $this->fakeZendesk([[
        'tickets' => [['id' => 1], ['id' => 2]],
        'meta' => ['has_more' => true, 'after_cursor' => 'cursor'],
        'links' => ['next' => 'https://example.zendesk.com/api/v2/tickets.json?page[after]=cursor'],
    ]]);

    $response = zendesk()->listTickets(['page[size]' => 25]);

    expect($response->tickets)->toHaveCount(2)
        ->and($response->tickets[0])->toBeInstanceOf(TicketResponse::class)
        ->and($response->tickets[0]->id)->toBe(1)
        ->and($response->tickets[1]->id)->toBe(2)
        ->and($response->meta)->toBe(['has_more' => true, 'after_cursor' => 'cursor'])
        ->and($response->links['next'])->toContain('page[after]=cursor');
    $request = $this->assertZendeskRequest('GET', 'tickets.json');
    expect(rawurldecode($request->getUri()->getQuery()))->toBe('page[size]=25');
});

it('preserves offset pagination metadata for an empty page', function (): void {
    $this->fakeZendesk([[
        'tickets' => [],
        'count' => 25,
        'next_page' => null,
        'previous_page' => 'https://example.zendesk.com/api/v2/tickets.json?page=1',
    ]]);

    $response = zendesk()->listTickets(['page' => 2]);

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

    $ticket = zendesk()->updateTicket(42, $attributes);

    expect($ticket->id)->toBe(42)->and($ticket->status)->toBe('pending');
    $this->assertZendeskRequest('PUT', 'tickets/42.json', payload: ['ticket' => $attributes]);
});

it('deletes a ticket with an empty response', function (): void {
    $this->fakeZendesk([new Response(204)]);

    zendesk()->deleteTicket(42);

    $this->assertZendeskRequest('DELETE', 'tickets/42.json');
});
