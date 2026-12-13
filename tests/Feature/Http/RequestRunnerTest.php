<?php

use AlexanderPoellmann\LaravelZendesk\Exceptions\ApiException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConfigurationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\RateLimitedException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\RecordingTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\RotatingTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('cache.default', 'array');
    config()->set('laravel-zendesk', [
        'subdomain' => 'example',
        'auth' => 'token',
        'token' => 'fixed-token',
    ]);
    $this->waits = $this->fakeZendeskWaits();
});

function zendeskRunner(): RequestRunner
{
    return app(RequestRunner::class);
}

/** Requests sent to the API, not to the token endpoint. */
function zendeskApiRequests(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/api/v2/'))
        ->map(fn (array $pair): Request => $pair[0])
        ->values()
        ->all();
}

function zendeskTokenEndpointRequests(): int
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/oauth/tokens'))->count();
}

/** A failure for a dataset: a status code, or a connection failure. */
function pushZendeskFailure(ResponseSequence $sequence, int|string $failure, array $headers = []): ResponseSequence
{
    return $failure === 'connection'
        ? $sequence->pushResponse(TestCase::zendeskCurlFailure(28))
        : $sequence->push(['error' => 'Failed'], $failure, $headers);
}

function useClientCredentials(): void
{
    config()->set('laravel-zendesk.auth', 'client_credentials');
    config()->set('laravel-zendesk.client_id', 'client-id');
    config()->set('laravel-zendesk.client_secret', 'client-secret-value');
}

function zendeskTokenSequence(string ...$tokens): ResponseSequence
{
    $sequence = Http::sequence();

    foreach ($tokens as $token) {
        $sequence->push(['access_token' => $token, 'token_type' => 'bearer', 'expires_in' => 1800]);
    }

    return $sequence;
}

it('sends query parameters, a JSON body and the Bearer token', function (): void {
    Http::fake(['*' => Http::response(['ticket' => ['id' => 42]], 201)]);

    $response = zendeskRunner()->send('create ticket', 'post', 'tickets.json', [
        'query' => ['async' => 'true'],
        'json' => ['ticket' => ['subject' => 'Help']],
    ]);

    expect($response->status())->toBe(201);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://example.zendesk.com/api/v2/tickets.json?async=true'
        && $request->header('Authorization') === ['Bearer fixed-token']
        && $request->header('Content-Type') === ['application/json']
        && $request->data() === ['ticket' => ['subject' => 'Help']]);
});

it('sends a raw body with its content type', function (): void {
    Http::fake(['*' => Http::response(['upload' => ['token' => 'abc']], 201)]);

    zendeskRunner()->send('upload attachment', 'POST', 'uploads.json', [
        'query' => ['filename' => 'report.pdf'],
        'body' => '%PDF-1.7 bytes',
        'content_type' => 'application/pdf',
    ]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.zendesk.com/api/v2/uploads.json?filename=report.pdf'
        && $request->header('Content-Type') === ['application/pdf']
        && $request->body() === '%PDF-1.7 bytes');
});

it('sends anonymous requests without credentials', function (): void {
    config()->set('laravel-zendesk', ['subdomain' => 'example']);
    Http::fake(['*' => Http::response(['request' => ['id' => 1]], 201)]);

    zendeskRunner()->send('create anonymous request', 'POST', 'requests.json', ['json' => ['request' => []]], authenticated: false);

    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
});

it('rejects invalid options and paths', function (string $path, array $options, string $message): void {
    Http::fake();

    expect(fn () => zendeskRunner()->send('test', 'POST', $path, $options))
        ->toThrow(InvalidArgumentException::class, $message);

    Http::assertNothingSent();
})->with([
    'unknown option' => ['tickets.json', ['form' => []], 'Unknown Zendesk request options [form]'],
    'headers that are no array' => ['tickets.json', ['headers' => 'X-Test: 1'], 'must be an array of names and values'],
    'header without a name' => ['tickets.json', ['headers' => ['X-Test: 1']], 'Invalid name of a Zendesk request header: [0]'],
    'header with a line break' => ['tickets.json', ['headers' => ['X-Test' => "a\r\nX-Other: b"]], 'header [X-Test] must be a string without control characters'],
    'header that is no string' => ['tickets.json', ['headers' => ['X-Test' => 1]], 'header [X-Test] must be a string'],
    'credentials as a header' => ['tickets.json', ['headers' => ['authorization' => 'Bearer x']], 'cannot set Authorization'],
    'json and body' => ['tickets.json', ['json' => [], 'body' => 'x', 'content_type' => 'text/plain'], 'either a [json] or a raw [body]'],
    'body without content type' => ['uploads.json', ['body' => 'x'], 'needs a [content_type]'],
    'absolute URL' => ['https://evil.example/api/v2/tickets.json', [], 'must be relative to /api/v2/'],
    'protocol-relative URL' => ['//evil.example/tickets.json', [], 'must be relative to /api/v2/'],
]);

it('retries a read after a retryable failure', function (int|string $failure, string $method): void {
    Http::fake(['*' => pushZendeskFailure(Http::sequence(), $failure)->push(['ticket' => ['id' => 42]])]);

    $response = zendeskRunner()->send('find ticket', $method, 'tickets/42.json');

    expect($response->status())->toBe(200)
        ->and(zendeskApiRequests())->toHaveCount(2)
        ->and($this->waits->getArrayCopy())->toHaveCount(1);
})->with([
    'connection failure' => 'connection',
    '408' => 408,
    '429' => 429,
    '500' => 500,
    '502' => 502,
    '503' => 503,
    '504' => 504,
])->with(['GET', 'HEAD']);

it('does not retry a read after a client error', function (int $status): void {
    Http::fake(['*' => Http::sequence()->push(['error' => 'Failed'], $status)->push(['ticket' => ['id' => 42]])]);

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow(ApiException::class);

    expect(zendeskApiRequests())->toHaveCount(1)
        ->and($this->waits->getArrayCopy())->toBe([]);
})->with([400, 401, 403, 404, 409, 422]);

it('makes at most 3 attempts for a read', function (int|string $failure, string $exception): void {
    $sequence = Http::sequence();

    foreach (range(1, 4) as $attempt) {
        pushZendeskFailure($sequence, $failure);
    }

    Http::fake(['*' => $sequence->push(['ticket' => ['id' => 42]])]);

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow($exception);

    expect(zendeskApiRequests())->toHaveCount(3)
        ->and($this->waits->getArrayCopy())->toHaveCount(2);
})->with([
    'connection failure' => ['connection', ConnectionException::class],
    '429' => [429, RateLimitedException::class],
    '503' => [503, ServerException::class],
]);

it('waits about 200 ms and 600 ms plus jitter between read attempts', function (): void {
    Http::fake(['*' => Http::sequence()->push([], 503)->pushResponse(TestCase::zendeskCurlFailure(28))->push(['ticket' => ['id' => 42]])]);

    zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json');

    [$first, $second] = $this->waits->getArrayCopy();

    expect($this->waits->getArrayCopy())->toHaveCount(2)
        ->and($first)->toBeGreaterThanOrEqual(200)->toBeLessThanOrEqual(300)
        ->and($second)->toBeGreaterThanOrEqual(600)->toBeLessThanOrEqual(700);
});

it('waits as long as Retry-After asks within max_retry_wait', function (Closure $retryAfter, int $expected): void {
    $this->freezeTime();
    Http::fake(['*' => Http::sequence()->push([], 429, ['Retry-After' => $retryAfter()])->push(['ticket' => ['id' => 42]])]);

    zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json');

    expect($this->waits->getArrayCopy())->toBe([$expected]);
})->with([
    'seconds' => [fn (): string => '7', 7000],
    'exactly the maximum' => [fn (): string => '10', 10000],
    'HTTP date' => [fn (): string => now()->addSeconds(4)->toRfc7231String(), 4000],
    'zero' => [fn (): string => '0', 0],
]);

it('stops retrying when Retry-After exceeds max_retry_wait', function (): void {
    Http::fake(['*' => Http::sequence()->push(['error' => 'APIRateLimitExceeded'], 429, ['Retry-After' => '11'])->push(['ticket' => ['id' => 42]])]);

    $exception = $this->thrownBy(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'));

    expect($exception)->toBeInstanceOf(RateLimitedException::class)
        ->and($exception->retryAfter())->toBe(11)
        ->and(zendeskApiRequests())->toHaveCount(1)
        ->and($this->waits->getArrayCopy())->toBe([]);
});

it('uses the configured max_retry_wait', function (): void {
    config()->set('laravel-zendesk.max_retry_wait', '60');
    config()->set('laravel-zendesk.max_retry_duration', '60');
    Http::fake(['*' => Http::sequence()->push([], 503, ['Retry-After' => '45'])->push(['ticket' => ['id' => 42]])]);

    zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json');

    expect($this->waits->getArrayCopy())->toBe([45000]);
});

it('rejects an invalid max_retry_wait', function (mixed $value): void {
    config()->set('laravel-zendesk.max_retry_wait', $value);
    Http::fake();

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))
        ->toThrow(ConfigurationException::class, 'Invalid Zendesk maximum retry wait');
})->with([-1, 'abc', '1.5']);

it('makes 3 attempts for fast failures within the default max_retry_duration', function (): void {
    $this->freezeTime();
    Http::fake(['*' => Http::sequence()->push([], 503)->push([], 503)->push(['ticket' => ['id' => 42]])]);

    zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json');

    expect(zendeskApiRequests())->toHaveCount(3)
        ->and($this->waits->getArrayCopy())->toHaveCount(2);
});

it('stops retrying when the next attempt would start after max_retry_duration', function (): void {
    $this->freezeTime();
    // Every attempt takes 15 seconds before Zendesk answers 503.
    Http::fake(['*' => function () {
        $this->travel(15)->seconds();

        return Http::response(['error' => 'Unavailable'], 503);
    }]);

    $exception = $this->thrownBy(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'));

    // 15 s + ~0.2 s wait <= 20 s: retried. 30 s + ~0.6 s > 20 s: stopped.
    expect($exception)->toBeInstanceOf(ServerException::class)
        ->and(zendeskApiRequests())->toHaveCount(2)
        ->and($this->waits->getArrayCopy())->toHaveCount(1);
});

it('counts the Retry-After wait towards max_retry_duration', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    Http::fake(['*' => function () {
        $this->travel(1)->seconds();

        return Http::response([], 429, ['Retry-After' => '10']);
    }]);

    $exception = $this->thrownBy(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'));

    // 1 s + 10 s <= 20 s: retried. 12 s + 10 s > 20 s: stopped.
    expect($exception)->toBeInstanceOf(RateLimitedException::class)
        ->and(zendeskApiRequests())->toHaveCount(2)
        ->and($this->waits->getArrayCopy())->toBe([10000]);
});

/**
 * Fake every request with the callback and return the timeout each attempt was sent with.
 *
 * @return ArrayObject<int, float>
 */
function recordZendeskTimeouts(Closure $respond): ArrayObject
{
    $timeouts = new ArrayObject;

    Http::fake(function (Request $request, array $options) use ($respond, $timeouts) {
        if (! str_ends_with($request->url(), '/oauth/tokens')) {
            $timeouts->append($options['timeout']);
        }

        return $respond($request);
    });

    return $timeouts;
}

it('allows a retry that starts with exactly one second of max_retry_duration left', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    $responses = Http::sequence()->push([], 503, ['Retry-After' => '10'])->push([], 503, ['Retry-After' => '9'])->push(['ticket' => ['id' => 42]]);
    $timeouts = recordZendeskTimeouts(fn (Request $request) => $responses($request));

    zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json');

    // 10 s + 9 s waits: the third attempt starts at 19 s with 1 s left.
    expect(zendeskApiRequests())->toHaveCount(3)
        ->and($this->waits->getArrayCopy())->toBe([10000, 9000])
        ->and($timeouts->getArrayCopy())->toBe([30.0, 10.0, 1.0]);
});

it('does not retry when less than one second of max_retry_duration would be left', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    $timeouts = recordZendeskTimeouts(function () {
        $this->travel(9001)->milliseconds();

        return Http::response([], 503, ['Retry-After' => '10']);
    });

    $exception = $this->thrownBy(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'));

    // 9.001 s + 10 s leaves 0.999 s: no retry, the 503 is thrown.
    expect($exception)->toBeInstanceOf(ServerException::class)
        ->and(zendeskApiRequests())->toHaveCount(1)
        ->and($this->waits->getArrayCopy())->toBe([])
        ->and($timeouts->getArrayCopy())->toBe([30.0]);
});

it('gives each retry only the time left of max_retry_duration as its timeout', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    $timeouts = recordZendeskTimeouts(function () {
        // Every attempt takes 5 seconds before Zendesk answers 503.
        $this->travel(5)->seconds();

        return Http::response([], 503, ['Retry-After' => '1']);
    });

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow(ServerException::class);

    // Retry 1 starts at 6 s: 20 - 5 - 1 = 14 s left. Retry 2 starts at 12 s: 20 - 11 - 1 = 8 s left.
    expect(zendeskApiRequests())->toHaveCount(3)
        ->and($this->waits->getArrayCopy())->toBe([1000, 1000])
        ->and($timeouts->getArrayCopy())->toBe([30.0, 14.0, 8.0]);
});

it('limits the timeout of a retry after a connection failure as well', function (): void {
    $this->freezeTime();
    Sleep::syncWithCarbon();
    $timeouts = recordZendeskTimeouts(function (Request $request) {
        $this->travel(5)->seconds();

        return TestCase::zendeskCurlFailure(28)($request);
    });

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow(ConnectionException::class);

    // Backoff waits with jitter: each retry gets 20 s minus the time since the first attempt started and its wait.
    [$wait1, $wait2] = $this->waits->getArrayCopy();
    expect(zendeskApiRequests())->toHaveCount(3)
        ->and($timeouts->getArrayCopy())->toBe([30.0, (20000 - 5000 - $wait1) / 1000, (20000 - 10000 - $wait1 - $wait2) / 1000]);
});

it('keeps a shorter configured timeout for retries', function (): void {
    config()->set('laravel-zendesk.timeout', 5);
    $this->freezeTime();
    $timeouts = recordZendeskTimeouts(fn () => Http::response([], 503));

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow(ServerException::class);

    expect($timeouts->getArrayCopy())->toBe([5.0, 5.0, 5.0]);
});

it('sends a write once with the full timeout', function (): void {
    $this->freezeTime();
    $timeouts = recordZendeskTimeouts(fn () => Http::response([], 503));

    expect(fn () => zendeskRunner()->send('create ticket', 'POST', 'tickets.json', ['json' => ['ticket' => []]]))->toThrow(ServerException::class);

    expect($timeouts->getArrayCopy())->toBe([30.0]);
});

it('uses the configured max_retry_duration', function (): void {
    config()->set('laravel-zendesk.max_retry_duration', '40');
    $this->freezeTime();
    Http::fake(['*' => function () {
        $this->travel(15)->seconds();

        return Http::response([], 503);
    }]);

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow(ServerException::class);
    expect(zendeskApiRequests())->toHaveCount(3);
});

it('does not retry with max_retry_duration 0', function (int|string $value): void {
    config()->set('laravel-zendesk.max_retry_duration', $value);
    $this->freezeTime();
    Http::fake(['*' => Http::sequence()->push([], 503, ['Retry-After' => '0'])->push(['ticket' => ['id' => 42]])]);

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))->toThrow(ServerException::class);
    expect(zendeskApiRequests())->toHaveCount(1)
        ->and($this->waits->getArrayCopy())->toBe([]);
})->with([0, '0']);

it('rejects an invalid max_retry_duration', function (mixed $value): void {
    config()->set('laravel-zendesk.max_retry_duration', $value);
    Http::fake();

    expect(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'))
        ->toThrow(ConfigurationException::class, 'Invalid Zendesk maximum retry duration');
    Http::assertNothingSent();
})->with([-1, 'abc', '1.5', true]);

it('sends a write once after any failure', function (string $method, int|string $failure, string $exception): void {
    Http::fake(['*' => pushZendeskFailure(Http::sequence(), $failure, ['Retry-After' => '1'])->push(['ticket' => ['id' => 42]])]);

    expect(fn () => zendeskRunner()->send('write', $method, 'tickets/42.json', ['json' => ['ticket' => []]]))->toThrow($exception);

    expect(zendeskApiRequests())->toHaveCount(1)
        ->and($this->waits->getArrayCopy())->toBe([]);
})->with(['POST', 'PUT', 'PATCH', 'DELETE'])->with([
    'connection failure' => ['connection', ConnectionException::class],
    '408' => [408, ApiException::class],
    '429' => [429, RateLimitedException::class],
    '500' => [500, ServerException::class],
    '503' => [503, ServerException::class],
]);

it('resends a write once with a new token after a 401', function (): void {
    useClientCredentials();
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-2'),
        '*/api/v2/*' => Http::sequence()->push(['error' => 'Couldn\'t authenticate you'], 401)->push(['ticket' => ['id' => 42]], 201),
    ]);

    $response = zendeskRunner()->send('create ticket', 'POST', 'tickets.json', ['json' => ['ticket' => ['subject' => 'Help']]]);
    [$first, $second] = zendeskApiRequests();

    expect($response->status())->toBe(201)
        ->and(zendeskApiRequests())->toHaveCount(2)
        ->and(zendeskTokenEndpointRequests())->toBe(2)
        ->and($first->header('Authorization'))->toBe(['Bearer access-1'])
        ->and($second->header('Authorization'))->toBe(['Bearer access-2'])
        ->and($second->data())->toBe(['ticket' => ['subject' => 'Help']])
        ->and($this->waits->getArrayCopy())->toBe([]);
});

it('deletes the rejected token from the cache after a 401', function (): void {
    useClientCredentials();
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-2'),
        '*/api/v2/*' => Http::sequence()->push([], 401)->push(['ticket' => ['id' => 42]]),
    ]);
    $deleted = [];
    Event::listen(KeyForgotten::class, function (KeyForgotten $event) use (&$deleted): void {
        $deleted[] = $event->key;
    });

    zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json');
    $provider = app(ZendeskConnection::class)->tokenProvider();
    [, $second] = zendeskApiRequests();

    expect($deleted)->toBe([$provider->cacheKey()])
        ->and($second->header('Authorization'))->toBe(['Bearer access-2'])
        ->and(json_decode(Crypt::decryptString(Cache::get($provider->cacheKey())), true)['token'])->toBe('access-2');
});

it('keeps and resends with a fresh token another worker cached after a 401', function (): void {
    useClientCredentials();
    $provider = null;
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-unwanted'),
        '*/api/v2/*' => function () use (&$provider) {
            if (count(zendeskApiRequests()) === 0) {
                // While this request is under way, another worker stores a fresh token.
                $provider = app(ZendeskConnection::class)->tokenProvider();
                $entry = json_encode(['token' => 'access-2', 'expires_at' => now()->getTimestamp() + 1740]);
                Cache::put($provider->cacheKey(), Crypt::encryptString($entry), 1740);

                return Http::response(['error' => 'Couldn\'t authenticate you'], 401);
            }

            return Http::response(['ticket' => ['id' => 42]]);
        },
    ]);

    zendeskRunner()->send('update ticket', 'PUT', 'tickets/42.json', ['json' => []]);
    [$first, $second] = zendeskApiRequests();

    expect($first->header('Authorization'))->toBe(['Bearer access-1'])
        ->and($second->header('Authorization'))->toBe(['Bearer access-2'])
        ->and(zendeskTokenEndpointRequests())->toBe(1)
        ->and(json_decode(Crypt::decryptString(Cache::get($provider->cacheKey())), true)['token'])->toBe('access-2');
});

it('throws an AuthenticationException after a second 401', function (): void {
    useClientCredentials();
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-2', 'access-3'),
        '*/api/v2/*' => Http::response(['error' => 'Couldn\'t authenticate you'], 401),
    ]);

    $exception = $this->thrownBy(fn () => zendeskRunner()->send('update ticket', 'PUT', 'tickets/42.json', ['json' => []]));

    expect($exception)->toBeInstanceOf(AuthenticationException::class)
        ->and($exception->status())->toBe(401)
        ->and($exception->getMessage())->not->toContain('access-2')
        ->and(zendeskApiRequests())->toHaveCount(2)
        ->and(zendeskTokenEndpointRequests())->toBe(2);
});

it('refreshes the token of a configured token provider', function (): void {
    config()->set('laravel-zendesk.token_provider', RotatingTokenProvider::class);
    app()->singleton(RotatingTokenProvider::class);
    Http::fake(['*' => Http::sequence()->push([], 401)->push(['user' => ['id' => 1]])]);

    zendeskRunner()->send('find current user', 'GET', 'users/me.json');
    [$first, $second] = zendeskApiRequests();

    expect(app(RotatingTokenProvider::class)->forgotten)->toBe(1)
        ->and(app(RotatingTokenProvider::class)->rejected)->toBe(['rotating-token-0'])
        ->and($first->header('Authorization'))->toBe(['Bearer rotating-token-0'])
        ->and($second->header('Authorization'))->toBe(['Bearer rotating-token-1']);
});

it('does not resend when the token stays the same', function (?string $provider): void {
    config()->set('laravel-zendesk.token_provider', $provider);
    Http::fake(['*' => Http::sequence()->push([], 401)->push(['ticket' => ['id' => 42]], 201)]);

    expect(fn () => zendeskRunner()->send('create ticket', 'POST', 'tickets.json', ['json' => []]))
        ->toThrow(AuthenticationException::class);

    expect(zendeskApiRequests())->toHaveCount(1);
})->with([
    'fixed token' => [null],
    'provider returning the same token' => [RecordingTokenProvider::class],
]);

it('does not refresh after a 403', function (): void {
    useClientCredentials();
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-2'),
        '*/api/v2/*' => Http::sequence()->push(['error' => ['title' => 'Forbidden', 'message' => 'No access']], 403)->push(['ticket' => ['id' => 42]]),
    ]);

    $exception = $this->thrownBy(fn () => zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json'));

    expect($exception)->toBeInstanceOf(AuthenticationException::class)
        ->and($exception->errorCode())->toBe('Forbidden')
        ->and(zendeskApiRequests())->toHaveCount(1)
        ->and(zendeskTokenEndpointRequests())->toBe(1);
});

it('does not refresh without a token provider', function (bool $authenticated, array $config): void {
    config()->set('laravel-zendesk', ['subdomain' => 'example'] + $config);
    Http::fake(['*' => Http::sequence()->push([], 401)->push(['ticket' => ['id' => 42]])]);

    expect(fn () => @zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json', authenticated: $authenticated))
        ->toThrow(AuthenticationException::class);

    expect(zendeskApiRequests())->toHaveCount(1);
})->with([
    'anonymous' => [false, []],
    'api_token' => [true, ['auth' => 'api_token', 'username' => 'agent@example.com', 'token' => 'api-token']],
]);

it('refreshes the token inside withoutRetries()', function (): void {
    useClientCredentials();
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-2'),
        '*/api/v2/*' => Http::sequence()->push([], 401)->push(['ticket' => ['id' => 42]]),
    ]);

    $response = zendeskRunner()->withoutRetries(fn (RequestRunner $runner) => $runner->send('find ticket', 'GET', 'tickets/42.json'));

    expect($response->json('ticket.id'))->toBe(42)
        ->and(zendeskApiRequests()[1]->header('Authorization'))->toBe(['Bearer access-2']);
});

it('does not count the resend after a refresh as a retry', function (): void {
    useClientCredentials();
    Http::fake([
        '*/oauth/tokens' => zendeskTokenSequence('access-1', 'access-2'),
        '*/api/v2/*' => Http::sequence()->push([], 401)->push([], 503)->push([], 503)->push(['ticket' => ['id' => 42]]),
    ]);

    expect(zendeskRunner()->send('find ticket', 'GET', 'tickets/42.json')->json('ticket.id'))->toBe(42)
        ->and(zendeskApiRequests())->toHaveCount(4)
        ->and($this->waits->getArrayCopy())->toHaveCount(2);
});

it('does not retry reads inside withoutRetries()', function (): void {
    Http::fake(['*' => Http::sequence()->push([], 503)->push(['ticket' => ['id' => 42]])]);
    $runner = zendeskRunner();

    $exception = $this->thrownBy(fn () => $runner->withoutRetries(function (RequestRunner $inner) use ($runner) {
        expect($inner)->toBe($runner);

        return $inner->send('find ticket', 'GET', 'tickets/42.json');
    }));

    expect($exception)->toBeInstanceOf(ServerException::class)
        ->and(zendeskApiRequests())->toHaveCount(1);
});

it('returns the callback result and restores retries after withoutRetries()', function (): void {
    Http::fake(['*' => Http::sequence()->push(['ticket' => ['id' => 1]])->push([], 503)->push(['ticket' => ['id' => 2]])]);
    $runner = zendeskRunner();

    expect($runner->withoutRetries(fn (RequestRunner $runner) => $runner->send('find ticket', 'GET', 'tickets/1.json')->json('ticket.id')))->toBe(1)
        ->and($runner->send('find ticket', 'GET', 'tickets/2.json')->json('ticket.id'))->toBe(2)
        ->and(zendeskApiRequests())->toHaveCount(3);
});

it('restores retries when the withoutRetries() callback throws', function (): void {
    Http::fake(['*' => Http::sequence()->push([], 503)->push([], 503)->push(['ticket' => ['id' => 2]])]);
    $runner = zendeskRunner();

    expect(fn () => $runner->withoutRetries(fn (RequestRunner $runner) => $runner->send('find ticket', 'GET', 'tickets/1.json')))
        ->toThrow(ServerException::class);

    expect($runner->send('find ticket', 'GET', 'tickets/2.json')->json('ticket.id'))->toBe(2)
        ->and(zendeskApiRequests())->toHaveCount(3);
});

it('keeps retries off until the outer withoutRetries() call ends', function (): void {
    Http::fake(['*' => Http::sequence()->push([], 503)->push([], 503)->push(['ticket' => ['id' => 3]])]);
    $runner = zendeskRunner();
    $failures = 0;

    $runner->withoutRetries(function (RequestRunner $runner) use (&$failures): void {
        $runner->withoutRetries(fn () => null);

        try {
            $runner->send('find ticket', 'GET', 'tickets/1.json');
        } catch (ServerException) {
            $failures++;
        }

        try {
            $runner->withoutRetries(fn (RequestRunner $runner) => $runner->send('find ticket', 'GET', 'tickets/2.json'));
        } catch (ServerException) {
            $failures++;
        }
    });

    expect($failures)->toBe(2)
        ->and(zendeskApiRequests())->toHaveCount(2)
        ->and($runner->send('find ticket', 'GET', 'tickets/3.json')->json('ticket.id'))->toBe(3);
});

it('is registered as a scoped binding', function (): void {
    $runner = zendeskRunner();

    expect(zendeskRunner())->toBe($runner);

    app()->forgetScopedInstances();

    expect(zendeskRunner())->not->toBe($runner);
});
