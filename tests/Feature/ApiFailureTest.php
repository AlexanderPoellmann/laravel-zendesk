<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use GuzzleHttp\Psr7\Response;
use Zendesk\API\Exceptions\ApiResponseException;

dataset('response operations', [
    'anonymous request' => [fn () => zendesk()->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body'), 'create anonymous request', 'request'],
    'create ticket' => [fn () => zendesk()->createTicket('Help', 'Body'), 'create ticket', 'ticket'],
    'find ticket' => [fn () => zendesk()->findTicket(42), 'find ticket', 'ticket'],
    'list tickets' => [fn () => zendesk()->listTickets(), 'list tickets', 'tickets'],
    'update ticket' => [fn () => zendesk()->updateTicket(42, ['status' => 'solved']), 'update ticket', 'ticket'],
    'user' => [fn () => zendesk()->createOrUpdateUser('John', 'Doe', 'john@example.com'), 'create or update user', 'user'],
    'find user' => [fn () => zendesk()->findUser(55), 'find user', 'user'],
    'current user' => [fn () => zendesk()->currentUser(), 'find current user', 'user'],
    'upload' => [fn () => zendesk()->uploadAttachment(__FILE__, 'text/plain', 'test.txt'), 'upload attachment', 'upload'],
]);

it('retains the original exception when an operation fails', function (Closure $operation, string $name): void {
    $previous = new RuntimeException('upstream failed');
    $this->fakeZendesk([$previous]);

    try {
        $operation();
        $this->fail('Expected a ZendeskException.');
    } catch (ZendeskException $exception) {
        expect($exception->getMessage())->toContain($name)
            ->and($exception->getPrevious())->toBe($previous);
    }
})->with('response operations');

it('rejects a response without the expected resource', function (Closure $operation, string $name, string $property): void {
    $this->fakeZendesk([[]]);

    expect($operation)->toThrow(ZendeskException::class, "Zendesk operation [{$name}] returned a response without [{$property}].");
})->with('response operations');

it('wraps failures while mapping an incomplete resource', function (Closure $operation, string $name, string $property): void {
    $this->fakeZendesk([[$property => $property === 'tickets' ? [[]] : []]]);

    try {
        $operation();
        $this->fail('Expected a ZendeskException.');
    } catch (ZendeskException $exception) {
        expect($exception->getMessage())->toContain($name)
            ->and($exception->getPrevious())->toBeInstanceOf(Throwable::class);
    }
})->with('response operations');

it('wraps HTTP errors and does not retry a rejected ticket creation', function (): void {
    $this->fakeZendesk([new Response(422, ['Content-Type' => 'application/json'], '{"error":"RecordInvalid"}')]);

    try {
        zendesk()->createTicket('Help', 'Body');
        $this->fail('Expected a ZendeskException.');
    } catch (ZendeskException $exception) {
        expect($exception->getMessage())->toContain('create ticket')
            ->and($exception->getPrevious())->toBeInstanceOf(ApiResponseException::class);
    }
    $this->assertZendeskRequest('POST', 'tickets.json');
});

it('wraps failures when deleting a ticket', function (): void {
    $previous = new RuntimeException('upstream failed');
    $this->fakeZendesk([$previous]);

    try {
        zendesk()->deleteTicket(42);
        $this->fail('Expected a ZendeskException.');
    } catch (ZendeskException $exception) {
        expect($exception->getMessage())->toContain('delete ticket')
            ->and($exception->getPrevious())->toBe($previous);
    }
});
