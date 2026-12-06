<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentResponse;
use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Data\RequestResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Data\UploadResponse;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\NestedResponse;
use Illuminate\Validation\ValidationException;

it('keeps the payload of every operation as raw()', function (Closure $operation, array $payload, string $key): void {
    $this->fakeZendesk([[$key => $payload, 'unrelated' => true]]);

    $data = $operation();

    expect($data->raw())->toBe($payload)
        ->and($data->toArray())->not->toHaveKey('raw')
        ->and(json_decode($data->toJson(), true))->not->toHaveKey('raw')
        ->and($data->toJson())->not->toContain('custom_field_zendesk_added');
})->with([
    'ticket' => [fn () => zendesk()->tickets()->find(42), ['id' => 42, 'custom_field_zendesk_added' => 'x'], 'ticket'],
    'request' => [fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), 'support@example.com', 'Help', 'Body')), ['id' => 7, 'custom_field_zendesk_added' => 'x'], 'request'],
    'user' => [fn () => zendesk()->users()->find(55), ['id' => 55, 'custom_field_zendesk_added' => 'x'], 'user'],
    'upload' => [fn () => zendesk()->uploads()->createAnonymous(new AttachmentData(__FILE__, 'text/plain', 'test.php')), ['token' => 't', 'expires_at' => 'e', 'attachments' => [], 'custom_field_zendesk_added' => 'x'], 'upload'],
]);

it('keeps the whole list response as raw() and each ticket as its own', function (): void {
    $payload = ['tickets' => [['id' => 1, 'extra' => 'a'], ['id' => 2]], 'next_page' => null, 'count' => 2, 'end_of_stream' => true];
    $this->fakeZendesk([$payload]);

    $list = zendesk()->tickets()->list();

    expect($list->raw())->toBe($payload)
        ->and($list->tickets[0]->raw())->toBe(['id' => 1, 'extra' => 'a'])
        ->and($list->toArray())->not->toHaveKey('raw')
        ->and(TicketListResponse::fromApi($payload)->raw())->toBe($payload);
});

it('keeps an array passed to from() as raw() for every response class', function (string $class, array $payload): void {
    $data = $class::from($payload);

    expect($data->raw())->toBe($payload)
        ->and(array_key_exists('raw', $data->toArray()))->toBeFalse();
})->with([
    'attachment' => [AttachmentResponse::class, ['id' => 1, 'file_name' => 'a.png', 'content_type' => 'image/png', 'url' => 'u', 'content_url' => 'c', 'size' => 3]],
    'comment' => [CommentResponse::class, ['id' => 1, 'body' => 'Hi', 'extra' => true]],
    'request' => [RequestResponse::class, ['id' => 1, 'extra' => true]],
    'ticket' => [TicketResponse::class, ['id' => 1, 'extra' => true]],
    'upload' => [UploadResponse::class, ['token' => 't', 'expires_at' => 'e', 'attachments' => []]],
    'user' => [UserResponse::class, ['id' => 1, 'extra' => true]],
]);

it('keeps raw() for every item of collect()', function (): void {
    $rows = [['id' => 1, 'extra' => 'a'], ['id' => 2, 'extra' => 'b']];

    $tickets = TicketResponse::collect($rows);
    $collection = TicketResponse::collect(collect($rows));

    expect(array_map(fn (TicketResponse $ticket): array => $ticket->raw(), $tickets))->toBe($rows)
        ->and($collection->map(fn (TicketResponse $ticket): array => $ticket->raw())->all())->toBe($rows);
});

it('keeps raw() through factory()->from() and validateAndCreate()', function (): void {
    $payload = ['id' => 1, 'extra' => true];

    expect(TicketResponse::factory()->from($payload)->raw())->toBe($payload)
        ->and(TicketResponse::factory()->withoutOptionalValues()->from($payload)->raw())->toBe($payload)
        ->and(TicketResponse::validateAndCreate($payload)->raw())->toBe($payload);
});

it('still validates through the class pipeline', function (): void {
    expect(fn () => TicketResponse::validateAndCreate(['subject' => 'no id']))
        ->toThrow(ValidationException::class);
});

it('keeps raw() for nested data objects and collections', function (): void {
    $ticket = ['id' => 1, 'extra' => 'a'];
    $attachment = ['id' => 9, 'file_name' => 'a.png', 'content_type' => 'image/png', 'url' => 'u', 'content_url' => 'c', 'size' => 3];
    $payload = ['ticket' => $ticket, 'attachments' => [$attachment], 'extra' => true];

    $data = NestedResponse::from($payload);

    expect($data->raw())->toBe($payload)
        ->and($data->ticket->raw())->toBe($ticket)
        ->and($data->attachments[0])->toBeInstanceOf(AttachmentResponse::class)
        ->and($data->attachments[0]->raw())->toBe($attachment)
        ->and($data->toArray())->toBe([
            'ticket' => TicketResponse::from($ticket)->toArray(),
            'attachments' => [AttachmentResponse::from($attachment)->toArray()],
        ]);
});

it('keeps the attachments of an upload as the arrays Zendesk sent', function (): void {
    $attachment = ['id' => 9, 'file_name' => 'a.png', 'content_type' => 'image/png', 'url' => 'u', 'content_url' => 'c'];
    $upload = UploadResponse::from(['token' => 't', 'expires_at' => 'e', 'attachments' => [$attachment]]);

    expect($upload->attachments)->toBe([$attachment]);
});

it('keeps the list payload as raw() when a ticket list is built with from()', function (): void {
    $payload = ['tickets' => [['id' => 1, 'extra' => 'a']], 'count' => 1];

    $list = TicketListResponse::from($payload);

    expect($list->raw())->toBe($payload)
        ->and($list->tickets[0]->raw())->toBe(['id' => 1, 'extra' => 'a']);
});

it('leaves raw() empty where magical creation does not run', function (Closure $build): void {
    expect($build()->raw())->toBe([]);
})->with([
    'new' => [fn () => new TicketResponse(id: 1)],
    'withoutMagicalCreation()' => [fn () => TicketResponse::factory()->withoutMagicalCreation()->from(['id' => 1])],
    'ignoreMagicalMethod()' => [fn () => TicketResponse::factory()->ignoreMagicalMethod('fromArray')->from(['id' => 1])],
    'several payloads' => [fn () => TicketResponse::from(['id' => 1], ['subject' => 'Help'])],
    'a collection payload' => [fn () => TicketResponse::from(collect(['id' => 1]))],
]);

it('does not invent values Zendesk did not send', function (): void {
    $user = UserResponse::from(['id' => 55]);
    $request = RequestResponse::from(['id' => 7]);

    expect($user->role)->toBeNull()
        ->and($user->verified)->toBeNull()
        ->and($user->active)->toBeNull()
        ->and($user->suspended)->toBeNull()
        ->and($user->restricted_agent)->toBeNull()
        ->and($request->is_public)->toBeNull()
        ->and($user->toArray())->toMatchArray(['role' => null, 'verified' => null, 'active' => null, 'suspended' => null, 'restricted_agent' => null]);
});

it('keeps the values Zendesk sent', function (): void {
    $user = UserResponse::from(['id' => 55, 'role' => 'agent', 'verified' => false, 'active' => true, 'suspended' => false, 'restricted_agent' => false]);

    expect($user->role)->toBe('agent')
        ->and($user->verified)->toBeFalse()
        ->and($user->active)->toBeTrue()
        ->and($user->suspended)->toBeFalse()
        ->and($user->restricted_agent)->toBeFalse()
        ->and(RequestResponse::from(['id' => 7, 'is_public' => true])->is_public)->toBeTrue();
});
