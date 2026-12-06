<?php

use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketRequesterData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Section 1 and 2 of round 5: the requester of a new ticket and the named ticket fields.
 * https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#creating-a-ticket-with-a-new-requester
 * https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#json-format
 */

it('sends the requester of a new ticket', function (TicketRequesterData $requester, array $expected): void {
    expect($requester->toPayload())->toBe($expected)
        ->and((new TicketData('Subject', 'Body', requester: $requester))->toPayload()['requester'])->toBe($expected);
})->with([
    'only an email address, without a name key' => [new TicketRequesterData('john@example.com'), ['email' => 'john@example.com']],
    'first and last name as "Last, First"' => [new TicketRequesterData('john@example.com', 'John', 'Doe'), ['name' => 'Doe, John', 'email' => 'john@example.com']],
    'only a first name' => [new TicketRequesterData('john@example.com', firstName: ' John '), ['name' => 'John', 'email' => 'john@example.com']],
    'a full name, as given' => [new TicketRequesterData('john@example.com', 'Jane', 'Roe', name: ' Doe, John Q. '), ['name' => 'Doe, John Q.', 'email' => 'john@example.com']],
    'blank name parts' => [new TicketRequesterData('john@example.com', ' ', "\t", name: '  '), ['email' => 'john@example.com']],
    'a locale ID' => [new TicketRequesterData('john@example.com', 'John', 'Doe', localeId: 8), ['name' => 'Doe, John', 'email' => 'john@example.com', 'locale_id' => 8]],
]);

it('does not throw for a requester without a name, unlike UserData', function (): void {
    expect(fn () => new TicketRequesterData('john@example.com'))->not->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new TicketRequesterData('john@example.com'))->fullName())
        ->toThrow(InvalidArgumentException::class, 'A Zendesk user needs a name');
});

it('rejects an invalid requester', function (Closure $build, string $message): void {
    expect($build)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty email' => [fn () => new TicketRequesterData(''), 'A Zendesk user needs an email address, an empty [email] given.'],
    'blank email' => [fn () => new TicketRequesterData("  \t", 'John', 'Doe'), 'A Zendesk user needs an email address, an empty [email] given.'],
    'locale ID 0' => [fn () => new TicketRequesterData('john@example.com', localeId: 0), 'A Zendesk locale ID must be positive, [0] given.'],
]);

it('sends the requester ID', function (): void {
    expect((new TicketData('Subject', 'Body', requesterId: 55))->toPayload())->toBe([
        'subject' => 'Subject',
        'comment' => ['body' => 'Body'],
        'requester_id' => 55,
    ]);
});

it('rejects a requester together with a requester ID without sending a request', function (): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', requester: new TicketRequesterData('john@example.com'), requesterId: 55)))
        ->toThrow(InvalidArgumentException::class, 'A Zendesk ticket takes either a [requester] or a [requesterId], not both.');
    Http::assertNothingSent();
});

it('creates a contact form ticket with its requester in one request, without a users call', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42, 'requester_id' => 77]]]);

    $ticket = zendesk()->tickets()->create(new TicketData(
        subject: 'Contact form',
        body: 'My printer is on fire.',
        requester: new TicketRequesterData('john@example.com', 'John', 'Doe', localeId: 8),
    ));

    expect($ticket->id)->toBe(42);
    $request = $this->assertZendeskRequest('POST', 'tickets.json', payload: ['ticket' => [
        'subject' => 'Contact form',
        'comment' => ['body' => 'My printer is on fire.'],
        'requester' => ['name' => 'Doe, John', 'email' => 'john@example.com', 'locale_id' => 8],
    ]]);
    expect($request->body())->toBe('{"ticket":{"subject":"Contact form","comment":{"body":"My printer is on fire."},"requester":{"name":"Doe, John","email":"john@example.com","locale_id":8}}}');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/users'));
});

it('sends a ticket with a requester and every named field', function (): void {
    $this->fakeZendesk([['ticket' => ['id' => 42]]]);

    zendesk()->tickets()->create(new TicketData(
        subject: 'Order 1001',
        body: 'Where is my parcel?',
        priority: Priority::High,
        uploads: ['upload-token'],
        requester: new TicketRequesterData('john@example.com', 'John', 'Doe'),
        tags: ['web', 'order'],
        customFields: [['id' => 360001, 'value' => '1001']],
        externalId: 'order-1001',
        ticketFormId: 11,
        brandId: 12,
        groupId: 13,
        assigneeId: 14,
        type: 'question',
    ));

    expect($this->zendeskRequests()[0]->body())->toBe(
        '{"ticket":{"subject":"Order 1001","comment":{"body":"Where is my parcel?","uploads":["upload-token"]},"priority":"high",'
        .'"requester":{"name":"Doe, John","email":"john@example.com"},"tags":["web","order"],"custom_fields":[{"id":360001,"value":"1001"}],'
        .'"external_id":"order-1001","ticket_form_id":11,"brand_id":12,"group_id":13,"assignee_id":14,"type":"question"}}'
    );
});

dataset('named ticket fields', [
    'requesterId' => ['requesterId', 55, 'requester_id', 55],
    'requester' => ['requester', new TicketRequesterData('john@example.com'), 'requester', ['email' => 'john@example.com']],
    'tags' => ['tags', ['web', 'vip'], 'tags', ['web', 'vip']],
    'customFields' => ['customFields', [['id' => 1, 'value' => 'x'], ['id' => 2, 'value' => true]], 'custom_fields', [['id' => 1, 'value' => 'x'], ['id' => 2, 'value' => true]]],
    'externalId' => ['externalId', 'order-1001', 'external_id', 'order-1001'],
    'ticketFormId' => ['ticketFormId', 11, 'ticket_form_id', 11],
    'brandId' => ['brandId', 12, 'brand_id', 12],
    'groupId' => ['groupId', 13, 'group_id', 13],
    'assigneeId' => ['assigneeId', 14, 'assignee_id', 14],
    'type' => ['type', 'incident', 'type', 'incident'],
]);

it('sends each named field under its Zendesk key', function (string $parameter, mixed $value, string $key, mixed $sent): void {
    $payload = (new TicketData('Subject', 'Body', ...[$parameter => $value]))->toPayload();

    expect($payload)->toBe(['subject' => 'Subject', 'comment' => ['body' => 'Body'], $key => $sent]);
})->with('named ticket fields');

it('lets a named field that is set win over additionalAttributes', function (string $parameter, mixed $value, string $key, mixed $sent): void {
    $payload = (new TicketData('Subject', 'Body', ...['additionalAttributes' => [$key => 'from-attributes'], $parameter => $value]))->toPayload();

    expect($payload[$key])->toBe($sent);
})->with('named ticket fields');

it('lets additionalAttributes through for a named field that is not set', function (string $parameter, mixed $value, string $key): void {
    $payload = (new TicketData('Subject', 'Body', additionalAttributes: [$key => 'from-attributes']))->toPayload();

    expect($payload[$key])->toBe('from-attributes');
})->with('named ticket fields');

it('leaves out named fields that are null or empty', function (): void {
    $data = new TicketData('Subject', 'Body', tags: [], customFields: [], externalId: '', type: '');

    expect($data->toPayload())->toBe(['subject' => 'Subject', 'comment' => ['body' => 'Body']])
        ->and((new TicketData('Subject', 'Body'))->toPayload())->toBe(['subject' => 'Subject', 'comment' => ['body' => 'Body']]);
});

it('keeps positional arguments where they were', function (): void {
    $data = new TicketData('Subject', 'Body', Priority::Low, ['tok'], ['tags' => ['a']]);

    expect($data->priority)->toBe(Priority::Low)
        ->and($data->uploads)->toBe(['tok'])
        ->and($data->additionalAttributes)->toBe(['tags' => ['a']])
        ->and($data->toPayload())->toBe(['tags' => ['a'], 'subject' => 'Subject', 'comment' => ['body' => 'Body', 'uploads' => ['tok']], 'priority' => 'low']);
});

it('rejects invalid named fields without sending a request', function (array $arguments, string $message): void {
    $this->fakeZendesk([]);

    expect(fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', ...$arguments)))
        ->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    'requesterId 0' => [['requesterId' => 0], 'The Zendesk ticket field [requesterId] must be a positive ID, [0] given.'],
    'ticketFormId 0' => [['ticketFormId' => 0], 'The Zendesk ticket field [ticketFormId] must be a positive ID, [0] given.'],
    'brandId -1' => [['brandId' => -1], 'The Zendesk ticket field [brandId] must be a positive ID, [-1] given.'],
    'groupId 0' => [['groupId' => 0], 'The Zendesk ticket field [groupId] must be a positive ID, [0] given.'],
    'assigneeId 0' => [['assigneeId' => 0], 'The Zendesk ticket field [assigneeId] must be a positive ID, [0] given.'],
    'tags with keys' => [['tags' => ['a' => 'web']], 'The Zendesk ticket [tags] must be a list of strings.'],
    'an empty tag' => [['tags' => ['web', ' ']], 'Every Zendesk ticket tag must be a non-empty string.'],
    'a tag that is not a string' => [['tags' => [7]], 'Every Zendesk ticket tag must be a non-empty string.'],
]);
