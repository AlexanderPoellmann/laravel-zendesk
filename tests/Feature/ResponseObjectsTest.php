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

it('leaves raw() empty for an object not built from an array', function (): void {
    expect((new TicketResponse(id: 1))->raw())->toBe([]);
});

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
