<?php

use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function recipientUser(int $id, ?string $email): array
{
    return ['id' => $id, 'email' => $email, 'role' => 'end-user'];
}

function loadedTicket(array $attributes = []): TicketResponse
{
    return TicketResponse::from(['id' => 42, 'requester_id' => 10, ...$attributes]);
}

it('rejects a ticket ID that is not positive without sending a request', function (int $id): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->ticket($id))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([0, -1]);

it('finds, updates and deletes the ticket it was created for', function (): void {
    $this->fakeZendesk([
        ['ticket' => ['id' => 42, 'status' => 'open']],
        ['ticket' => ['id' => 42, 'status' => 'pending']],
        Http::response(null, 204),
    ]);
    $ticket = zendesk()->ticket(42);

    expect($ticket->id)->toBe(42)
        ->and($ticket->find(['include' => ['users']])->status)->toBe('open')
        ->and($ticket->update(['status' => 'pending'])->status)->toBe('pending');
    $ticket->delete();

    $requests = $this->zendeskRequests();
    expect(array_map(
        fn (Request $request): string => $request->method().' '.$request->toPsrRequest()->getUri()->getPath(),
        $requests,
    ))->toBe(['GET /api/v2/tickets/42.json', 'PUT /api/v2/tickets/42.json', 'DELETE /api/v2/tickets/42.json']);
    expect($requests[0]->toPsrRequest()->getUri()->getQuery())->toBe('include=users');
});

it('reads the requester, CCs and followers of a loaded ticket with one user request', function (): void {
    $this->fakeZendesk([['users' => [
        recipientUser(10, 'requester@example.com'),
        recipientUser(12, 'second-cc@example.com'),
        recipientUser(11, 'first-cc@example.com'),
        recipientUser(20, 'follower@example.com'),
    ]]]);

    $recipients = zendesk()->ticket(42)->recipients(loadedTicket(['email_cc_ids' => [12, 11], 'follower_ids' => [20]]));

    expect($recipients->toArray())->toBe([
        'requester_id' => 10,
        'requester_email' => 'requester@example.com',
        'cc_emails' => [11 => 'first-cc@example.com', 12 => 'second-cc@example.com'],
        'follower_emails' => [20 => 'follower@example.com'],
    ]);
    $request = $this->assertZendeskRequest('GET', 'users/show_many.json');
    // Commas unencoded, as v0.2 sent them.
    expect($request->toPsrRequest()->getUri()->getQuery())->toBe('ids=10,12,11,20');
});

it('asks for a user once when they have several roles on the ticket', function (): void {
    $this->fakeZendesk([['users' => [recipientUser(10, 'requester@example.com'), recipientUser(11, 'agent@example.com')]]]);

    $recipients = zendesk()->ticket(42)->recipients(loadedTicket(['email_cc_ids' => [10, 11], 'follower_ids' => [11]]));

    expect($recipients->cc_emails)->toBe([10 => 'requester@example.com', 11 => 'agent@example.com'])
        ->and($recipients->follower_emails)->toBe([11 => 'agent@example.com']);
    $request = $this->assertZendeskRequest('GET', 'users/show_many.json');
    expect($request->toPsrRequest()->getUri()->getQuery())->toBe('ids=10,11');
});

it('loads the ticket first when no loaded ticket is given', function (): void {
    $this->fakeZendesk([
        ['ticket' => ['id' => 42, 'requester_id' => 10]],
        ['users' => [recipientUser(10, 'requester@example.com')]],
    ]);

    $recipients = zendesk()->ticket(42)->recipients();

    $requests = $this->zendeskRequests();
    expect($recipients->requester_email)->toBe('requester@example.com')
        ->and($recipients->cc_emails)->toBe([])
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]->toPsrRequest()->getUri()->getPath())->toBe('/api/v2/tickets/42.json');
});

it('asks for at most 100 users per request', function (): void {
    $this->fakeZendesk([
        ['users' => array_map(fn (int $id): array => recipientUser($id, "user{$id}@example.com"), [10, ...range(101, 199)])],
        ['users' => array_map(fn (int $id): array => recipientUser($id, "user{$id}@example.com"), range(200, 250))],
    ]);

    $recipients = zendesk()->ticket(42)->recipients(loadedTicket(['email_cc_ids' => range(101, 250)]));

    expect($recipients->cc_emails)->toHaveCount(150)
        ->and($this->zendeskRequests())->toHaveCount(2);
});

it('trims and lowercases a valid email address', function (): void {
    $this->fakeZendesk([['users' => [recipientUser(10, " Requester@Example.COM \n")]]]);

    expect(zendesk()->ticket(42)->recipients(loadedTicket())->requester_email)->toBe('requester@example.com');
});

it('refuses recipients without a requester or a usable email address', function (array $ticket, array $users, string $message): void {
    $this->fakeZendesk([['users' => $users]]);

    expect(fn () => zendesk()->ticket(42)->recipients(loadedTicket($ticket)))
        ->toThrow(ZendeskException::class, $message);
})->with([
    'no requester' => [['requester_id' => null], [], 'The Zendesk ticket [42] has no requester.'],
    'requester without email' => [[], [recipientUser(10, null)], 'The Zendesk user [10] on ticket [42] has no usable email address.'],
    'only valid after lowercasing' => [[], [recipientUser(10, "\u{212A}@example.com")], 'The Zendesk user [10] on ticket [42]'],
    'invalid CC email' => [['email_cc_ids' => [11]], [recipientUser(10, 'requester@example.com'), recipientUser(11, 'not-an-email')], 'The Zendesk user [11] on ticket [42]'],
    'missing follower' => [['follower_ids' => [20]], [recipientUser(10, 'requester@example.com')], 'The Zendesk user [20] on ticket [42]'],
]);

it('refuses a loaded ticket that is a different ticket', function (): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->ticket(42)->recipients(TicketResponse::from(['id' => 43, 'requester_id' => 10])))
        ->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('finds the newest comment with the body on a later page', function (): void {
    $this->fakeZendesk([
        ['comments' => [['id' => 503, 'body' => 'Other']], 'meta' => ['has_more' => true, 'after_cursor' => 'cursor-2']],
        ['comments' => [
            ['id' => 502, 'body' => 'Here is the report.', 'public' => true, 'author_id' => 55, 'attachments' => [['id' => 301, 'file_name' => 'report.pdf']]],
            ['id' => 501, 'body' => 'Here is the report.', 'public' => true, 'author_id' => 55],
        ], 'meta' => ['has_more' => false, 'after_cursor' => 'cursor-3']],
    ]);

    $comment = zendesk()->ticket(42)->findComment('Here is the report.');

    expect($comment)->toBeInstanceOf(CommentResponse::class)
        ->and($comment->id)->toBe(502)
        ->and($comment->public)->toBeTrue()
        ->and($comment->author_id)->toBe(55)
        ->and($comment->attachments)->toBe([['id' => 301, 'file_name' => 'report.pdf']])
        ->and($comment->raw())->toBe(['id' => 502, 'body' => 'Here is the report.', 'public' => true, 'author_id' => 55, 'attachments' => [['id' => 301, 'file_name' => 'report.pdf']]]);
    $request = $this->zendeskRequests()[1];

    expect($request->toPsrRequest()->getUri()->getQuery())->toBe('page%5Bsize%5D=100&page%5Bafter%5D=cursor-2&sort=-created_at')
        ->and($request->toPsrRequest()->getUri()->getPath())->toBe('/api/v2/tickets/42/comments.json');
});

it('matches the comment ID as well when one is given', function (): void {
    $this->fakeZendesk([['comments' => [
        ['id' => 502, 'body' => 'Here is the report.'],
        ['id' => 501, 'body' => 'Here is the report.'],
    ]]]);

    expect(zendesk()->ticket(42)->findComment('Here is the report.', commentId: 501)?->id)->toBe(501);
});

it('returns null when no comment matches within the searched pages', function (int $maxPages, array $pages, int $requests): void {
    $this->fakeZendesk($pages);

    expect(zendesk()->ticket(42)->findComment('Here is the report.', maxPages: $maxPages))->toBeNull()
        ->and($this->zendeskRequests())->toHaveCount($requests);
})->with([
    'last page reached' => [5, [['comments' => [['id' => 1, 'body' => 'Other']], 'meta' => ['has_more' => false, 'after_cursor' => 'cursor-2']]], 1],
    'page limit reached' => [2, [
        ['comments' => [['id' => 2, 'body' => 'Other']], 'meta' => ['has_more' => true, 'after_cursor' => 'cursor-2']],
        ['comments' => [['id' => 1, 'body' => 'Other']], 'meta' => ['has_more' => true, 'after_cursor' => 'cursor-3']],
    ], 2],
]);

it('refuses to search fewer than one page without sending a request', function (): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->ticket(42)->findComment('Here is the report.', maxPages: 0))
        ->toThrow(InvalidArgumentException::class, 'At least one page of comments must be searched, [0] given.');
    Http::assertNothingSent();
});

it('rejects a comment page without comments', function (): void {
    $this->fakeZendesk([['meta' => ['has_more' => false]]]);

    expect(fn () => zendesk()->ticket(42)->findComment('Here is the report.'))
        ->toThrow(UnexpectedResponseException::class, 'without [comments]');
});

it('reports a failed ticket lookup as the operation that failed', function (Closure $operation, string $name): void {
    Http::fake(['*/api/v2/*' => TestCase::zendeskCurlFailure(7)]);

    $exception = $this->thrownBy($operation);

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->operation())->toBe($name);
})->with([
    'recipients' => [fn () => zendesk()->ticket(42)->recipients(loadedTicket()), 'find ticket recipients'],
    'comment' => [fn () => zendesk()->ticket(42)->findComment('Here is the report.'), 'find ticket comment'],
]);
