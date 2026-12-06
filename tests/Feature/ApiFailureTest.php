<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ApiException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnprocessableException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Spatie\LaravelData\Exceptions\CannotCreateData;

dataset('response operations', [
    'anonymous request' => [fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body')), 'create anonymous request', 'request'],
    'create ticket' => [fn () => zendesk()->tickets()->create(new TicketData('Help', 'Body')), 'create ticket', 'ticket'],
    'find ticket' => [fn () => zendesk()->tickets()->find(42), 'find ticket', 'ticket'],
    'list tickets' => [fn () => zendesk()->tickets()->list(), 'list tickets', 'tickets'],
    'update ticket' => [fn () => zendesk()->tickets()->update(42, ['status' => 'solved']), 'update ticket', 'ticket'],
    'user' => [fn () => zendesk()->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com')), 'create or update user', 'user'],
    'find user' => [fn () => zendesk()->users()->find(55), 'find user', 'user'],
    'current user' => [fn () => zendesk()->users()->me(), 'find current user', 'user'],
    'upload' => [fn () => zendesk()->uploads()->createAnonymous(new AttachmentData(__FILE__, 'text/plain', 'test.txt')), 'upload attachment', 'upload'],
]);

it('reports a connection failure as a ConnectionException of the operation', function (Closure $operation, string $name): void {
    Http::fake(['*/api/v2/*' => TestCase::zendeskCurlFailure(7)]);

    $exception = $this->thrownBy($operation);

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->operation())->toBe($name)
        ->and($exception->getMessage())->toContain("Zendesk operation [{$name}] failed");
})->with('response operations');

it('rejects a response without the expected resource', function (Closure $operation, string $name, string $property): void {
    $this->fakeZendesk([['unrelated' => true]]);

    $exception = $this->thrownBy($operation);

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->operation())->toBe($name)
        ->and($exception->getMessage())->toContain("without [{$property}]")
        ->and($exception->responseBody())->toBe('{"unrelated":true}');
})->with('response operations');

it('rejects a resource the response object cannot be built from', function (Closure $operation, string $name, string $property): void {
    // An entry without the required fields, such as a ticket without an ID.
    $this->fakeZendesk([[$property => $property === 'tickets' ? [['subject' => 'No ID']] : ['subject' => 'No ID']]]);

    $exception = $this->thrownBy($operation);

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->operation())->toBe($name)
        ->and($exception->getMessage())->toContain('that does not fit the expected format')
        ->and($exception->getPrevious())->toBeInstanceOf(CannotCreateData::class);
})->with('response operations');

it('rejects a field of the wrong type', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 'not a number']]]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->find(42));

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->getPrevious())->toBeInstanceOf(TypeError::class);
});

it('maps HTTP errors and does not retry a rejected ticket creation', function (): void {
    $this->fakeZendesk([Http::response(['error' => 'RecordInvalid'], 422), ['ticket' => ['id' => 42]]]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->create(new TicketData('Help', 'Body')));

    expect($exception)->toBeInstanceOf(UnprocessableException::class)
        ->and($exception->errorCode())->toBe('RecordInvalid')
        ->and($exception->operation())->toBe('create ticket');
    $this->assertZendeskRequest('POST', 'tickets.json');
});

it('reports a connection failure when deleting a ticket', function (): void {
    $this->fakeZendesk([TestCase::zendeskCurlFailure(28)]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->delete(42));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception)->toBeInstanceOf(ZendeskException::class)
        ->and($exception->operation())->toBe('delete ticket')
        ->and($exception->outcomeUnknown())->toBeTrue();
    $this->assertZendeskRequest('DELETE', 'tickets/42.json');
});

it('turns a redirect into an ApiException without following it', function (int $status): void {
    $this->fakeZendesk([Http::response('', $status, ['Location' => 'https://elsewhere.example/api/v2/tickets/42.json'])]);

    $exception = $this->thrownBy(fn () => zendesk()->tickets()->find(42));

    expect($exception::class)->toBe(ApiException::class)
        ->and($exception->status())->toBe($status)
        ->and($exception->operation())->toBe('find ticket');
    $this->assertZendeskRequest('GET', 'tickets/42.json');
})->with([301, 302, 307, 308]);
