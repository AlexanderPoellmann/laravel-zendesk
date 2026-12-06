<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * findComment() reads the comments newest first with cursor pagination:
 * https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#list-comments
 * https://developer.zendesk.com/api-reference/introduction/pagination/#using-cursor-pagination
 */

/** A page of comments as Zendesk returns it; links.next points at another host on purpose. */
function commentPage(array $comments, bool $hasMore, ?string $afterCursor): array
{
    return [
        'comments' => $comments,
        'meta' => ['has_more' => $hasMore, 'after_cursor' => $afterCursor, 'before_cursor' => 'before'],
        'links' => [
            'next' => 'https://attacker.example.net/api/v2/tickets/42/comments.json?page[size]=100&page[after]='.$afterCursor,
            'prev' => 'https://attacker.example.net/api/v2/tickets/42/comments.json?page[size]=100&page[before]=before',
        ],
    ];
}

it('asks for 100 comments newest first with cursor pagination', function (): void {
    $this->fakeZendesk([commentPage([['id' => 1, 'body' => 'Other']], false, null)]);

    expect(zendesk()->ticket(42)->findComment('Here is the report.'))->toBeNull();

    $request = $this->assertZendeskRequest('GET', 'tickets/42/comments.json');
    expect($request->toPsrRequest()->getUri()->getQuery())->toBe('page%5Bsize%5D=100&sort=-created_at')
        ->and(self::zendeskQuery($request))->toBe('page[size]=100&sort=-created_at');
});

it('follows the after cursor over three pages to a match on the last one', function (): void {
    $this->fakeZendesk([
        commentPage([['id' => 9, 'body' => 'Other']], true, 'cursor-2'),
        commentPage([['id' => 8, 'body' => 'Other']], true, 'cursor-3'),
        commentPage([['id' => 7, 'body' => 'Here is the report.'], ['id' => 6, 'body' => 'Here is the report.']], true, 'cursor-4'),
    ]);

    expect(zendesk()->ticket(42)->findComment('Here is the report.')?->id)->toBe(7);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values()->all();
    expect(array_map(fn (Request $request): string => $request->method().' '.rawurldecode($request->url()), $requests))->toBe([
        'GET https://example.zendesk.com/api/v2/tickets/42/comments.json?page[size]=100&sort=-created_at',
        'GET https://example.zendesk.com/api/v2/tickets/42/comments.json?page[size]=100&page[after]=cursor-2&sort=-created_at',
        'GET https://example.zendesk.com/api/v2/tickets/42/comments.json?page[size]=100&page[after]=cursor-3&sort=-created_at',
    ]);
});

it('never requests links.next', function (): void {
    $this->fakeZendesk([
        commentPage([['id' => 9, 'body' => 'Other']], true, 'cursor-2'),
        commentPage([['id' => 8, 'body' => 'Other']], false, null),
    ]);

    expect(zendesk()->ticket(42)->findComment('Here is the report.'))->toBeNull();

    $hosts = Http::recorded()->map(fn (array $pair): string => $pair[0]->toPsrRequest()->getUri()->getHost())->values()->all();
    expect($hosts)->toBe(['example.zendesk.com', 'example.zendesk.com']);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'attacker'));
});

it('stops when has_more is false, even with a cursor', function (): void {
    $this->fakeZendesk([commentPage([['id' => 9, 'body' => 'Other']], false, 'cursor-2')]);

    expect(zendesk()->ticket(42)->findComment('Here is the report.', maxPages: 5))->toBeNull()
        ->and($this->zendeskRequests())->toHaveCount(1);
});

it('stops without meta, as on the last page', function (): void {
    $this->fakeZendesk([['comments' => [['id' => 9, 'body' => 'Other']]]]);

    expect(zendesk()->ticket(42)->findComment('Here is the report.'))->toBeNull()
        ->and($this->zendeskRequests())->toHaveCount(1);
});

it('searches no more than maxPages pages', function (int $maxPages): void {
    $this->fakeZendesk(array_map(
        fn (int $page): array => commentPage([['id' => 100 - $page, 'body' => 'Other']], true, 'cursor-'.($page + 1)),
        range(1, $maxPages + 1),
    ));

    expect(zendesk()->ticket(42)->findComment('Here is the report.', maxPages: $maxPages))->toBeNull()
        ->and($this->zendeskRequests())->toHaveCount($maxPages);
})->with([1, 3]);

it('rejects a malformed page', function (array $page, string $problem): void {
    $this->fakeZendesk([$page]);

    $exception = $this->thrownBy(fn () => zendesk()->ticket(42)->findComment('Here is the report.'));

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->getMessage())->toContain($problem)
        ->and($exception->operation())->toBe('find ticket comment')
        ->and($this->zendeskRequests())->toHaveCount(1);
})->with([
    'without comments' => [['meta' => ['has_more' => false]], 'without [comments]'],
    'comments that are not a list' => [['comments' => 'none', 'meta' => ['has_more' => false]], 'with [comments] that is not a JSON object or array'],
    'has_more without after_cursor' => [['comments' => [], 'meta' => ['has_more' => true]], 'with [meta.has_more] but without [meta.after_cursor]'],
    'has_more with an empty after_cursor' => [['comments' => [], 'meta' => ['has_more' => true, 'after_cursor' => '']], 'with [meta.has_more] but without [meta.after_cursor]'],
    'has_more with a numeric after_cursor' => [['comments' => [], 'meta' => ['has_more' => true, 'after_cursor' => 5]], 'with [meta.has_more] but without [meta.after_cursor]'],
]);
