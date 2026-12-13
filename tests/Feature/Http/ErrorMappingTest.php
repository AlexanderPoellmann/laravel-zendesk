<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\ApiException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\NotFoundException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\RateLimitedException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnprocessableException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('laravel-zendesk', [
        'subdomain' => 'example',
        'auth' => 'token',
        'token' => 'secret-access-token',
    ]);
    $this->fakeZendeskWaits();
});

/** Send a write, which is never retried, against a faked response and return the exception. */
function zendeskWriteFailure(TestCase $test, mixed $body, int $status, array $headers = []): ApiException
{
    Http::fake(['*' => Http::response($body, $status, $headers)]);

    $exception = $test->thrownBy(fn () => app(RequestRunner::class)->send('update ticket', 'PUT', 'tickets/42.json', ['json' => ['ticket' => ['status' => 'solved']]]));
    expect($exception)->toBeInstanceOf(ApiException::class);

    return $exception;
}

it('maps each status to its exception', function (int $status, string $class): void {
    $exception = zendeskWriteFailure($this, ['error' => 'Failed'], $status);

    expect($exception::class)->toBe($class)
        ->and($exception)->toBeInstanceOf(ZendeskException::class)
        ->and($exception->status())->toBe($status)
        ->and($exception->getCode())->toBe($status)
        ->and($exception->operation())->toBe('update ticket');
})->with([
    '400' => [400, UnprocessableException::class],
    '401' => [401, AuthenticationException::class],
    '403' => [403, AuthenticationException::class],
    '404' => [404, NotFoundException::class],
    '409' => [409, ConflictException::class],
    '422' => [422, UnprocessableException::class],
    '429' => [429, RateLimitedException::class],
    '500' => [500, ServerException::class],
    '502' => [502, ServerException::class],
    '503' => [503, ServerException::class],
    '504' => [504, ServerException::class],
    'unlisted 4xx' => [418, ApiException::class],
    // Redirects are not followed, so a 3xx response is a failure as well.
    '301' => [301, ApiException::class],
    '302' => [302, ApiException::class],
    '304' => [304, ApiException::class],
    '307' => [307, ApiException::class],
    '308' => [308, ApiException::class],
]);

it('reads the error code and details of each Zendesk error shape', function (mixed $body, ?string $code, array $details): void {
    $exception = zendeskWriteFailure($this, $body, 422);

    expect($exception->errorCode())->toBe($code)
        ->and($exception->details())->toBe($details);
})->with([
    'RecordInvalid' => [
        ['error' => 'RecordInvalid', 'description' => 'Record validation errors', 'details' => ['email' => [['description' => 'Email is invalid', 'error' => 'InvalidValue']]]],
        'RecordInvalid',
        ['email' => [['description' => 'Email is invalid', 'error' => 'InvalidValue']]],
    ],
    'error object' => [['error' => ['title' => 'Forbidden', 'message' => 'You do not have access to this page.']], 'Forbidden', []],
    'errors list with code' => [
        ['errors' => [['code' => 'TooManyValues', 'title' => 'Too many values'], ['code' => 'Second']]],
        'TooManyValues',
        [['code' => 'TooManyValues', 'title' => 'Too many values'], ['code' => 'Second']],
    ],
    'errors list with title only' => [['errors' => [['title' => 'Invalid attribute']]], 'Invalid attribute', [['title' => 'Invalid attribute']]],
    'JSON without error' => [['message' => 'Something failed'], null, []],
    'not JSON' => ['<html><body>Unprocessable</body></html>', null, []],
]);

it('reads the request ID', function (array $headers, ?string $expected): void {
    expect(zendeskWriteFailure($this, '', 500, $headers)->requestId())->toBe($expected);
})->with([
    'present' => [['X-Zendesk-Request-Id' => 'abc-123'], 'abc-123'],
    'missing' => [[], null],
]);

it('reads Retry-After as seconds', function (Closure $header, ?int $expected): void {
    $this->freezeTime();
    $headers = ($value = $header()) === null ? [] : ['Retry-After' => $value];

    expect(zendeskWriteFailure($this, '', 429, $headers)->retryAfter())->toBe($expected);
})->with([
    'seconds' => [fn (): string => '30', 30],
    'zero' => [fn (): string => '0', 0],
    'HTTP date' => [fn (): string => now()->addSeconds(120)->toRfc7231String(), 120],
    'past HTTP date' => [fn (): string => now()->subMinutes(5)->toRfc7231String(), 0],
    'missing' => [fn (): ?string => null, null],
    'garbage' => [fn (): string => 'soon', null],
    'negative' => [fn (): string => '-5', null],
    'fraction' => [fn (): string => '1.5', null],
    'invalid date' => [fn (): string => 'Sun, 32 Dec 2026 10:00:00 GMT', null],
]);

it('names method, full URL, status, error code and request ID in the message', function (): void {
    Http::fake(['*' => Http::response(['error' => 'RecordNotFound', 'description' => 'Not found'], 404, ['X-Zendesk-Request-Id' => 'req-123'])]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('find ticket', 'GET', 'tickets/42.json', ['query' => ['include' => 'users', 'sort' => 'created at']]));

    expect($exception)->toBeInstanceOf(NotFoundException::class)
        ->and($exception->getMessage())->toBe('Zendesk operation [find ticket] failed: GET https://example.zendesk.com/api/v2/tickets/42.json?include=users&sort=created%20at returned 404 Not Found (RecordNotFound) [request req-123]: {"error":"RecordNotFound","description":"Not found"}')
        ->and($exception->getPrevious())->toBeNull();
});

it('cuts the body in the message at 2048 bytes and keeps it whole in responseBody()', function (): void {
    $body = '{"description":"'.str_repeat('a', 2500).str_repeat('X', 2482).'"}';
    $exception = zendeskWriteFailure($this, $body, 500, ['Content-Type' => 'application/json']);

    expect(strlen($body))->toBe(5000)
        ->and($exception->getMessage())->toEndWith(': '.substr($body, 0, 2048).'… [truncated, 5000 bytes total]')
        ->and($exception->getMessage())->not->toContain('X')
        ->and($exception->responseBody())->toBe($body);
});

it('cuts a multibyte body on a character boundary', function (): void {
    $exception = zendeskWriteFailure($this, str_repeat('ü', 2000), 500, ['Content-Type' => 'text/plain; charset=utf-8']);

    expect($exception->getMessage())->toEndWith(': '.str_repeat('ü', 1024).'… [truncated, 4000 bytes total]')
        ->and(mb_check_encoding($exception->getMessage(), 'UTF-8'))->toBeTrue();
});

it('replaces a binary body in the message', function (string $body, string $contentType): void {
    $exception = zendeskWriteFailure($this, $body, 500, ['Content-Type' => $contentType]);

    expect($exception->getMessage())->toEndWith(': [binary body omitted, '.strlen($body).' bytes]')
        ->and($exception->responseBody())->toBe($body);
})->with([
    'image' => ["\x89PNG\r\n\x1a\n\x00\x00binary", 'image/png'],
    'octet stream with text' => ['plain words', 'application/octet-stream'],
    'invalid UTF-8 declared as JSON' => ["{\"error\":\"\xff\xfe\"}", 'application/json'],
    'control bytes declared as text' => ["abc\x00def", 'text/plain'],
]);

it('shows an empty body as such', function (): void {
    expect(zendeskWriteFailure($this, '', 502)->getMessage())
        ->toBe('Zendesk operation [update ticket] failed: PUT https://example.zendesk.com/api/v2/tickets/42.json returned 502 Bad Gateway: [empty body]');
});

it('never prints the Authorization value', function (string $auth, array $config, array $secrets): void {
    config()->set('laravel-zendesk.auth', $auth);

    foreach ($config as $key => $value) {
        config()->set("laravel-zendesk.{$key}", $value);
    }

    $echo = json_encode(['error' => 'Echo', 'description' => 'Got '.implode(' and ', $secrets)], JSON_UNESCAPED_SLASHES);
    $exception = @zendeskWriteFailure($this, $echo, 400, ['X-Zendesk-Request-Id' => $secrets[0]]);

    expect($exception->getMessage())->toContain('[redacted]');

    foreach ($secrets as $secret) {
        expect($exception->getMessage())->not->toContain($secret)
            ->and(json_encode($exception->context()))->not->toContain($secret);
    }
})->with([
    'Bearer' => ['token', ['token' => 'secret-access-token'], ['secret-access-token', 'Bearer secret-access-token']],
    'Basic' => ['api_token', ['username' => 'agent@example.com', 'token' => 'secret-api-token'], ['secret-api-token', base64_encode('agent@example.com/token:secret-api-token')]],
]);

it('gives the log context', function (): void {
    Http::fake(['*' => Http::response(['error' => 'APIRateLimitExceeded'], 429, ['Retry-After' => '30', 'X-Zendesk-Request-Id' => 'req-9'])]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('create ticket', 'POST', 'tickets.json', ['query' => ['async' => 'true'], 'json' => []]));

    expect($exception->context())->toBe([
        'operation' => 'create ticket',
        'method' => 'POST',
        'url' => 'https://example.zendesk.com/api/v2/tickets.json?async=true',
        'status' => 429,
        'error_code' => 'APIRateLimitExceeded',
        'request_id' => 'req-9',
        'retry_after' => 30,
    ]);
});

it('leaves unknown values out of the log context', function (): void {
    expect(zendeskWriteFailure($this, '<html></html>', 500)->context())->toBe([
        'operation' => 'update ticket',
        'method' => 'PUT',
        'url' => 'https://example.zendesk.com/api/v2/tickets/42.json',
        'status' => 500,
    ]);
});

it('leaves the context of other package exceptions empty', function (): void {
    expect(ZendeskException::attachmentNotFound('foo')->context())->toBe([])
        ->and(ZendeskException::attachmentNotFound('foo')->operation())->toBeNull();
});

it('reports whether a connection failure may have reached Zendesk', function (Closure $failure, bool $unknown): void {
    Http::fake(['*' => $failure()]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('create ticket', 'POST', 'tickets.json', ['json' => ['ticket' => []]]));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->outcomeUnknown())->toBe($unknown);
})->with([
    'cURL 6, could not resolve host' => [fn () => TestCase::zendeskCurlFailure(6), false],
    'cURL 7, could not connect' => [fn () => TestCase::zendeskCurlFailure(7), false],
    'cURL 28, timeout' => [fn () => TestCase::zendeskCurlFailure(28), true],
    'cURL 28, connect timeout' => [fn () => TestCase::zendeskCurlFailure(28, 'cURL error 28: Connection timed out after 5001 milliseconds'), true],
    'cURL 35, TLS handshake' => [fn () => TestCase::zendeskCurlFailure(35), true],
    'cURL 52, empty reply' => [fn () => TestCase::zendeskCurlFailure(52), true],
    'cURL 60, certificate error' => [fn () => TestCase::zendeskCurlFailure(60), true],
    'no cURL error number' => [fn () => Http::failedConnection('Connection refused'), true],
    'cURL error 7 not at the start' => [fn () => Http::failedConnection('Proxy reported cURL error 7: Failed to connect'), true],
]);

// The other tests build Guzzle's message themselves; this one notices when Guzzle changes its format.
it('reads the cURL error number of a real refused connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    // The host is "{subdomain}.{hostname}", here 127.0.0.1. Windows can take about 2 seconds to refuse.
    config()->set('laravel-zendesk', [
        'subdomain' => '127',
        'hostname' => '0.0.1',
        'scheme' => 'http',
        'port' => $port,
        'auth' => 'token',
        'token' => 'secret-access-token',
        'connect_timeout' => 10,
        'timeout' => 15,
    ]);
    Http::allowStrayRequests(["http://127.0.0.1:{$port}/*"]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('create ticket', 'POST', 'tickets.json', ['json' => ['ticket' => []]]));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->getMessage())->toContain("POST http://127.0.0.1:{$port}/api/v2/tickets.json got no response: cURL error 7: ")
        ->and($exception->outcomeUnknown())->toBeFalse();
})->skip(! extension_loaded('curl'), 'The curl extension is missing: a real cURL failure cannot be tested.');

it('prints the JSON request body of a connection failure', function (): void {
    Http::fake(['*' => TestCase::zendeskCurlFailure(28, 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('create ticket', 'POST', 'tickets.json', [
        'query' => ['async' => 'true'],
        'json' => ['ticket' => ['subject' => 'Printer on fire', 'comment' => ['body' => 'Help/now']]],
    ]));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->getMessage())->toBe('Zendesk operation [create ticket] failed: POST https://example.zendesk.com/api/v2/tickets.json?async=true got no response: cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received Request body: {"ticket":{"subject":"Printer on fire","comment":{"body":"Help/now"}}}')
        ->and($exception->getPrevious())->toBeNull()
        ->and($exception->context())->toBe([
            'operation' => 'create ticket',
            'method' => 'POST',
            'url' => 'https://example.zendesk.com/api/v2/tickets.json?async=true',
        ]);
});

it('prints a raw request body only when it is text', function (string $body, string $contentType, string $printed): void {
    Http::fake(['*' => TestCase::zendeskCurlFailure(7, 'cURL error 7: Failed to connect')]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('upload attachment', 'POST', 'uploads.json', [
        'query' => ['filename' => 'report.pdf'],
        'body' => $body,
        'content_type' => $contentType,
    ]));

    expect($exception->getMessage())->toEndWith('got no response: cURL error 7: Failed to connect Request body: '.$printed);
})->with([
    'binary' => ["%PDF-1.7\n\x00\x01\x02binary", 'application/pdf', '[binary body omitted, 18 bytes]'],
    'text' => ['plain notes', 'text/plain', 'plain notes'],
    'long text' => [str_repeat('x', 3000), 'text/plain', str_repeat('x', 2048).'… [truncated, 3000 bytes total]'],
]);

it('leaves out the request body when there is none', function (): void {
    Http::fake(['*' => TestCase::zendeskCurlFailure(7, 'cURL error 7: Failed to connect')]);

    $exception = $this->thrownBy(fn () => app(RequestRunner::class)->send('delete ticket', 'DELETE', 'tickets/42.json'));

    expect($exception->getMessage())->toBe('Zendesk operation [delete ticket] failed: DELETE https://example.zendesk.com/api/v2/tickets/42.json got no response: cURL error 7: Failed to connect');
});

it('returns a required key of a JSON object response', function (): void {
    Http::fake(['*' => Http::response(['ticket' => ['id' => 42], 'audit' => []])]);
    $runner = app(RequestRunner::class);

    expect($runner->requireKey($runner->send('find ticket', 'GET', 'tickets/42.json'), 'ticket', 'find ticket'))->toBe(['id' => 42])
        ->and($runner->requireKey($runner->send('find ticket', 'GET', 'tickets/42.json'), 'audit', 'find ticket'))->toBe([]);
});

it('throws an UnexpectedResponseException for a body without the key', function (mixed $body, string $problem): void {
    Http::fake(['*' => Http::response($body, 200, ['X-Zendesk-Request-Id' => 'req-7'])]);
    $runner = app(RequestRunner::class);
    $response = $runner->send('find ticket', 'GET', 'tickets/42.json', ['query' => ['include' => 'users']]);

    $exception = $this->thrownBy(fn () => $runner->requireKey($response, 'ticket', 'find ticket'));
    $raw = is_string($body) ? $body : json_encode($body);
    $printed = $raw === '' ? '[empty body]' : $raw;

    expect($exception)->toBeInstanceOf(UnexpectedResponseException::class)
        ->and($exception->getMessage())->toBe("Zendesk operation [find ticket] failed: GET https://example.zendesk.com/api/v2/tickets/42.json?include=users returned 200 OK [request req-7] {$problem}: {$printed}")
        ->and($exception->status())->toBe(200)
        ->and($exception->requestId())->toBe('req-7')
        ->and($exception->responseBody())->toBe($raw)
        ->and($exception->context())->toBe([
            'operation' => 'find ticket',
            'method' => 'GET',
            'url' => 'https://example.zendesk.com/api/v2/tickets/42.json?include=users',
            'status' => 200,
            'request_id' => 'req-7',
        ]);
})->with([
    'missing key' => [['user' => ['id' => 1]], 'without [ticket]'],
    'null key' => [['ticket' => null], 'without [ticket]'],
    'key not an object' => [['ticket' => 42], 'with [ticket] that is not a JSON object or array'],
    'not JSON' => ['<html>Maintenance</html>', 'that is not a JSON object'],
    'JSON list' => ['[{"ticket":{"id":42}}]', 'that is not a JSON object'],
    'JSON string' => ['"ticket"', 'that is not a JSON object'],
    'empty body' => ['', 'that is not a JSON object'],
]);
