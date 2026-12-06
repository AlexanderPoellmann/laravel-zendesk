<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk as ZendeskFacade;
use AlexanderPoellmann\LaravelZendesk\Support\Deprecations;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The flat methods of 0.2 are deprecated aliases of the resource methods: each sends the same
 * request, returns the same result and triggers one E_USER_DEPRECATED per process.
 */

beforeEach(function (): void {
    Deprecations::flushState();
});

afterEach(function (): void {
    Deprecations::flushState();
});

/** A response that every operation accepts. */
function aliasResponse(): array
{
    return [
        'ticket' => ['id' => 42, 'subject' => 'Subject'],
        'tickets' => [['id' => 42]],
        'request' => ['id' => 42, 'status' => 'new'],
        'user' => ['id' => 55, 'role' => 'agent'],
        'upload' => ['token' => 't', 'expires_at' => 'x', 'attachments' => []],
    ];
}

/** Each alias with its replacement, the alias name and the replacement named in the notice. */
dataset('aliases', [
    'createTicket' => [
        fn (Zendesk $zendesk) => $zendesk->createTicket('Subject', 'Body', Priority::High, ['tok'], ['tags' => ['web']]),
        fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Subject', 'Body', Priority::High, ['tok'], ['tags' => ['web']])),
        'createTicket', 'tickets()->create()',
    ],
    'createTicket without a priority' => [
        fn (Zendesk $zendesk) => $zendesk->createTicket('Subject', 'Body'),
        fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Subject', 'Body')),
        'createTicket', 'tickets()->create()',
    ],
    'createTicketFromData' => [
        fn (Zendesk $zendesk) => $zendesk->createTicketFromData(new TicketData('Subject', 'Body', Priority::Low)),
        fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Subject', 'Body', Priority::Low)),
        'createTicketFromData', 'tickets()->create()',
    ],
    'findTicket' => [
        fn (Zendesk $zendesk) => $zendesk->findTicket(42, ['include' => ['users']]),
        fn (Zendesk $zendesk) => $zendesk->tickets()->find(42, ['include' => ['users']]),
        'findTicket', 'tickets()->find()',
    ],
    'listTickets' => [
        fn (Zendesk $zendesk) => $zendesk->listTickets(['page[size]' => 25]),
        fn (Zendesk $zendesk) => $zendesk->tickets()->list(['page[size]' => 25]),
        'listTickets', 'tickets()->list()',
    ],
    'updateTicket' => [
        fn (Zendesk $zendesk) => $zendesk->updateTicket(42, ['status' => 'solved']),
        fn (Zendesk $zendesk) => $zendesk->tickets()->update(42, ['status' => 'solved']),
        'updateTicket', 'tickets()->update()',
    ],
    'deleteTicket' => [
        fn (Zendesk $zendesk) => $zendesk->deleteTicket(42),
        fn (Zendesk $zendesk) => $zendesk->tickets()->delete(42),
        'deleteTicket', 'tickets()->delete()',
    ],
    'createAnonymousRequest' => [
        fn (Zendesk $zendesk) => $zendesk->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body', Priority::Urgent, ['tok'], 'de-AT', [['id' => 1, 'value' => 'x']], 7, 'problem', ['tags' => ['a']]),
        fn (Zendesk $zendesk) => $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com', 'de-AT'), 'support@example.com', 'Help', 'Body', Priority::Urgent, ['tok'], [['id' => 1, 'value' => 'x']], 7, 'problem', ['tags' => ['a']])),
        'createAnonymousRequest', 'requests()->createAnonymous()',
    ],
    'createAnonymousRequest with a null recipient' => [
        fn (Zendesk $zendesk) => $zendesk->createAnonymousRequest('John', 'Doe', 'john@example.com', null, 'Help', 'Body'),
        fn (Zendesk $zendesk) => $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body')),
        'createAnonymousRequest', 'requests()->createAnonymous()',
    ],
    'createAnonymousRequestFromData' => [
        fn (Zendesk $zendesk) => $zendesk->createAnonymousRequestFromData(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body')),
        fn (Zendesk $zendesk) => $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body')),
        'createAnonymousRequestFromData', 'requests()->createAnonymous()',
    ],
    'createOrUpdateUser' => [
        fn (Zendesk $zendesk) => $zendesk->createOrUpdateUser('John', 'Doe', 'john@example.com', UserRole::Agent, '+431234567'),
        fn (Zendesk $zendesk) => $zendesk->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com', '+431234567', UserRole::Agent)),
        'createOrUpdateUser', 'users()->createOrUpdate()',
    ],
    'findUser' => [
        fn (Zendesk $zendesk) => $zendesk->findUser(55),
        fn (Zendesk $zendesk) => $zendesk->users()->find(55),
        'findUser', 'users()->find()',
    ],
    'currentUser' => [
        fn (Zendesk $zendesk) => $zendesk->currentUser(),
        fn (Zendesk $zendesk) => $zendesk->users()->me(),
        'currentUser', 'users()->me()',
    ],
    'uploadAttachment' => [
        fn (Zendesk $zendesk) => $zendesk->uploadAttachment(__FILE__, 'text/plain', 'a b.txt'),
        fn (Zendesk $zendesk) => $zendesk->uploads()->createAnonymous(new AttachmentData(__FILE__, 'text/plain', 'a b.txt')),
        'uploadAttachment', 'uploads()->createAnonymous()',
    ],
    'uploadAnonymousAttachment' => [
        fn (Zendesk $zendesk) => $zendesk->uploadAnonymousAttachment(__FILE__, 'text/plain', 'a b.txt'),
        fn (Zendesk $zendesk) => $zendesk->uploads()->createAnonymous(new AttachmentData(__FILE__, 'text/plain', 'a b.txt')),
        'uploadAnonymousAttachment', 'uploads()->createAnonymous()',
    ],
    'uploadAuthenticatedAttachment' => [
        fn (Zendesk $zendesk) => $zendesk->uploadAuthenticatedAttachment(__FILE__, 'text/plain', 'a b.txt'),
        fn (Zendesk $zendesk) => $zendesk->uploads()->create(new AttachmentData(__FILE__, 'text/plain', 'a b.txt')),
        'uploadAuthenticatedAttachment', 'uploads()->create()',
    ],
]);

/** @return array{string, string, string, array<string, list<string>>} */
function aliasWire(Request $request): array
{
    return [$request->method(), $request->url(), $request->body(), $request->headers()];
}

it('sends the same request and returns the same result as its replacement', function (Closure $alias, Closure $replacement): void {
    $this->fakeZendesk([aliasResponse(), aliasResponse()]);

    $aliasResult = null;
    captureZendeskDeprecations(function () use ($alias, &$aliasResult): void {
        $aliasResult = $alias(zendesk());
    });
    $replacementResult = $replacement(zendesk());

    $requests = $this->zendeskRequests();
    expect($requests)->toHaveCount(2)
        ->and(aliasWire($requests[0]))->toBe(aliasWire($requests[1]))
        ->and($aliasResult)->toEqual($replacementResult);
})->with('aliases');

it('triggers its deprecation once per process', function (Closure $alias, Closure $replacement, string $method, string $replacementName): void {
    $this->fakeZendesk(array_fill(0, 4, aliasResponse()));

    $messages = captureZendeskDeprecations(function () use ($alias): void {
        $alias(zendesk());
        $alias(zendesk());
        // A new scope, as Octane or a queue worker starts one, does not trigger it again.
        app()->forgetScopedInstances();
        ZendeskFacade::clearResolvedInstances();
        $alias(zendesk());
        $alias(ZendeskFacade::getFacadeRoot());
    });

    expect($messages)->toBe(["AlexanderPoellmann\\LaravelZendesk\\Zendesk::{$method}() is deprecated and will be removed in 1.0; use {$replacementName} instead."]);
})->with('aliases');

it('triggers one deprecation for each alias, also when one alias calls another', function (): void {
    $this->fakeZendesk(array_fill(0, 28, aliasResponse()));

    $messages = captureZendeskDeprecations(function (): void {
        for ($round = 1; $round <= 2; $round++) {
            $zendesk = zendesk();
            $zendesk->uploadAnonymousAttachment(__FILE__, 'text/plain', 'a.txt');
            $zendesk->uploadAttachment(__FILE__, 'text/plain', 'a.txt');
            $zendesk->uploadAuthenticatedAttachment(__FILE__, 'text/plain', 'a.txt');
            $zendesk->createTicket('Subject', 'Body');
            $zendesk->createTicketFromData(new TicketData('Subject', 'Body'));
            $zendesk->findTicket(42);
            $zendesk->listTickets();
            $zendesk->updateTicket(42, []);
            $zendesk->deleteTicket(42);
            $zendesk->createAnonymousRequest('John', 'Doe', 'john@example.com', null, 'Help', 'Body');
            $zendesk->createAnonymousRequestFromData(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body'));
            $zendesk->createOrUpdateUser('John', 'Doe', 'john@example.com');
            $zendesk->findUser(55);
            $zendesk->currentUser();
        }
    });

    expect($messages)->toHaveCount(14)
        ->and(array_unique($messages))->toHaveCount(14)
        ->and($messages[0])->toContain('::uploadAnonymousAttachment()')
        ->and($messages[1])->toContain('::uploadAttachment()');
});

it('triggers no deprecation from the resource methods', function (): void {
    $this->fakeZendesk(array_fill(0, 12, aliasResponse()));

    $messages = captureZendeskDeprecations(function (): void {
        $zendesk = zendesk();
        $zendesk->tickets()->create(new TicketData('Subject', 'Body'));
        $zendesk->tickets()->find(42);
        $zendesk->tickets()->list();
        $zendesk->tickets()->update(42, []);
        $zendesk->tickets()->delete(42);
        $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body'));
        $zendesk->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com'));
        $zendesk->users()->find(55);
        $zendesk->users()->me();
        $zendesk->uploads()->create(new AttachmentData(__FILE__, 'text/plain', 'a.txt'));
        $zendesk->uploads()->createAnonymous(new AttachmentData(__FILE__, 'text/plain', 'a.txt'));
        $zendesk->ticket(42)->find();
    });

    expect($messages)->toBe([]);
});

it('does not fail the suite when the deprecation is not captured', function (): void {
    $this->fakeZendesk([aliasResponse()]);

    expect(zendesk()->findTicket(42)->id)->toBe(42);
});

it('rejects an ID below 1 without sending a request', function (Closure $operation, string $message): void {
    $this->fakeZendesk([]);

    captureZendeskDeprecations(function () use ($operation, $message): void {
        expect($operation)->toThrow(InvalidArgumentException::class, $message);
    });
    Http::assertNothingSent();
})->with([
    'findTicket 0' => [fn () => zendesk()->findTicket(0), 'A Zendesk ticket ID must be positive, [0] given.'],
    'findTicket -1' => [fn () => zendesk()->findTicket(-1), 'A Zendesk ticket ID must be positive, [-1] given.'],
    'updateTicket 0' => [fn () => zendesk()->updateTicket(0, ['status' => 'solved']), 'A Zendesk ticket ID must be positive, [0] given.'],
    'updateTicket -1' => [fn () => zendesk()->updateTicket(-1, ['status' => 'solved']), 'A Zendesk ticket ID must be positive, [-1] given.'],
    'deleteTicket 0' => [fn () => zendesk()->deleteTicket(0), 'A Zendesk ticket ID must be positive, [0] given.'],
    'deleteTicket -1' => [fn () => zendesk()->deleteTicket(-1), 'A Zendesk ticket ID must be positive, [-1] given.'],
    'findUser 0' => [fn () => zendesk()->findUser(0), 'A Zendesk user ID must be positive, [0] given.'],
    'findUser -1' => [fn () => zendesk()->findUser(-1), 'A Zendesk user ID must be positive, [-1] given.'],
]);

it('keeps accepting the deprecated enum names', function (): void {
    $this->fakeZendesk([aliasResponse(), aliasResponse()]);

    captureZendeskDeprecations(function (): void {
        zendesk()->createTicket('Subject', 'Body', Priorities::Urgent);
        zendesk()->createOrUpdateUser('John', 'Doe', 'john@example.com', UserRoles::Admin);
    });

    [$ticket, $user] = $this->zendeskRequests();
    expect($ticket['ticket']['priority'])->toBe('urgent')
        ->and($user['user']['role'])->toBe('admin');
});
