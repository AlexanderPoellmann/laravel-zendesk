<?php

use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/*
 * Safe updates: `safe_update` and `updated_stamp` in the ticket object, refused with a 409
 * "UpdateConflict" when the ticket changed since.
 * https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#protecting-against-ticket-update-collisions
 */

dataset('safe update entry points', [
    'tickets()->update()' => [
        fn (DateTimeInterface|string $since): TicketResponse => zendesk()->tickets()->update(42, ['status' => 'solved'], ifUnmodifiedSince: $since),
        ['status' => 'solved'],
    ],
    'ticket()->update()' => [
        fn (DateTimeInterface|string $since): TicketResponse => zendesk()->ticket(42)->update(['status' => 'solved'], ifUnmodifiedSince: $since),
        ['status' => 'solved'],
    ],
    'tickets()->addComment()' => [
        fn (DateTimeInterface|string $since): TicketResponse => zendesk()->tickets()->addComment(42, new CommentData('Done.'), ifUnmodifiedSince: $since),
        ['comment' => ['body' => 'Done.', 'public' => true]],
    ],
    'ticket()->addComment()' => [
        fn (DateTimeInterface|string $since): TicketResponse => zendesk()->ticket(42)->addComment(new CommentData('Done.'), ifUnmodifiedSince: $since),
        ['comment' => ['body' => 'Done.', 'public' => true]],
    ],
]);

dataset('unmodified since', [
    'the updated_at string, as given' => [fn () => '2021-08-24T16:53:51Z', '2021-08-24T16:53:51Z'],
    'a string in another format, as given' => [fn () => '2021-08-24 18:53:51 +02:00', '2021-08-24 18:53:51 +02:00'],
    'a DateTimeImmutable in Vienna summer time' => [fn () => new DateTimeImmutable('2021-08-24 18:53:51', new DateTimeZone('Europe/Vienna')), '2021-08-24T16:53:51Z'],
    'a DateTime with an offset and microseconds' => [fn () => new DateTime('2021-08-24T12:53:51.987654-04:00'), '2021-08-24T16:53:51Z'],
    'a Carbon date in Vienna winter time' => [fn () => Carbon::parse('2021-12-24 08:00:00', 'Europe/Vienna'), '2021-12-24T07:00:00Z'],
]);

it('sends a safe update', function (Closure $operation, array $attributes, Closure $since, string $stamp): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);
    $given = $since();
    $before = $given instanceof DateTimeInterface ? [$given->format(DATE_RFC3339_EXTENDED), $given->getTimezone()->getName()] : null;

    $operation($given);

    $this->assertZendeskRequest('PUT', 'tickets/42.json', payload: ['ticket' => [...$attributes, 'safe_update' => true, 'updated_stamp' => $stamp]]);

    // A mutable date is not changed by the conversion to UTC.
    if ($given instanceof DateTimeInterface) {
        expect([$given->format(DATE_RFC3339_EXTENDED), $given->getTimezone()->getName()])->toBe($before);
    }
})->with('safe update entry points')->with('unmodified since');

it('sends the safe update byte for byte', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]], ['ticket' => ['id' => 42]]]);

    zendesk()->ticket(42)->update(['status' => 'solved'], ifUnmodifiedSince: '2021-08-24T16:53:51Z');
    zendesk()->ticket(42)->addComment(new CommentData('Done.', public: false), ifUnmodifiedSince: new DateTimeImmutable('2021-08-24 18:53:51', new DateTimeZone('Europe/Vienna')));

    expect(array_map(fn ($request): string => $request->body(), $this->zendeskRequests()))->toBe([
        '{"ticket":{"status":"solved","safe_update":true,"updated_stamp":"2021-08-24T16:53:51Z"}}',
        '{"ticket":{"comment":{"body":"Done.","public":false},"safe_update":true,"updated_stamp":"2021-08-24T16:53:51Z"}}',
    ]);
});

it('lets ifUnmodifiedSince win over the same keys in the attributes', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->update(42, ['safe_update' => false, 'updated_stamp' => 'old', 'status' => 'open'], ifUnmodifiedSince: '2021-08-24T16:53:51Z');

    $this->assertZendeskRequest('PUT', 'tickets/42.json', payload: ['ticket' => ['safe_update' => true, 'updated_stamp' => '2021-08-24T16:53:51Z', 'status' => 'open']]);
});

it('sends no safe update without ifUnmodifiedSince', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]], ['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->update(42, ['status' => 'open'], ifUnmodifiedSince: null);
    zendesk()->tickets()->addComment(42, new CommentData('Text'));

    expect(array_map(fn ($request): string => $request->body(), $this->zendeskRequests()))->toBe([
        '{"ticket":{"status":"open"}}',
        '{"ticket":{"comment":{"body":"Text","public":true}}}',
    ]);
});

it('rejects an empty ifUnmodifiedSince without sending a request', function (Closure $operation, array $attributes, string $since): void {
    $this->fakeZendesk([]);

    expect(fn () => $operation($since))
        ->toThrow(InvalidArgumentException::class, "A Zendesk safe update needs the ticket's [updated_at], an empty [ifUnmodifiedSince] given.");
    Http::assertNothingSent();
})->with('safe update entry points')->with(['empty' => '', 'blank' => '  ']);

it('throws a ConflictException for an UpdateConflict and sends the update once', function (Closure $operation): void {
    // The single-ticket response from the Zendesk guide.
    $this->fakeZendesk([
        Http::response([
            'description' => 'Safe Update prevented the update due to outdated ticket data. Please fetch the latest ticket data and try again.',
            'error' => 'UpdateConflict',
        ], 409),
        ['ticket' => ['id' => 42]],
    ]);

    $exception = $this->thrownBy(fn () => $operation('2021-08-24T16:53:51Z'));

    expect($exception)->toBeInstanceOf(ConflictException::class)
        ->and($exception->status())->toBe(409)
        ->and($exception->errorCode())->toBe('UpdateConflict')
        ->and($this->zendeskRequests())->toHaveCount(1);
})->with('safe update entry points');
