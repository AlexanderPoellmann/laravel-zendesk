<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk;

it('preserves additional comment attributes on anonymous requests', function (): void {
    $this->fakeZendesk([['request' => ['id' => 99]]]);

    zendesk()->createAnonymousRequestFromData(new AnonymousRequestData(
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

    $response = Zendesk::createAnonymousRequest(
        firstName: 'John',
        lastName: 'Doe',
        email: 'john@example.com',
        recipientEmailAddress: 'support@example.com',
        subject: 'Help',
        body: 'Body',
        uploads: ['token'],
        locale: 'de-AT',
    );

    expect($response->id)->toBe(99)->and($response->status)->toBe('new');
    $this->assertZendeskRequest('POST', 'requests.json', authenticated: false, payload: [
        'request' => [
            'requester' => ['name' => 'Doe, John', 'email' => 'john@example.com', 'locale' => 'de-AT'],
            'subject' => 'Help',
            'comment' => ['body' => 'Body', 'uploads' => ['token']],
            'priority' => 'normal',
            'recipient' => 'support@example.com',
        ],
    ]);
});

it('accepts an anonymous request data object with optional fields omitted', function (): void {
    $this->fakeZendesk([['request' => ['id' => 99]]]);

    $response = zendesk()->createAnonymousRequestFromData(new AnonymousRequestData(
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
            'priority' => 'normal',
        ],
    ]);
});

it('reports a response without a request object with its body', function (): void {
    // Zendesk does not document the response for a request it suspends; it may lack "request".
    $this->fakeZendesk([['suspended_ticket' => ['id' => 7]]]);

    $exception = $this->thrownBy(fn () => zendesk()->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body'));

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->operation())->toBe('create anonymous request')
        ->and($exception->getMessage())->toContain('without [request]')
        ->and($exception->responseBody())->toBe('{"suspended_ticket":{"id":7}}');
});
