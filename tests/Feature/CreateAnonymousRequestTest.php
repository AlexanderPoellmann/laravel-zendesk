<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk;
use Illuminate\Support\Facades\Http;

it('preserves additional comment attributes on anonymous requests', function (): void {
    $this->fakeZendesk([['request' => ['id' => 99]]]);

    zendesk()->requests()->createAnonymous(new AnonymousRequestData(
        requester: new AnonymousRequesterData('John', 'Doe', 'john@example.com'),
        recipientEmailAddress: null,
        subject: 'Help',
        body: 'Body',
        additionalAttributes: ['comment' => ['uploads' => ['token']]],
    ));

    $request = $this->assertZendeskRequest('POST', 'requests.json', authenticated: false);
    $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

    expect($payload['request']['comment'])->toBe(['uploads' => ['token'], 'body' => 'Body']);
});

it('creates an anonymous request without credentials', function (): void {
    config()->set('laravel-zendesk.username', null);
    config()->set('laravel-zendesk.token', null);
    $this->fakeZendesk([['request' => ['id' => 99, 'status' => 'new']]]);

    $response = Zendesk::requests()->createAnonymous(new AnonymousRequestData(
        requester: new AnonymousRequesterData(firstName: 'John', lastName: 'Doe', email: 'john@example.com', locale: 'de-AT'),
        recipientEmailAddress: 'support@example.com',
        subject: 'Help',
        body: 'Body',
        uploads: ['token'],
    ));

    expect($response->id)->toBe(99)->and($response->status)->toBe('new');
    $this->assertZendeskRequest('POST', 'requests.json', authenticated: false, payload: [
        'request' => [
            'requester' => ['name' => 'Doe, John', 'email' => 'john@example.com', 'locale' => 'de-AT'],
            'subject' => 'Help',
            'comment' => ['body' => 'Body', 'uploads' => ['token']],
            'recipient' => 'support@example.com',
        ],
    ]);
});

it('accepts an anonymous request data object with optional fields omitted', function (): void {
    $this->fakeZendesk([['request' => ['id' => 99]]]);

    $response = zendesk()->requests()->createAnonymous(new AnonymousRequestData(
        requester: new AnonymousRequesterData('John', 'Doe', 'john@example.com'),
        recipientEmailAddress: null,
        subject: 'Help',
        body: 'Body',
    ));

    expect($response->id)->toBe(99);
    $this->assertZendeskRequest('POST', 'requests.json', authenticated: false, payload: [
        'request' => [
            'requester' => ['name' => 'Doe, John', 'email' => 'john@example.com'],
            'subject' => 'Help',
            'comment' => ['body' => 'Body'],
        ],
    ]);
});

it('sends the priority it is given', function (Priority $priority): void {
    $this->fakeZendesk([['request' => ['id' => 99]]]);

    zendesk()->requests()->createAnonymous(new AnonymousRequestData(
        new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body', $priority,
    ));

    $this->assertZendeskRequest('POST', 'requests.json', authenticated: false, payload: [
        'request' => [
            'requester' => ['name' => 'Doe, John', 'email' => 'john@example.com'],
            'subject' => 'Help',
            'comment' => ['body' => 'Body'],
            'priority' => $priority->value,
        ],
    ]);
})->with(Priority::cases());

it('sends a requester full name as given', function (): void {
    $this->fakeZendesk([['request' => ['id' => 99]]]);

    zendesk()->requests()->createAnonymous(new AnonymousRequestData(
        new AnonymousRequesterData(email: 'john@example.com', name: 'John Doe'), 'support@example.com', 'Help', 'Body',
    ));

    $this->assertZendeskRequest('POST', 'requests.json', authenticated: false, payload: [
        'request' => [
            'requester' => ['name' => 'John Doe', 'email' => 'john@example.com'],
            'subject' => 'Help',
            'comment' => ['body' => 'Body'],
            'recipient' => 'support@example.com',
        ],
    ]);
});

it('reports a response without a request object with its body', function (): void {
    // Zendesk does not document the response for a request it suspends; it may lack "request".
    $this->fakeZendesk([['suspended_ticket' => ['id' => 7]]]);

    $exception = $this->thrownBy(fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(
        new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body',
    )));

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->operation())->toBe('create anonymous request')
        ->and($exception->getMessage())->toContain('without [request]')
        ->and($exception->responseBody())->toBe('{"suspended_ticket":{"id":7}}');
});

it('rejects a ticket form ID below 1', function (int $id): void {
    expect(fn () => new AnonymousRequestData(
        new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body', ticketFormId: $id,
    ))->toThrow(InvalidArgumentException::class, "The Zendesk request field [ticketFormId] must be a positive ID, [{$id}] given.");
})->with([0, -1]);

it('rejects a ticket form ID below 1 in the deprecated createAnonymousRequest()', function (): void {
    Http::fake();

    $exception = $this->thrownBy(fn () => captureZendeskDeprecations(
        fn () => zendesk()->createAnonymousRequest('John', 'Doe', 'john@example.com', null, 'Help', 'Body', ticketFormId: 0),
    ));

    expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($exception->getMessage())->toBe('The Zendesk request field [ticketFormId] must be a positive ID, [0] given.');
    Http::assertNothingSent();
});

it('sends a positive ticket form ID', function (): void {
    expect((new AnonymousRequestData(
        new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body', ticketFormId: 1,
    ))->toPayload()['ticket_form_id'])->toBe(1);
});
