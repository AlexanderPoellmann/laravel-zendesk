<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;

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
        priority: Priorities::Urgent,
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
        'priority' => 'normal',
    ])->not->toHaveKey('uploads');
});

it('omits the user role unless one is given', function (): void {
    expect((new UserData('John', 'Doe', 'john@example.com'))->toPayload())->toBe([
        'name' => 'Doe, John',
        'email' => 'john@example.com',
    ])->and((new UserData('John', 'Doe', 'john@example.com', role: UserRoles::EndUser))->toPayload())->toBe([
        'name' => 'Doe, John',
        'email' => 'john@example.com',
        'role' => 'end-user',
    ]);
});
