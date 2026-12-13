<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * A JSON body is checked before the request is built and the credentials are attached. The array
 * itself is still what Laravel sends. The bytes on the wire are covered by WireFormatTest.
 */

/** "Müller" in ISO-8859-1: not valid UTF-8. */
const LATIN1_TEXT = "M\xFCller";

it('refuses a JSON body that cannot be encoded before anything is sent', function (Closure $call, string $operation, string $reason): void {
    Http::fake();

    $exception = $this->thrownBy($call);

    expect($exception::class)->toBe(InvalidArgumentException::class)
        ->and($exception->getMessage())->toBe("The JSON body of the Zendesk operation [{$operation}] cannot be encoded: {$reason}.")
        ->and($exception->getPrevious())->toBeInstanceOf(JsonException::class);
    Http::assertNothingSent();
})->with([
    'NAN in a custom field' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', customFields: [['id' => 1, 'value' => NAN]])),
        'create ticket',
        'Inf and NaN cannot be JSON encoded',
    ],
    'invalid UTF-8 in a ticket' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', LATIN1_TEXT)),
        'create ticket',
        'Malformed UTF-8 characters, possibly incorrectly encoded',
    ],
    'invalid UTF-8 in an update' => [
        fn () => zendesk()->tickets()->update(42, ['subject' => LATIN1_TEXT]),
        'update ticket',
        'Malformed UTF-8 characters, possibly incorrectly encoded',
    ],
    'invalid UTF-8 in a comment' => [
        fn () => zendesk()->tickets()->addComment(42, new CommentData(LATIN1_TEXT)),
        'add ticket comment',
        'Malformed UTF-8 characters, possibly incorrectly encoded',
    ],
    'invalid UTF-8 in a user' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData(name: LATIN1_TEXT, email: 'jane@example.com')),
        'create or update user',
        'Malformed UTF-8 characters, possibly incorrectly encoded',
    ],
    'invalid UTF-8 in an anonymous request' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('Jane', 'Doe', 'jane@example.com'), null, 'Subject', LATIN1_TEXT)),
        'create anonymous request',
        'Malformed UTF-8 characters, possibly incorrectly encoded',
    ],
]);

it('shows Http::fake() callbacks the data as it was given', function (Closure $call, string $key, array $expected): void {
    $seen = [];
    Http::fake(function (Request $request) use (&$seen, $key) {
        $seen[] = [$request->data(), $request[$key]];

        return Http::response(['ticket' => ['id' => 42], 'user' => ['id' => 55]]);
    });

    $call();

    expect($seen)->toBe([[[$key => $expected], $expected]]);
})->with([
    // A float without decimals and an enum would not survive being encoded and decoded again.
    'ticket create' => [
        fn () => zendesk()->tickets()->create(new TicketData('Grüße', 'Body', Priority::High, customFields: [['id' => 1, 'value' => 1.0]])),
        'ticket',
        ['subject' => 'Grüße', 'comment' => ['body' => 'Body'], 'priority' => 'high', 'custom_fields' => [['id' => 1, 'value' => 1.0]]],
    ],
    'ticket update' => [
        fn () => zendesk()->tickets()->update(42, ['priority' => Priority::Low, 'custom_fields' => [['id' => 1, 'value' => 2.0]]]),
        'ticket',
        ['priority' => Priority::Low, 'custom_fields' => [['id' => 1, 'value' => 2.0]]],
    ],
    'comment' => [
        fn () => zendesk()->tickets()->addComment(42, new CommentData('Bitte prüfen', public: false)),
        'ticket',
        ['comment' => ['body' => 'Bitte prüfen', 'public' => false]],
    ],
    'user create or update' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData('Jöhn', 'Doe', 'john@example.com')),
        'user',
        ['name' => 'Doe, Jöhn', 'email' => 'john@example.com'],
    ],
]);
