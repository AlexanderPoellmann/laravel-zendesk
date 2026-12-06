<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;

it('creates tickets with authenticated credentials and valid attachment placement', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 123, 'subject' => 'Subject', 'status' => 'open']]]);

    $response = zendesk()->tickets()->create(new TicketData(
        subject: 'Subject',
        body: 'Body',
        priority: Priority::High,
        uploads: ['token'],
        additionalAttributes: ['tags' => ['website']],
    ));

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
});

it('preserves private comment attributes when creating a ticket', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 123]]]);

    zendesk()->tickets()->create(new TicketData('Subject', 'Body', uploads: ['token'], additionalAttributes: [
        'comment' => ['public' => false, 'author_id' => 42, 'body' => 'Overridden', 'uploads' => ['overridden']],
    ]));

    $this->assertZendeskRequest('POST', 'tickets.json', payload: ['ticket' => [
        'comment' => ['public' => false, 'author_id' => 42, 'body' => 'Body', 'uploads' => ['token']],
        'subject' => 'Subject',
    ]]);
});

it('sends no priority unless one is given', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 123]]]);

    zendesk()->tickets()->create(new TicketData('Subject', 'Body'));

    $this->assertZendeskRequest('POST', 'tickets.json', payload: ['ticket' => [
        'subject' => 'Subject',
        'comment' => ['body' => 'Body'],
    ]]);
});

it('sends the priority it is given', function (Priority $priority): void {
    $this->fakeZendesk([['ticket' => ['id' => 123]]]);

    zendesk()->tickets()->create(new TicketData('Subject', 'Body', $priority));

    $this->assertZendeskRequest('POST', 'tickets.json', payload: ['ticket' => [
        'subject' => 'Subject',
        'comment' => ['body' => 'Body'],
        'priority' => $priority->value,
    ]]);
})->with(Priority::cases());

it('sends a priority from the additional attributes when none is given', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 123]], ['ticket' => ['id' => 124]]]);

    zendesk()->tickets()->create(new TicketData('Subject', 'Body', additionalAttributes: ['priority' => 'urgent']));
    zendesk()->tickets()->create(new TicketData('Subject', 'Body', Priority::Low, additionalAttributes: ['priority' => 'urgent']));

    [$withoutPriority, $withPriority] = $this->zendeskRequests();
    expect($withoutPriority['ticket']['priority'])->toBe('urgent')
        ->and($withPriority['ticket']['priority'])->toBe('low');
});
