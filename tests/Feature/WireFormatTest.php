<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;
use Illuminate\Http\Client\Request;

/*
 * The method, URL and body of every request, byte for byte as v0.2 sent them through
 * zendesk/zendesk_api_client_php. Recorded from the upstream client before it was removed.
 *
 * Every case runs through the resource API of 0.3. The intended differences from v0.2:
 * - uploads send the given MIME type instead of application/binary;
 * - without a priority, none is sent (v0.2 sent "normal"): the recordings below that relied on
 *   that default pass Priority::Normal explicitly, and "the intended differences" below cover it;
 * - a name with an empty part is sent without the comma, and both parts are trimmed;
 * - a null recipient is left out by createAnonymousRequest() as well;
 * - findComment() reads the comments with cursor pagination (page[size], page[after], sort)
 *   instead of offset pagination (page, per_page, sort_order, ticket_id).
 * The deprecated aliases send the same requests as these methods: see DeprecatedAliasesTest.
 */

/** A response that every operation accepts. */
function wireResponse(): array
{
    return [
        'ticket' => ['id' => 42, 'requester_id' => 10],
        'tickets' => [],
        'request' => ['id' => 42],
        'user' => ['id' => 55],
        'users' => [['id' => 10, 'email' => 'a@example.com'], ['id' => 11, 'email' => 'b@example.com'], ['id' => 20, 'email' => 'c@example.com']],
        'upload' => ['token' => 't', 'expires_at' => 'x', 'attachments' => []],
        'comments' => [['id' => 1, 'body' => 'Other']],
        'next_page' => 'next',
        'meta' => ['has_more' => true, 'after_cursor' => 'cursor-2'],
    ];
}

const WIRE_API = 'https://example.zendesk.com/api/v2/';

dataset('wire format', [
    'requests()->createAnonymous(), every field' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('Jöhn', 'Doe', 'john@example.com', 'de-AT'), 'support@example.com', 'Grüße / "ok" <b>', "Body\nline é € 😀", Priority::Urgent, ['tok1', 'tok2'], [['id' => 1, 'value' => 'x/y']], 7, 'problem', ['tags' => ['a'], 'comment' => ['public' => true]])),
        false,
        [['POST', 'requests.json', '{"request":{"tags":["a"],"comment":{"public":true,"body":"Body\nline \u00e9 \u20ac \ud83d\ude00","uploads":["tok1","tok2"]},"requester":{"name":"Doe, J\u00f6hn","email":"john@example.com","locale":"de-AT"},"subject":"Gr\u00fc\u00dfe \/ \"ok\" <b>","priority":"urgent","recipient":"support@example.com","custom_fields":[{"id":1,"value":"x\/y"}],"ticket_form_id":7,"type":"problem"}}']],
    ],
    'requests()->createAnonymous(), minimal with the v0.2 default priority' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body', Priority::Normal)),
        false,
        [['POST', 'requests.json', '{"request":{"requester":{"name":"Doe, John","email":"john@example.com"},"subject":"Help","comment":{"body":"Body"},"priority":"normal"}}']],
    ],
    'users()->createOrUpdate() with role and phone' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com', '+431234567', UserRole::Agent)),
        true,
        [['POST', 'users/create_or_update.json', '{"user":{"name":"Doe, John","email":"john@example.com","phone":"+431234567","role":"agent"}}']],
    ],
    'users()->createOrUpdate() without role' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com')),
        true,
        [['POST', 'users/create_or_update.json', '{"user":{"name":"Doe, John","email":"john@example.com"}}']],
    ],
    'tickets()->create()' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', Priority::High, ['tok'], ['tags' => ['web'], 'comment' => ['public' => false]])),
        true,
        [['POST', 'tickets.json', '{"ticket":{"tags":["web"],"comment":{"public":false,"body":"Body","uploads":["tok"]},"subject":"Subject","priority":"high"}}']],
    ],
    'tickets()->create() async with the v0.2 default priority' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', Priority::Normal, additionalAttributes: ['async' => true])),
        true,
        [['POST', 'tickets.json?async=1', '{"ticket":{"async":true,"subject":"Subject","comment":{"body":"Body"},"priority":"normal"}}']],
    ],
    'tickets()->create() with the v0.2 default priority' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', Priority::Normal)),
        true,
        [['POST', 'tickets.json', '{"ticket":{"subject":"Subject","comment":{"body":"Body"},"priority":"normal"}}']],
    ],
    'tickets()->find()' => [fn () => zendesk()->tickets()->find(42), true, [['GET', 'tickets/42.json', '']]],
    'tickets()->find() include' => [fn () => zendesk()->tickets()->find(42, ['include' => ['users', 'groups']]), true, [['GET', 'tickets/42.json?include=users,groups', '']]],
    'tickets()->find() sideload and include' => [fn () => zendesk()->tickets()->find(42, ['sideload' => ['users'], 'include' => ['groups']]), true, [['GET', 'tickets/42.json?include=users,groups', '']]],
    'tickets()->find() scalar values' => [
        fn () => zendesk()->tickets()->find(42, ['a b' => 'c d', 'flag' => true, 'off' => false, 'n' => null, 'num' => 5, 'enc' => '50%25&=+,/?:@']),
        true,
        [['GET', 'tickets/42.json?a%20b=c%20d&flag=1&off=&n&num=5&enc=50%25%26%3D%2B,/?:@', '']],
    ],
    'tickets()->list()' => [fn () => zendesk()->tickets()->list(), true, [['GET', 'tickets.json', '']]],
    'tickets()->list() cursor' => [fn () => zendesk()->tickets()->list(['page[size]' => 25, 'page[after]' => 'abc']), true, [['GET', 'tickets.json?page%5Bsize%5D=25&page%5Bafter%5D=abc', '']]],
    'tickets()->list() offset' => [fn () => zendesk()->tickets()->list(['page' => 2, 'per_page' => 10, 'sort_by' => 'created_at']), true, [['GET', 'tickets.json?page=2&per_page=10&sort_by=created_at', '']]],
    'tickets()->update()' => [
        fn () => zendesk()->tickets()->update(42, ['status' => 'pending', 'comment' => ['body' => 'x/é', 'public' => false]]),
        true,
        [['PUT', 'tickets/42.json', '{"ticket":{"status":"pending","comment":{"body":"x\/\u00e9","public":false}}}']],
    ],
    'tickets()->update() without attributes' => [fn () => zendesk()->tickets()->update(42, []), true, [['PUT', 'tickets/42.json', '{"ticket":[]}']]],
    'tickets()->delete()' => [fn () => zendesk()->tickets()->delete(42), true, [['DELETE', 'tickets/42.json', '']]],
    'ticket()->find()' => [fn () => zendesk()->ticket(42)->find(['include' => ['users']]), true, [['GET', 'tickets/42.json?include=users', '']]],
    'ticket()->update()' => [fn () => zendesk()->ticket(42)->update(['status' => 'solved']), true, [['PUT', 'tickets/42.json', '{"ticket":{"status":"solved"}}']]],
    'ticket()->delete()' => [fn () => zendesk()->ticket(42)->delete(), true, [['DELETE', 'tickets/42.json', '']]],
    'ticket()->recipients() of a loaded ticket' => [
        fn () => zendesk()->ticket(42)->recipients(TicketResponse::from(['id' => 42, 'requester_id' => 10, 'email_cc_ids' => [11], 'follower_ids' => [20]])),
        true,
        [['GET', 'users/show_many.json?ids=10,11,20', '']],
    ],
    'ticket()->recipients()' => [
        fn () => zendesk()->ticket(42)->recipients(),
        true,
        [['GET', 'tickets/42.json', ''], ['GET', 'users/show_many.json?ids=10', '']],
    ],
    'ticket()->findComment()' => [
        fn () => zendesk()->ticket(42)->findComment('Body', maxPages: 2),
        true,
        [
            ['GET', 'tickets/42/comments.json?page%5Bsize%5D=100&sort=-created_at', ''],
            ['GET', 'tickets/42/comments.json?page%5Bsize%5D=100&page%5Bafter%5D=cursor-2&sort=-created_at', ''],
        ],
    ],
    'users()->find()' => [fn () => zendesk()->users()->find(55), true, [['GET', 'users/55.json', '']]],
    'users()->me()' => [fn () => zendesk()->users()->me(), true, [['GET', 'users/me.json', '']]],
]);

it('sends every operation exactly as v0.2 did', function (Closure $operation, bool $authenticated, array $expected): void {
    $this->fakeZendesk(array_fill(0, count($expected), wireResponse()));

    $operation();

    $sent = array_map(fn (Request $request): array => [$request->method(), $request->url(), $request->body()], $this->zendeskRequests());
    expect($sent)->toBe(array_map(fn (array $row): array => [$row[0], WIRE_API.$row[1], $row[2]], $expected));

    foreach ($this->zendeskRequests() as $request) {
        expect($request->header('Authorization'))->toBe($authenticated ? ['Bearer test-token'] : [])
            ->and($request->header('Accept'))->toBe(['application/json'])
            ->and($request->header('Content-Type'))->toBe(['application/json']);
    }
})->with('wire format');

it('sends uploads as v0.2 did, with the given MIME type', function (string $method, bool $authenticated): void {
    $file = tempnam(sys_get_temp_dir(), 'zendesk-wire-');
    file_put_contents($file, "PNG\x00\x01 bytes");
    $this->fakeZendesk([wireResponse()]);

    try {
        zendesk()->uploads()->{$method}(new AttachmentData($file, 'image/png', 'contact form+ä&x=1.png'));
    } finally {
        unlink($file);
    }

    [$request] = $this->zendeskRequests();
    expect($request->method())->toBe('POST')
        ->and($request->url())->toBe(WIRE_API.'uploads.json?filename=contact%20form%2B%C3%A4%26x%3D1.png')
        ->and($request->body())->toBe("PNG\x00\x01 bytes")
        // v0.2 sent application/binary whatever the type; Zendesk asks for the file's MIME type.
        ->and($request->header('Content-Type'))->toBe(['image/png'])
        ->and($request->header('Authorization'))->toBe($authenticated ? ['Bearer test-token'] : []);
})->with([
    'uploads()->createAnonymous()' => ['createAnonymous', false],
    'uploads()->create()' => ['create', true],
]);

dataset('intended wire differences', [
    'tickets()->create() without a priority' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body')),
        true,
        ['POST', 'tickets.json', '{"ticket":{"subject":"Subject","comment":{"body":"Body"}}}'],
    ],
    'tickets()->create() async without a priority' => [
        fn () => zendesk()->tickets()->create(new TicketData('Subject', 'Body', additionalAttributes: ['async' => true])),
        true,
        ['POST', 'tickets.json?async=1', '{"ticket":{"async":true,"subject":"Subject","comment":{"body":"Body"}}}'],
    ],
    'requests()->createAnonymous() without a priority' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body')),
        false,
        ['POST', 'requests.json', '{"request":{"requester":{"name":"Doe, John","email":"john@example.com"},"subject":"Help","comment":{"body":"Body"}}}'],
    ],
    'requester with only a first name' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', '', 'john@example.com'), null, 'Help', 'Body', Priority::Normal)),
        false,
        ['POST', 'requests.json', '{"request":{"requester":{"name":"John","email":"john@example.com"},"subject":"Help","comment":{"body":"Body"},"priority":"normal"}}'],
    ],
    'requester with only a last name, padded' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData(' ', ' Doe ', 'john@example.com'), null, 'Help', 'Body', Priority::Normal)),
        false,
        ['POST', 'requests.json', '{"request":{"requester":{"name":"Doe","email":"john@example.com"},"subject":"Help","comment":{"body":"Body"},"priority":"normal"}}'],
    ],
    'requester with a full name' => [
        fn () => zendesk()->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData(email: 'john@example.com', name: 'John Doe'), null, 'Help', 'Body', Priority::Normal)),
        false,
        ['POST', 'requests.json', '{"request":{"requester":{"name":"John Doe","email":"john@example.com"},"subject":"Help","comment":{"body":"Body"},"priority":"normal"}}'],
    ],
    'user with only a first name' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData('John', '', 'john@example.com')),
        true,
        ['POST', 'users/create_or_update.json', '{"user":{"name":"John","email":"john@example.com"}}'],
    ],
    'user with padded names' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData(' John ', "Doe\t", 'john@example.com')),
        true,
        ['POST', 'users/create_or_update.json', '{"user":{"name":"Doe, John","email":"john@example.com"}}'],
    ],
    'user with a full name' => [
        fn () => zendesk()->users()->createOrUpdate(new UserData(name: 'John Doe', email: 'john@example.com')),
        true,
        ['POST', 'users/create_or_update.json', '{"user":{"name":"John Doe","email":"john@example.com"}}'],
    ],
]);

it('sends the intended differences from v0.2', function (Closure $operation, bool $authenticated, array $expected): void {
    $this->fakeZendesk([wireResponse()]);

    $operation();

    $sent = array_map(fn (Request $request): array => [$request->method(), $request->url(), $request->body()], $this->zendeskRequests());
    expect($sent)->toBe([[$expected[0], WIRE_API.$expected[1], $expected[2]]])
        ->and($this->zendeskRequests()[0]->header('Authorization'))->toBe($authenticated ? ['Bearer test-token'] : []);
})->with('intended wire differences');
