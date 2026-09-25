<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;

it('creates tickets with authenticated credentials and valid attachment placement', function (bool $fromData): void {
    $this->fakeZendesk([['ticket' => ['id' => 123, 'subject' => 'Subject', 'status' => 'open']]]);

    $arguments = [
        'subject' => 'Subject',
        'body' => 'Body',
        'priority' => Priorities::High,
        'uploads' => ['token'],
        'additionalAttributes' => ['tags' => ['website']],
    ];
    $response = $fromData
        ? zendesk()->createTicketFromData(new TicketData(...$arguments))
        : zendesk()->createTicket(...$arguments);

    expect($response->id)->toBe(123)
        ->and($response->subject)->toBe('Subject')
        ->and($response->status)->toBe('open');
    $this->assertZendeskRequest('POST', 'tickets.json', payload: [
        'ticket' => [
            'tags' => ['website'],
            'subject' => 'Subject',
            'comment' => ['body' => 'Body', 'uploads' => ['token']],
            'priority' => 'high',
        ],
    ]);
})->with(['convenience method' => false, 'data object' => true]);

it('preserves private comment attributes when creating a ticket', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 123]]]);

    zendesk()->createTicket('Subject', 'Body', uploads: ['token'], additionalAttributes: [
        'comment' => ['public' => false, 'author_id' => 42, 'body' => 'Overridden', 'uploads' => ['overridden']],
    ]);

    $this->assertZendeskRequest('POST', 'tickets.json', payload: ['ticket' => [
        'comment' => ['public' => false, 'author_id' => 42, 'body' => 'Body', 'uploads' => ['token']],
        'subject' => 'Subject',
        'priority' => 'normal',
    ]]);
});
