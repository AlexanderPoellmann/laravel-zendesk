<?php

use AlexanderPoellmann\LaravelZendesk\Auth\ClientCredentialsTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Tests\Fixtures\RotatingTokenProvider;
use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('cache.default', 'array');
    // Time passes only where a test says so: in faked responses and in faked waits.
    $this->freezeTime();
    $this->waits = $this->fakeZendeskWaits();
    Sleep::syncWithCarbon();
    $this->sent = new ArrayObject;
});

/**
 * Answer each request with the next [milliseconds it takes, response], and record its path with
 * the timeout and connect timeout it was sent with. A response is a status code (a token or a
 * ticket for 200) or 'lost' for a timeout.
 *
 * @param  list<array{0: int, 1: int|string, 2?: array<string, string>}>  $steps
 */
function fakeSlowZendesk(TestCase $test, array $steps): void
{
    Http::fake(function (Request $request, array $options) use ($test, &$steps) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $test->sent->append([str_replace('/api/v2/', '', $path), $options['timeout'], $options['connect_timeout']]);

        if ($steps === []) {
            throw new LogicException("Unexpected request to {$path}.");
        }

        [$milliseconds, $result] = $step = array_shift($steps);
        $test->travel($milliseconds)->milliseconds();

        return match (true) {
            $result === 'lost' => TestCase::zendeskCurlFailure(28)($request),
            $result !== 200 => Http::response(['error' => 'Failed'], $result, $step[2] ?? []),
            $path === '/oauth/tokens' => Http::response(['access_token' => 'access-'.count($test->sent), 'expires_in' => 1800]),
            default => Http::response(['ticket' => ['id' => 42], 'request' => ['id' => 7]]),
        };
    });
}

function useClientCredentialsWithTimeout(): void
{
    config()->set('laravel-zendesk.auth', 'client_credentials');
    config()->set('laravel-zendesk.client_id', 'client-id');
    config()->set('laravel-zendesk.client_secret', 'client-secret-value');
}

it('gives a request the time left as its timeout', function (Closure $operation, string $path): void {
    fakeSlowZendesk($this, [[0, 200]]);

    zendesk()->withTimeout(3, $operation);

    expect($this->sent->getArrayCopy())->toBe([[$path, 3.0, 3.0]]);
})->with([
    'read' => [fn (Zendesk $zendesk) => $zendesk->tickets()->find(42), 'tickets/42.json'],
    'write' => [fn (Zendesk $zendesk) => $zendesk->tickets()->update(42, ['status' => 'open']), 'tickets/42.json'],
    'anonymous request' => [fn (Zendesk $zendesk) => $zendesk->requests()->createAnonymous(new AnonymousRequestData(new AnonymousRequesterData('John', 'Doe', 'john@example.com'), null, 'Help', 'Body')), 'requests.json'],
    'http()' => [fn (Zendesk $zendesk) => $zendesk->http()->get('tickets/42/tags.json'), 'tickets/42/tags.json'],
    'anonymousHttp()' => [fn (Zendesk $zendesk) => $zendesk->anonymousHttp()->get('locales.json'), 'locales.json'],
]);

it('can allow more time than the configured timeout, but keeps the connect timeout', function (): void {
    fakeSlowZendesk($this, [[0, 200]]);

    zendesk()->withTimeout(120, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42));

    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 120.0, 5.0]]);
});

it('shares the time between several calls', function (): void {
    fakeSlowZendesk($this, [[1500, 200], [2000, 200], [0, 200]]);

    zendesk()->withTimeout(5, function (Zendesk $zendesk): void {
        $zendesk->tickets()->find(42);
        $zendesk->tickets()->update(42, []);
        $zendesk->http()->get('tickets/42/tags.json');
    });

    expect($this->sent->getArrayCopy())->toBe([
        ['tickets/42.json', 5.0, 5.0],
        ['tickets/42.json', 3.5, 3.5],
        ['tickets/42/tags.json', 1.5, 1.5],
    ]);
});

it('keeps a token request and the request it is for within the time together', function (Closure $operation, string $path): void {
    useClientCredentialsWithTimeout();
    fakeSlowZendesk($this, [[3000, 200], [0, 200]]);

    zendesk()->withTimeout(5, $operation);

    expect($this->sent->getArrayCopy())->toBe([['/oauth/tokens', 5.0, 5.0], [$path, 2.0, 2.0]]);
})->with([
    'read' => [fn (Zendesk $zendesk) => $zendesk->tickets()->find(42), 'tickets/42.json'],
    'http()' => [fn (Zendesk $zendesk) => $zendesk->http()->get('tickets/42/tags.json'), 'tickets/42/tags.json'],
    'a request built by the connection' => [fn () => app(ZendeskConnection::class)->authenticated()->get('users/me.json'), 'users/me.json'],
]);

it('does not send the API request when the token request used up the time', function (): void {
    useClientCredentialsWithTimeout();
    fakeSlowZendesk($this, [[4950, 200]]);

    $exception = $this->thrownBy(fn () => zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Help', 'Body'))));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->operation())->toBe('create ticket')
        ->and($exception->outcomeUnknown())->toBeFalse()
        ->and($this->sent)->toHaveCount(1);
});

it('retries the token request only within the time', function (): void {
    useClientCredentialsWithTimeout();
    fakeSlowZendesk($this, [[1000, 503, ['Retry-After' => '1']], [1500, 503, ['Retry-After' => '1']]]);

    expect(fn () => zendesk()->withTimeout(4, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)))
        ->toThrow(ServerException::class, 'fetch access token');

    // 1 s + 1 s wait leaves 2 s. 3.5 s + 1 s wait is past the deadline: no third attempt.
    expect($this->sent->getArrayCopy())->toBe([['/oauth/tokens', 4.0, 4.0], ['/oauth/tokens', 2.0, 2.0]])
        ->and($this->waits->getArrayCopy())->toBe([1000]);
});

it('does not send a token request with less than 0.1 seconds left', function (Closure $fetch): void {
    useClientCredentialsWithTimeout();
    fakeSlowZendesk($this, []);

    $exception = $this->thrownBy(fn () => zendesk()->withTimeout(1, function () use ($fetch): void {
        $provider = app(ZendeskConnection::class)->tokenProvider();
        assert($provider instanceof ClientCredentialsTokenProvider);
        $this->travel(950)->milliseconds();
        $fetch($provider);
    }));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->outcomeUnknown())->toBeFalse()
        ->and($exception->getMessage())->toBe('Zendesk operation [fetch access token] failed: POST https://example.zendesk.com/oauth/tokens was not sent: the time limit of withTimeout() (1 s) was used up.')
        ->and($this->sent)->toHaveCount(0);
})->with([
    'token()' => [fn (ClientCredentialsTokenProvider $provider) => $provider->token()],
    'fetchFresh()' => [fn (ClientCredentialsTokenProvider $provider) => $provider->fetchFresh()],
]);

it('applies to fetchFresh() and to a provider resolved before the call', function (): void {
    useClientCredentialsWithTimeout();
    fakeSlowZendesk($this, [[0, 200], [0, 200], [0, 200]]);
    $provider = app(ZendeskConnection::class)->tokenProvider();
    assert($provider instanceof ClientCredentialsTokenProvider);

    zendesk()->withTimeout(2, fn () => $provider->fetchFresh());
    zendesk()->withTimeout(3, fn () => $provider->token());
    $provider->fetchFresh();

    expect($this->sent->getArrayCopy())->toBe([['/oauth/tokens', 2.0, 2.0], ['/oauth/tokens', 3.0, 3.0], ['/oauth/tokens', 30.0, 5.0]]);
});

it('stops retrying a read at the deadline', function (int|string $failure, string $exception): void {
    fakeSlowZendesk($this, [[1000, 503, ['Retry-After' => '1']], [2001, $failure, ['Retry-After' => '0']]]);

    expect(fn () => zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)))->toThrow($exception);

    // The retry starts with 3 s left. After it, 0.999 s are left: no third attempt, although max_retry_duration has time.
    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 5.0, 5.0], ['tickets/42.json', 3.0, 3.0]])
        ->and($this->waits->getArrayCopy())->toBe([1000]);
})->with([
    '503' => [503, ServerException::class],
    'timeout' => ['lost', ConnectionException::class],
]);

it('allows a retry with exactly one second left', function (): void {
    fakeSlowZendesk($this, [[3000, 503, ['Retry-After' => '1']], [0, 200]]);

    zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42));

    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 5.0, 5.0], ['tickets/42.json', 1.0, 1.0]]);
});

it('keeps max_retry_duration when it ends before the deadline', function (): void {
    fakeSlowZendesk($this, [[15000, 503, ['Retry-After' => '1']], [5000, 503, ['Retry-After' => '1']]]);

    expect(fn () => zendesk()->withTimeout(60, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)))->toThrow(ServerException::class);

    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 60.0, 5.0], ['tickets/42.json', 4.0, 5.0]]);
});

it('ends after the time limit in the worst case', function (): void {
    useClientCredentialsWithTimeout();
    $startedAt = now();
    // Every request uses its whole timeout.
    Http::fake(function (Request $request, array $options) {
        $this->travel((int) round($options['timeout'] * 1000))->milliseconds();

        return TestCase::zendeskCurlFailure(28)($request);
    });

    expect(fn () => zendesk()->withTimeout(5, function (Zendesk $zendesk): void {
        try {
            $zendesk->tickets()->find(42);
        } finally {
            $zendesk->tickets()->update(42, []);
        }
    }))->toThrow(ConnectionException::class, 'was not sent');

    expect((int) $startedAt->diffInMilliseconds(now()))->toBe(5000);
    // Only the token request: it used the whole 5 seconds.
    Http::assertSentCount(1);
});

it('resends after a 401 within the time left', function (): void {
    useClientCredentialsWithTimeout();
    fakeSlowZendesk($this, [[1000, 200], [1000, 401], [1000, 200], [0, 200]]);

    zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->update(42, []));

    expect($this->sent->getArrayCopy())->toBe([
        ['/oauth/tokens', 5.0, 5.0],
        ['tickets/42.json', 4.0, 4.0],
        ['/oauth/tokens', 3.0, 3.0],
        ['tickets/42.json', 2.0, 2.0],
    ]);
});

it('does not resend after a 401 with less than 0.1 seconds left', function (): void {
    config()->set('laravel-zendesk.token_provider', RotatingTokenProvider::class);
    app()->singleton(RotatingTokenProvider::class);
    fakeSlowZendesk($this, [[4901, 401]]);

    $exception = $this->thrownBy(fn () => zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->update(42, [])));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->operation())->toBe('update ticket')
        ->and($exception->outcomeUnknown())->toBeFalse()
        ->and($this->sent)->toHaveCount(1)
        ->and(app(RotatingTokenProvider::class)->rejected)->toBe(['rotating-token-0']);
});

it('still reports a rejected fixed token when the time is used up', function (): void {
    fakeSlowZendesk($this, [[5000, 401]]);

    expect(fn () => zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)))
        ->toThrow(AuthenticationException::class);
});

it('does not send a request with less than 0.1 seconds left', function (Closure $operation, string $name, ?string $method, string $path): void {
    fakeSlowZendesk($this, []);

    $exception = $this->thrownBy(fn () => zendesk()->withTimeout(2.5, function (Zendesk $zendesk) use ($operation): void {
        $this->travel(2401)->milliseconds();
        $operation($zendesk);
    }));

    $url = "https://example.zendesk.com/api/v2/{$path}";
    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->outcomeUnknown())->toBeFalse()
        ->and($exception->operation())->toBe($name)
        ->and($exception->getMessage())->toBe("Zendesk operation [{$name}] failed: ".ltrim("{$method} {$url}").' was not sent: the time limit of withTimeout() (2.5 s) was used up.')
        ->and($exception->context())->toBe(array_filter(['operation' => $name, 'method' => $method, 'url' => $url]))
        ->and($this->sent)->toHaveCount(0);
    Http::assertNothingSent();
})->with([
    'read' => [fn (Zendesk $zendesk) => $zendesk->tickets()->find(42), 'find ticket', 'GET', 'tickets/42.json'],
    'write' => [fn (Zendesk $zendesk) => $zendesk->tickets()->delete(42), 'delete ticket', 'DELETE', 'tickets/42.json'],
    'http()' => [fn (Zendesk $zendesk) => $zendesk->http()->get('tickets.json'), 'raw request', null, ''],
    'anonymousHttp()' => [fn (Zendesk $zendesk) => $zendesk->anonymousHttp()->get('tickets.json'), 'raw request', null, ''],
]);

it('sends a request with exactly 0.1 seconds left', function (): void {
    fakeSlowZendesk($this, [[0, 200]]);

    zendesk()->withTimeout(1, function (Zendesk $zendesk): void {
        $this->travel(900)->milliseconds();
        $zendesk->tickets()->find(42);
    });

    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 0.1, 0.1]]);
});

it('leaves the outcome of a write that timed out at the deadline unknown', function (): void {
    fakeSlowZendesk($this, [[5000, 'lost']]);

    $exception = $this->thrownBy(fn () => zendesk()->withTimeout(5, fn (Zendesk $zendesk) => $zendesk->tickets()->create(new TicketData('Help', 'Body'))));

    expect($exception)->toBeInstanceOf(ConnectionException::class)
        ->and($exception->outcomeUnknown())->toBeTrue()
        ->and($this->sent)->toHaveCount(1);
});

it('combines with withoutRetries() in both orders', function (Closure $run): void {
    fakeSlowZendesk($this, [[0, 503]]);

    expect(fn () => $run(zendesk(), fn (Zendesk $zendesk) => $zendesk->tickets()->find(42)))->toThrow(ServerException::class);

    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 4.0, 4.0]]);
})->with([
    'withTimeout outside' => [fn (Zendesk $zendesk, Closure $call) => $zendesk->withTimeout(4, fn (Zendesk $zendesk) => $zendesk->withoutRetries($call))],
    'withoutRetries outside' => [fn (Zendesk $zendesk, Closure $call) => $zendesk->withoutRetries(fn (Zendesk $zendesk) => $zendesk->withTimeout(4, $call))],
]);

it('keeps the earlier deadline in nested calls and restores the outer one', function (): void {
    fakeSlowZendesk($this, [[500, 200], [500, 200], [0, 200]]);

    zendesk()->withTimeout(4, function (Zendesk $zendesk): void {
        $zendesk->withTimeout(2, fn () => $zendesk->tickets()->find(42));
        $zendesk->withTimeout(60, fn () => $zendesk->tickets()->find(42));
        $zendesk->tickets()->find(42);
    });

    expect(array_column($this->sent->getArrayCopy(), 1))->toBe([2.0, 3.5, 3.0]);
});

it('restores the configured timeouts after the callback', function (bool $callbackThrows): void {
    fakeSlowZendesk($this, [[0, 200], [0, 200]]);
    $zendesk = zendesk();

    $callback = function (Zendesk $zendesk) use ($callbackThrows): int {
        $id = $zendesk->tickets()->find(42)->id;

        return $callbackThrows ? throw new RuntimeException('Callback failed') : $id;
    };

    $callbackThrows
        ? expect(fn () => $zendesk->withTimeout(2, $callback))->toThrow(RuntimeException::class, 'Callback failed')
        : expect($zendesk->withTimeout(2, $callback))->toBe(42);

    $this->travel(10)->seconds();
    $zendesk->tickets()->find(42);

    expect($this->sent->getArrayCopy())->toBe([['tickets/42.json', 2.0, 2.0], ['tickets/42.json', 30.0, 5.0]]);
})->with(['callback returns' => false, 'callback throws' => true]);

it('passes the Zendesk instance to the callback', function (): void {
    $zendesk = zendesk();

    expect($zendesk->withTimeout(1, fn (Zendesk $received): Zendesk => $received))->toBe($zendesk);
});

it('rejects an invalid number of seconds without running the callback', function (float $seconds): void {
    $ran = false;

    expect(function () use ($seconds, &$ran): void {
        zendesk()->withTimeout($seconds, function () use (&$ran): void {
            $ran = true;
        });
    })->toThrow(InvalidArgumentException::class, 'at least 0.1 seconds');

    expect($ran)->toBeFalse();
})->with([0.0, -1.0, 0.099, INF, NAN]);

it('keeps a very long limit within what cURL can take', function (): void {
    fakeSlowZendesk($this, [[0, 200]]);

    zendesk()->withTimeout(PHP_FLOAT_MAX, fn (Zendesk $zendesk) => $zendesk->tickets()->find(42));

    expect($this->sent[0][1] * 1000)->toBeGreaterThan(0)->toBeLessThan(2 ** 31);
});

it('limits the requests of a customised connection, and keeps shorter timeouts', function (int $timeout, float $expected): void {
    app()->scoped(ZendeskConnection::class, fn ($app) => new class($app, $app['config'], $timeout) extends ZendeskConnection
    {
        public function __construct($container, $config, private int $seconds)
        {
            parent::__construct($container, $config);
        }

        public function anonymous(): PendingRequest
        {
            return parent::anonymous()->timeout($this->seconds);
        }
    });
    fakeSlowZendesk($this, [[0, 200], [0, 200]]);

    zendesk()->withTimeout(5, function (Zendesk $zendesk): void {
        $zendesk->tickets()->find(42);
        $zendesk->anonymousHttp()->get('locales.json');
    });

    expect(array_column($this->sent->getArrayCopy(), 1))->toBe([$expected, $expected]);
})->with(['longer' => [60, 5.0], 'shorter' => [3, 3.0], 'none' => [0, 5.0]]);
