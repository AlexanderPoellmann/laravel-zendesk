<?php

use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Enums\SortOrder;
use AlexanderPoellmann\LaravelZendesk\Enums\TicketSort;
use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\RateLimitedException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnprocessableException;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Support\Facades\Http;

/** A search response with these results and any further top-level keys. */
function searchResponse(array $results = [], array $extra = []): array
{
    return ['results' => $results, 'facets' => null, 'next_page' => null, 'previous_page' => null, 'count' => count($results)] + $extra;
}

it('sends the query with the defaults', function (): void {
    $this->fakeZendesk([searchResponse()]);

    zendesk()->tickets()->search('  damaged parcel ');

    expect($this->assertZendeskRequest('GET', 'search.json')->url())
        ->toBe('https://example.zendesk.com/api/v2/search.json?query=type:ticket%20damaged%20parcel&per_page=100&page=1&include=tickets(users)');
});

it('sends sorting and paging', function (): void {
    $this->fakeZendesk([searchResponse()]);

    zendesk()->tickets()->search('damaged parcel', perPage: 20, sortBy: TicketSort::UpdatedAt, sortOrder: SortOrder::Descending, page: 3);

    expect($this->assertZendeskRequest('GET', 'search.json')->url())
        ->toBe('https://example.zendesk.com/api/v2/search.json?query=type:ticket%20damaged%20parcel&sort_by=updated_at&sort_order=desc&per_page=20&page=3&include=tickets(users)');
});

it('sends every sort value Zendesk documents', function (TicketSort $sort, string $value): void {
    $this->fakeZendesk([searchResponse()]);

    zendesk()->tickets()->search('help', sortBy: $sort, sortOrder: SortOrder::Ascending);

    expect($this->assertZendeskRequest('GET', 'search.json')->url())->toContain("&sort_by={$value}&sort_order=asc&");
})->with([
    [TicketSort::UpdatedAt, 'updated_at'],
    [TicketSort::CreatedAt, 'created_at'],
    [TicketSort::Priority, 'priority'],
    [TicketSort::Status, 'status'],
    [TicketSort::TicketType, 'ticket_type'],
]);

it('sends the search text literally', function (string $text): void {
    $this->fakeZendesk([searchResponse()]);

    zendesk()->tickets()->search($text);

    parse_str($this->assertZendeskRequest('GET', 'search.json')->toPsrRequest()->getUri()->getQuery(), $query);
    expect($query)->toBe(['query' => "type:ticket {$text}", 'per_page' => '100', 'page' => '1', 'include' => 'tickets(users)']);
})->with([
    'an escape' => 'type%3Auser',
    'percent' => '100% off %zz %25',
    'plus' => 'jane+shop@example.com',
    'ampersand' => 'Smith & Sons&page=9',
    'hash and equals' => '#1001 a=b',
    'semicolon' => 'a;b',
    'quotes' => '"damaged parcel" \'x\'',
    'umlauts' => 'Pöllmann Schlüssel ß €',
    'operators' => 'requester:jane@example.com status<solved -tags:spam created>2026-01-01',
]);

it('rejects invalid arguments before sending', function (Closure $search, string $message): void {
    Http::fake();

    expect(fn () => $search(zendesk()))->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    'empty query' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search(''), 'needs a query'],
    'blank query' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search(" \n\t"), 'needs a query'],
    'no tickets per page' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search('help', perPage: 0), '1 to 100 tickets per page, [0] given'],
    'too many per page' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search('help', perPage: 101), '1 to 100 tickets per page, [101] given'],
    'page 0' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search('help', page: 0), 'at least 1, [0] given'],
    'page 11 of 100' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search('help', page: 11), 'only the first 1000 results'],
    'page 51 of 20' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search('help', perPage: 20, page: 51), 'only the first 1000 results'],
    'a huge page' => [fn (Zendesk $zendesk) => $zendesk->tickets()->search('help', page: PHP_INT_MAX), 'only the first 1000 results'],
]);

it('allows the last page within the first 1,000 results', function (int $perPage, int $page): void {
    $this->fakeZendesk([searchResponse()]);

    zendesk()->tickets()->search('help', perPage: $perPage, page: $page);

    $this->assertZendeskRequest('GET', 'search.json');
})->with([[100, 10], [20, 50], [1, 1000], [30, 34]]);

it('returns the tickets with their requesters', function (): void {
    $payload = searchResponse([
        ['id' => 1, 'result_type' => 'ticket', 'subject' => 'Damaged', 'requester_id' => 7],
        ['id' => 2, 'result_type' => 'ticket', 'requester_id' => 8],
        ['id' => 3, 'result_type' => 'ticket'],
    ], ['users' => [['id' => 9, 'name' => 'Agent'], ['id' => 7, 'name' => 'Doe, Jane', 'email' => 'jane@example.com']]]);
    $payload['count'] = 5000;
    $payload['next_page'] = 'https://example.zendesk.com/api/v2/search.json?page=2';
    $this->fakeZendesk([$payload]);

    $page = zendesk()->tickets()->search('damaged');

    expect($page->tickets)->toHaveCount(3)
        ->and($page->tickets[0]->subject)->toBe('Damaged')
        ->and($page->tickets[0]->requester())->toBeInstanceOf(UserResponse::class)
        ->and($page->tickets[0]->requester()?->name)->toBe('Doe, Jane')
        ->and($page->tickets[0]->requester()?->email)->toBe('jane@example.com')
        ->and($page->tickets[1]->requester())->toBeNull()
        ->and($page->tickets[2]->requester())->toBeNull()
        ->and($page->count)->toBe(5000)
        ->and($page->next_page)->toContain('page=2')
        ->and($page->raw())->toBe($payload);
});

it('returns no requester when the users are not sideloaded as a top-level list', function (array $extra): void {
    $this->fakeZendesk([searchResponse([['id' => 1, 'result_type' => 'ticket', 'requester_id' => 7, 'users' => [['id' => 7]]]], $extra)]);

    expect(zendesk()->tickets()->search('help')->tickets[0]->requester())->toBeNull();
})->with([
    'missing' => [[]],
    'null' => [['users' => null]],
    'not a list' => [['users' => 'x']],
    'unusable entries' => [['users' => [null, 'x', 7, ['name' => 'No ID'], ['id' => [7]]]]],
]);

it('skips other result types and returns an array list', function (): void {
    $this->fakeZendesk([searchResponse([
        ['id' => 7, 'result_type' => 'user', 'name' => 'Jane'],
        ['id' => 1, 'result_type' => 'ticket'],
        ['id' => 8, 'result_type' => 'organization'],
        ['id' => 9],
        ['id' => 2, 'result_type' => 'ticket'],
    ])]);

    $tickets = zendesk()->tickets()->search('help')->tickets;

    expect(array_is_list($tickets))->toBeTrue()
        ->and(array_column($tickets, 'id'))->toBe([1, 2]);
});

it('returns an empty page', function (): void {
    $this->fakeZendesk([searchResponse()]);

    $page = zendesk()->tickets()->search('nothing');

    expect($page->tickets)->toBe([])->and($page->count)->toBe(0);
});

it('rejects a malformed response', function (array $payload): void {
    $this->fakeZendesk([$payload]);

    expect(fn () => zendesk()->tickets()->search('help'))
        ->toThrow(UnexpectedResponseException::class, 'Zendesk operation [search tickets] failed');
})->with([
    'entry that is no object' => [['results' => [['id' => 1, 'result_type' => 'ticket'], 'x']]],
    'ticket without an ID' => [['results' => [['result_type' => 'ticket']]]],
    'no results' => [['tickets' => []]],
]);

it('maps failures to the typed exceptions', function (int $status, string $class): void {
    $this->fakeZendesk([Http::response(['error' => 'Failed'], $status, ['Retry-After' => '60'])]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->search('jane@example.com'));

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->operation())->toBe('search tickets')
        ->and($exception->getMessage())->toContain('query=type:ticket%20jane@example.com')
        ->and($exception->context()['url'])->toContain('query=type:ticket%20jane@example.com');
    $this->assertZendeskRequest('GET', 'search.json');
})->with([
    '403' => [403, AuthenticationException::class],
    '422' => [422, UnprocessableException::class],
    '429' => [429, RateLimitedException::class],
]);

it('retries like any read and maps a connection failure', function (): void {
    $this->fakeZendesk([TestCase::zendeskCurlFailure(28), Http::response([], 503), TestCase::zendeskCurlFailure(7)]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->search('help'));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->operation())->toBe('search tickets')
        ->and($this->zendeskRequests())->toHaveCount(3);
});

it('searches within one time limit', function (): void {
    $this->freezeTime();
    $timeout = null;
    Http::fake(function ($request, array $options) use (&$timeout) {
        $timeout = $options['timeout'];

        return Http::response(searchResponse());
    });

    zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->search('help'));

    expect($timeout)->toBe(5.0);
});
