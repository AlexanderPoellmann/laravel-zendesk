<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnprocessableException;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\RotatingTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use Illuminate\Support\Facades\Http;

it('sends the trimmed idempotency key as a header', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->create(new TicketData('Help', 'Body'), idempotencyKey: ' 0197b2f4-6d1c-7c3e-9a55-3f1f4c0a9d10 ');

    $request = $this->assertZendeskRequest('POST', 'tickets.json', payload: ['ticket' => ['subject' => 'Help', 'comment' => ['body' => 'Body']]]);
    expect($request->header('Idempotency-Key'))->toBe(['0197b2f4-6d1c-7c3e-9a55-3f1f4c0a9d10'])
        ->and($request->header('Content-Type'))->toBe(['application/json'])
        ->and($request->header('Accept'))->toBe(['application/json']);
});

it('sends no idempotency key unless one is given', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->create(new TicketData('Help', 'Body'));

    expect($this->assertZendeskRequest('POST', 'tickets.json')->hasHeader('Idempotency-Key'))->toBeFalse();
});

it('rejects an unusable idempotency key before sending', function (string $key, string $message): void {
    Http::fake();

    expect(fn () => zendesk()->tickets()->create(new TicketData('Help', 'Body'), $key))
        ->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    'empty' => ['', 'must not be blank'],
    'blank' => [" \t\n", 'must not be blank'],
    'line break' => ["order\r\nX-Other: 1", 'without control characters'],
]);

it('reports a key used with a different body', function (): void {
    $this->fakeZendesk([Http::response([
        'error' => 'IdempotentRequestError',
        'description' => 'Request parameters don\'t match the given idempotency key',
    ], 400)]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->create(new TicketData('Help', 'Other body'), 'order-1001'));

    expect($exception)->toBeInstanceOf(UnprocessableException::class)
        ->and($exception->status())->toBe(400)
        ->and($exception->errorCode())->toBe('IdempotentRequestError');
});

it('does not retry a create with an idempotency key', function (Closure $failure): void {
    $this->fakeZendesk([$failure(), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->tickets()->create(new TicketData('Help', 'Body'), 'order-1001'))->toThrow(ConnectionException::class);
    expect($this->zendeskRequests())->toHaveCount(1);
})->with([
    'timeout' => [fn () => TestCase::zendeskCurlFailure(28)],
    'no connection' => [fn () => TestCase::zendeskCurlFailure(7)],
]);

it('sends the same key when a create is resent after a 401', function (): void {
    config()->set('laravel-zendesk.token_provider', RotatingTokenProvider::class);
    $this->fakeZendesk([Http::response([], 401), ['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->create(new TicketData('Help', 'Body'), 'order-1001');

    expect(array_map(fn ($request) => $request->header('Idempotency-Key'), $this->zendeskRequests()))
        ->toBe([['order-1001'], ['order-1001']]);
});
