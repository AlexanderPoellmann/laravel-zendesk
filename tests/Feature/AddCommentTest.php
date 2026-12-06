<?php

use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use Illuminate\Support\Facades\Http;

/*
 * Comments are added with PUT /api/v2/tickets/{id}.json and a `comment` in the ticket:
 * https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#creating-ticket-comments
 */

dataset('comment entry points', [
    'tickets()->addComment()' => [fn (CommentData $comment): TicketResponse => zendesk()->tickets()->addComment(42, $comment)],
    'ticket()->addComment()' => [fn (CommentData $comment): TicketResponse => zendesk()->ticket(42)->addComment($comment)],
]);

dataset('comments', [
    'a public comment' => [
        fn () => new CommentData('Thanks, we are on it.'),
        '{"ticket":{"comment":{"body":"Thanks, we are on it.","public":true}}}',
    ],
    'an HTML comment' => [
        fn () => new CommentData(htmlBody: '<p>Thanks, <strong>we are on it</strong>.</p>'),
        '{"ticket":{"comment":{"html_body":"<p>Thanks, <strong>we are on it<\/strong>.<\/p>","public":true}}}',
    ],
    'an internal note with uploads' => [
        fn () => new CommentData('Customer sent the invoice.', public: false, uploads: ['tok1', 'tok2']),
        '{"ticket":{"comment":{"body":"Customer sent the invoice.","public":false,"uploads":["tok1","tok2"]}}}',
    ],
    'a comment by another author' => [
        fn () => new CommentData('Called the customer.', authorId: 55),
        '{"ticket":{"comment":{"body":"Called the customer.","public":true,"author_id":55}}}',
    ],
]);

it('adds a comment to the ticket', function (Closure $addComment, Closure $comment, string $body): void {
    $this->fakeZendesk([['ticket' => ['id' => 42, 'status' => 'open']]]);

    $ticket = $addComment($comment());

    expect($ticket)->toBeInstanceOf(TicketResponse::class)
        ->and($ticket->id)->toBe(42);
    $request = $this->assertZendeskRequest('PUT', 'tickets/42.json');
    expect($request->body())->toBe($body);
})->with('comment entry points')->with('comments');

it('rejects an invalid comment', function (Closure $build, string $message): void {
    expect($build)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'neither body' => [fn () => new CommentData, 'A Zendesk comment takes exactly one of [body] and [htmlBody].'],
    'both bodies' => [fn () => new CommentData('Text', '<p>Text</p>'), 'A Zendesk comment takes exactly one of [body] and [htmlBody].'],
    'an empty body and an HTML body' => [fn () => new CommentData('', '<p>Text</p>'), 'A Zendesk comment takes exactly one of [body] and [htmlBody].'],
    'an empty body' => [fn () => new CommentData(''), 'A Zendesk comment needs a non-empty [body].'],
    'a blank HTML body' => [fn () => new CommentData(htmlBody: " \n"), 'A Zendesk comment needs a non-empty [htmlBody].'],
    'uploads with keys' => [fn () => new CommentData('Text', uploads: ['a' => 'tok']), 'The Zendesk comment [uploads] must be a list of upload tokens.'],
    'an empty upload token' => [fn () => new CommentData('Text', uploads: ['tok', '']), 'Every Zendesk upload token must be a non-empty string.'],
    'an upload token that is not a string' => [fn () => new CommentData('Text', uploads: [5]), 'Every Zendesk upload token must be a non-empty string.'],
    'author ID 0' => [fn () => new CommentData('Text', authorId: 0), 'A Zendesk comment author ID must be positive, [0] given.'],
]);

it('sends nothing for an invalid comment', function (Closure $addComment): void {
    $this->fakeZendesk([]);

    expect(fn () => $addComment(new CommentData('Text', '<p>Text</p>')))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with('comment entry points');

it('rejects a ticket ID below 1 without sending a request', function (int $id): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->tickets()->addComment($id, new CommentData('Text')))
        ->toThrow(InvalidArgumentException::class, "A Zendesk ticket ID must be positive, [{$id}] given.");
    Http::assertNothingSent();
})->with([0, -1]);

it('sends a comment once and throws a ConflictException for a 409', function (Closure $addComment): void {
    $this->fakeZendesk([Http::response(['error' => 'UpdateConflict', 'description' => 'Ticket was updated concurrently.'], 409), ['ticket' => ['id' => 42]]]);

    $exception = $this->thrownBy(fn () => $addComment(new CommentData('Text')));

    expect($exception)->toBeInstanceOf(ConflictException::class)
        ->and($exception->status())->toBe(409)
        ->and($exception->errorCode())->toBe('UpdateConflict')
        ->and($exception->operation())->toBe('add ticket comment')
        ->and($this->zendeskRequests())->toHaveCount(1);
})->with('comment entry points');

it('never retries a comment after a server error', function (Closure $addComment): void {
    $this->fakeZendesk([Http::response(['error' => 'Unavailable'], 503), ['ticket' => ['id' => 42]]]);

    expect(fn () => $addComment(new CommentData('Text')))->toThrow(ServerException::class)
        ->and($this->zendeskRequests())->toHaveCount(1);
})->with('comment entry points');
