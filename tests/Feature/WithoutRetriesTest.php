<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ApiException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Support\Facades\Http;

/** A response timeout: Zendesk may have processed the request, but no answer arrived. */
function lostResponse(): Closure
{
    return TestCase::zendeskCurlFailure(28, 'cURL error 28: Operation timed out');
}

/** A response that every write operation accepts, in case one is wrongly retried. */
function anyWriteResponse(): array
{
    return [
        'ticket' => ['id' => 42],
        'request' => ['id' => 42],
        'user' => ['id' => 42, 'name' => 'Doe, John', 'email' => 'john@example.com'],
        'upload' => ['token' => 'upload-token', 'expires_at' => '2026-09-26T00:00:00Z', 'attachments' => []],
    ];
}

/**
 * Every write the package sends, with its method and path. Each operation
 * receives an existing file to upload.
 *
 * @return array<string, array{Closure(Zendesk, string): mixed, string, string}>
 */
function writeOperations(): array
{
    return [
        'create ticket' => [fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Help', 'Body')), 'POST', 'tickets.json'],
        'update ticket' => [fn (Zendesk $zendesk) => $zendesk->tickets()->update(42, ['status' => 'pending']), 'PUT', 'tickets/42.json'],
        'delete ticket' => [fn (Zendesk $zendesk) => $zendesk->tickets()->delete(42), 'DELETE', 'tickets/42.json'],
        'anonymous request' => [fn (Zendesk $zendesk) => $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body')), 'POST', 'requests.json'],
        'create or update user' => [fn (Zendesk $zendesk) => $zendesk->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com')), 'POST', 'users/create_or_update.json'],
        'anonymous upload' => [fn (Zendesk $zendesk, string $file) => $zendesk->uploads()->createAnonymous(new AttachmentData($file, 'text/plain', 'report.txt')), 'POST', 'uploads.json'],
        'authenticated upload' => [fn (Zendesk $zendesk, string $file) => $zendesk->uploads()->create(new AttachmentData($file, 'text/plain', 'report.txt')), 'POST', 'uploads.json'],
    ];
}

it('retries a read after a lost response', function (): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42]]]);

    expect(zendesk()->tickets()->find(42)->id)->toBe(42)
        ->and($this->zendeskRequests())->toHaveCount(2);
});

it('sends a write only once after a lost response', function (Closure $operation, string $method, string $path): void {
    $file = tempnam(sys_get_temp_dir(), 'zendesk-test-');
    file_put_contents($file, 'file contents');
    $this->fakeZendesk([lostResponse(), anyWriteResponse()]);

    try {
        expect(fn () => $operation(zendesk(), $file))->toThrow(ConnectionException::class);
    } finally {
        unlink($file);
    }

    $requests = $this->zendeskRequests();
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->method())->toBe($method)
        ->and($requests[0]->toPsrRequest()->getUri()->getPath())->toBe("/api/v2/{$path}");
})->with(writeOperations());

it('retries a read after a retryable status code', function (int $status): void {
    $this->fakeZendesk([Http::response(null, $status), ['ticket' => ['id' => 42]]]);

    expect(zendesk()->tickets()->find(42)->id)->toBe(42)
        ->and($this->zendeskRequests())->toHaveCount(2);
})->with([408, 429, 500, 503, 504]);

it('does not retry a write after a retryable status code', function (int $status): void {
    $this->fakeZendesk([Http::response(null, $status), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->tickets()->create(new TicketData('Help', 'Body')))->toThrow(ApiException::class);
    expect($this->zendeskRequests())->toHaveCount(1);
})->with([408, 429, 500, 503, 504]);

it('does not retry a read after another error status code', function (int $status): void {
    $this->fakeZendesk([Http::response(null, $status), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->tickets()->find(42))->toThrow(ApiException::class);
    expect($this->zendeskRequests())->toHaveCount(1);
})->with([400, 404, 419, 422]);

it('does not retry a read inside withoutRetries', function (): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->withoutRetries(fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)))
        ->toThrow(ConnectionException::class);
    expect($this->zendeskRequests())->toHaveCount(1);
});

it('sends a state-changing request only once inside withoutRetries', function (Closure $operation, string $path): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42], 'request' => ['id' => 42]]]);

    expect(fn () => zendesk()->withoutRetries($operation))->toThrow(ConnectionException::class);
    $requests = $this->zendeskRequests();
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->toPsrRequest()->getUri()->getPath())->toBe("/api/v2/{$path}");
})->with([
    'authenticated ticket' => [fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Help', 'Body')), 'tickets.json'],
    'anonymous request' => [fn (Zendesk $zendesk) => $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body')), 'requests.json'],
]);

it('passes the Zendesk instance to the callback', function (): void {
    $zendesk = zendesk();

    expect($zendesk->withoutRetries(fn (Zendesk $received): Zendesk => $received))->toBe($zendesk);
});

it('returns the result and restores retries afterwards', function (bool $callbackThrows): void {
    $this->fakeZendesk([['ticket' => ['id' => 41]], lostResponse(), ['ticket' => ['id' => 42]]]);

    if ($callbackThrows) {
        expect(fn () => zendesk()->withoutRetries(function (): never {
            zendesk()->tickets()->find(41);

            throw new RuntimeException('Callback failed');
        }))->toThrow(RuntimeException::class, 'Callback failed');
    } else {
        expect(zendesk()->withoutRetries(fn () => zendesk()->tickets()->find(41)->id))->toBe(41);
    }

    expect(zendesk()->tickets()->find(42)->id)->toBe(42)
        ->and($this->zendeskRequests())->toHaveCount(3);
})->with(['callback returns' => false, 'callback throws' => true]);

it('keeps retries off in nested calls until the outer call ends', function (): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->withoutRetries(function (): void {
        zendesk()->withoutRetries(fn () => null);
        zendesk()->tickets()->find(42);
    }))->toThrow(ConnectionException::class);
    expect($this->zendeskRequests())->toHaveCount(1);
});

it('works without authenticated credentials', function (): void {
    config()->set('laravel-zendesk.token', null);
    $this->fakeZendesk([lostResponse(), ['request' => ['id' => 42]]]);

    expect(fn () => zendesk()->withoutRetries(
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body')),
    ))->toThrow(ConnectionException::class, 'create anonymous request');
    expect($this->zendeskRequests())->toHaveCount(1);
});
