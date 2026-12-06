<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;
use Illuminate\Http\Client\Request;

/*
 * The method, URL and body of every request, byte for byte as v0.2 sent them through
 * zendesk/zendesk_api_client_php. Recorded from the upstream client before it was removed.
 *
 * The one intended difference: uploads send the given MIME type instead of application/binary.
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
    ];
}

const WIRE_API = 'https://example.zendesk.com/api/v2/';

dataset('wire format', [
    'createAnonymousRequest, every field' => [
        fn () => zendesk()->createAnonymousRequest('Jöhn', 'Doe', 'john@example.com', 'support@example.com', 'Grüße / "ok" <b>', "Body\nline é € 😀", Priorities::Urgent, ['tok1', 'tok2'], 'de-AT', [['id' => 1, 'value' => 'x/y']], 7, 'problem', ['tags' => ['a'], 'comment' => ['public' => true]]),
        false,
        [['POST', 'requests.json', '{"request":{"tags":["a"],"comment":{"public":true,"body":"Body\nline \u00e9 \u20ac \ud83d\ude00","uploads":["tok1","tok2"]},"requester":{"name":"Doe, J\u00f6hn","email":"john@example.com","locale":"de-AT"},"subject":"Gr\u00fc\u00dfe \/ \"ok\" <b>","priority":"urgent","recipient":"support@example.com","custom_fields":[{"id":1,"value":"x\/y"}],"ticket_form_id":7,"type":"problem"}}']],
    ],
    'createAnonymousRequestFromData, minimal' => [
        fn () => zendesk()->createAnonymousRequestFromData(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body')),
        false,
        [['POST', 'requests.json', '{"request":{"requester":{"name":"Doe, John","email":"john@example.com"},"subject":"Help","comment":{"body":"Body"},"priority":"normal"}}']],
    ],
    'createOrUpdateUser with role and phone' => [
        fn () => zendesk()->createOrUpdateUser('John', 'Doe', 'john@example.com', UserRoles::Agent, '+431234567'),
        true,
        [['POST', 'users/create_or_update.json', '{"user":{"name":"Doe, John","email":"john@example.com","phone":"+431234567","role":"agent"}}']],
    ],
    'createOrUpdateUser without role' => [
        fn () => zendesk()->createOrUpdateUser('John', 'Doe', 'john@example.com'),
        true,
        [['POST', 'users/create_or_update.json', '{"user":{"name":"Doe, John","email":"john@example.com"}}']],
    ],
    'createTicket' => [
        fn () => zendesk()->createTicket('Subject', 'Body', Priorities::High, ['tok'], ['tags' => ['web'], 'comment' => ['public' => false]]),
        true,
        [['POST', 'tickets.json', '{"ticket":{"tags":["web"],"comment":{"public":false,"body":"Body","uploads":["tok"]},"subject":"Subject","priority":"high"}}']],
    ],
    'createTicket async' => [
        fn () => zendesk()->createTicket('Subject', 'Body', additionalAttributes: ['async' => true]),
        true,
        [['POST', 'tickets.json?async=1', '{"ticket":{"async":true,"subject":"Subject","comment":{"body":"Body"},"priority":"normal"}}']],
    ],
    'createTicketFromData' => [
        fn () => zendesk()->createTicketFromData(new TicketData('Subject', 'Body')),
        true,
        [['POST', 'tickets.json', '{"ticket":{"subject":"Subject","comment":{"body":"Body"},"priority":"normal"}}']],
    ],
    'findTicket' => [fn () => zendesk()->findTicket(42), true, [['GET', 'tickets/42.json', '']]],
    'findTicket include' => [fn () => zendesk()->findTicket(42, ['include' => ['users', 'groups']]), true, [['GET', 'tickets/42.json?include=users,groups', '']]],
    'findTicket sideload and include' => [fn () => zendesk()->findTicket(42, ['sideload' => ['users'], 'include' => ['groups']]), true, [['GET', 'tickets/42.json?include=users,groups', '']]],
    'findTicket scalar values' => [
        fn () => zendesk()->findTicket(42, ['a b' => 'c d', 'flag' => true, 'off' => false, 'n' => null, 'num' => 5, 'enc' => '50%25&=+,/?:@']),
        true,
        [['GET', 'tickets/42.json?a%20b=c%20d&flag=1&off=&n&num=5&enc=50%25%26%3D%2B,/?:@', '']],
    ],
    'listTickets' => [fn () => zendesk()->listTickets(), true, [['GET', 'tickets.json', '']]],
    'listTickets cursor' => [fn () => zendesk()->listTickets(['page[size]' => 25, 'page[after]' => 'abc']), true, [['GET', 'tickets.json?page%5Bsize%5D=25&page%5Bafter%5D=abc', '']]],
    'listTickets offset' => [fn () => zendesk()->listTickets(['page' => 2, 'per_page' => 10, 'sort_by' => 'created_at']), true, [['GET', 'tickets.json?page=2&per_page=10&sort_by=created_at', '']]],
    'updateTicket' => [
        fn () => zendesk()->updateTicket(42, ['status' => 'pending', 'comment' => ['body' => 'x/é', 'public' => false]]),
        true,
        [['PUT', 'tickets/42.json', '{"ticket":{"status":"pending","comment":{"body":"x\/\u00e9","public":false}}}']],
    ],
    'updateTicket without attributes' => [fn () => zendesk()->updateTicket(42, []), true, [['PUT', 'tickets/42.json', '{"ticket":[]}']]],
    'deleteTicket' => [fn () => zendesk()->deleteTicket(42), true, [['DELETE', 'tickets/42.json', '']]],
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
            ['GET', 'tickets/42/comments.json?page=1&per_page=100&sort_order=desc&ticket_id=42', ''],
            ['GET', 'tickets/42/comments.json?page=2&per_page=100&sort_order=desc&ticket_id=42', ''],
        ],
    ],
    'findUser' => [fn () => zendesk()->findUser(55), true, [['GET', 'users/55.json', '']]],
    'currentUser' => [fn () => zendesk()->currentUser(), true, [['GET', 'users/me.json', '']]],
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
        zendesk()->{$method}($file, 'image/png', 'contact form+ä&x=1.png');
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
    'uploadAttachment' => ['uploadAttachment', false],
    'uploadAnonymousAttachment' => ['uploadAnonymousAttachment', false],
    'uploadAuthenticatedAttachment' => ['uploadAuthenticatedAttachment', true],
]);
