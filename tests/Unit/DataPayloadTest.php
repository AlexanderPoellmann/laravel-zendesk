<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;

it('builds an anonymous request payload supported by the requests api', function (): void {
    $data = new AnonymousRequestData(
        requester: new AnonymousRequesterData(
            firstName: 'John',
            lastName: 'Doe',
            email: 'john@example.com',
            locale: 'de-AT',
        ),
        recipientEmailAddress: 'support@example.com',
        subject: 'Help',
        body: 'My printer is on fire.',
        priority: Priority::Urgent,
        uploads: ['upload-token'],
        customFields: [['id' => 123, 'value' => 'website']],
        ticketFormId: 456,
        type: 'problem',
    );

    expect($data->toPayload())->toBe([
        'requester' => [
            'name' => 'Doe, John',
            'email' => 'john@example.com',
            'locale' => 'de-AT',
        ],
        'subject' => 'Help',
        'comment' => [
            'body' => 'My printer is on fire.',
            'uploads' => ['upload-token'],
        ],
        'priority' => 'urgent',
        'recipient' => 'support@example.com',
        'custom_fields' => [['id' => 123, 'value' => 'website']],
        'ticket_form_id' => 456,
        'type' => 'problem',
    ]);
});

it('nests ticket upload tokens under the comment', function (): void {
    $data = new TicketData(
        subject: 'Subject',
        body: 'Body',
        uploads: ['upload-token'],
        additionalAttributes: ['tags' => ['website']],
    );

    expect($data->toPayload())->toBe([
        'tags' => ['website'],
        'subject' => 'Subject',
        'comment' => [
            'body' => 'Body',
            'uploads' => ['upload-token'],
        ],
    ])->not->toHaveKey('uploads');
});

it('omits the user role unless one is given', function (): void {
    expect((new UserData('John', 'Doe', 'john@example.com'))->toPayload())->toBe([
        'name' => 'Doe, John',
        'email' => 'john@example.com',
    ])->and((new UserData('John', 'Doe', 'john@example.com', role: UserRole::EndUser))->toPayload())->toBe([
        'name' => 'Doe, John',
        'email' => 'john@example.com',
        'role' => 'end-user',
    ]);
});

it('leaves out a priority that is not given', function (): void {
    $request = new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body');
    $ticket = new TicketData('Subject', 'Body');

    expect($request->priority)->toBeNull()
        ->and($request->toPayload())->not->toHaveKey('priority')
        ->and($ticket->priority)->toBeNull()
        ->and($ticket->toPayload())->not->toHaveKey('priority')
        ->and((new TicketData('Subject', 'Body', Priority::Normal))->toPayload()['priority'])->toBe('normal')
        ->and((new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body', Priority::Low))->toPayload()['priority'])->toBe('low');
});

it('leaves out a recipient that is null or empty', function (?string $recipient): void {
    $data = new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), $recipient, 'Help', 'Body');

    expect($data->toPayload())->not->toHaveKey('recipient');
})->with([null, '']);

it('leaves out a type that is null or empty, so a type in additionalAttributes is sent as given', function (?string $type): void {
    $requester = new AnonymousRequesterData('John', 'Doe', 'john@example.com');

    expect((new AnonymousRequestData($requester, null, 'Help', 'Body', type: $type))->toPayload())->not->toHaveKey('type')
        ->and((new AnonymousRequestData($requester, null, 'Help', 'Body', type: $type, additionalAttributes: ['type' => 'incident']))->toPayload()['type'])->toBe('incident')
        ->and((new AnonymousRequestData($requester, null, 'Help', 'Body', type: 'task', additionalAttributes: ['type' => 'incident']))->toPayload()['type'])->toBe('task');
})->with([null, '']);
