<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests;

use AlexanderPoellmann\LaravelZendesk\ZendeskServiceProvider;
use ArrayObject;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Throwable;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        // Retried reads wait between attempts; no test should actually sleep.
        Sleep::fake();
    }

    protected function getPackageProviders($app): array
    {
        return [LaravelDataServiceProvider::class, ZendeskServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('laravel-zendesk', [
            'subdomain' => 'example',
            'auth' => 'token',
            'token' => 'test-token',
            'scheme' => 'https',
            'hostname' => 'zendesk.com',
            'port' => null,
            'connect_timeout' => 5,
            'timeout' => 30,
        ]);
    }

    /**
     * Answer the Zendesk API requests, in order, with these responses; never the token endpoint.
     *
     * An array is a 200 JSON response. Anything else is pushed as is: Http::response(), or a
     * closure such as zendeskCurlFailure(). A request after the last response fails the test.
     *
     * @param  array<int, array<array-key, mixed>|PromiseInterface|Closure>  $responses
     */
    protected function fakeZendesk(array $responses): void
    {
        $sequence = Http::sequence();

        foreach ($responses as $response) {
            is_array($response) ? $sequence->push($response) : $sequence->pushResponse($response);
        }

        Http::fake(['*/api/v2/*' => $sequence]);
    }

    /**
     * The requests sent to the Zendesk API, in order.
     *
     * @return list<Request>
     */
    protected function zendeskRequests(): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/api/v2/'))
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    /**
     * Assert that exactly one API request was sent, and return it.
     *
     * @param  string  $path  Relative to /api/v2/, without the query string.
     * @param  array<array-key, mixed>|null  $payload  The decoded JSON body, if given.
     */
    protected function assertZendeskRequest(
        string $method,
        string $path,
        bool $authenticated = true,
        ?array $payload = null,
    ): Request {
        $requests = $this->zendeskRequests();
        $this->assertCount(1, $requests);
        $request = $requests[0];
        $uri = $request->toPsrRequest()->getUri();

        $this->assertSame($method, $request->method());
        $this->assertSame('https', $uri->getScheme());
        $this->assertSame('example.zendesk.com', $uri->getHost());
        $this->assertNull($uri->getPort());
        $this->assertSame('/api/v2/'.$path, $uri->getPath());
        $this->assertSame($authenticated ? ['Bearer test-token'] : [], $request->header('Authorization'));

        if ($payload !== null) {
            $this->assertSame($payload, json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR));
        }

        return $request;
    }

    /** The query string of a recorded request, percent-decoded. */
    protected static function zendeskQuery(Request $request): string
    {
        return rawurldecode($request->toPsrRequest()->getUri()->getQuery());
    }

    /**
     * A faked connection failure with the cURL error number at the start of the message, as the
     * cURL handler reports it. A custom message has to include the number itself. Push it to an
     * Http::sequence() or return it from Http::fake().
     *
     * @return Closure(Request): PromiseInterface
     */
    public static function zendeskCurlFailure(int $errno, ?string $message = null): Closure
    {
        return static fn (Request $request): PromiseInterface => Create::rejectionFor(new ConnectException(
            $message ?? "cURL error {$errno}: failure (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$request->url()}",
            $request->toPsrRequest(),
        ));
    }

    /**
     * Fake Sleep and collect the duration of every wait in milliseconds.
     *
     * @return ArrayObject<int, int>
     */
    protected function fakeZendeskWaits(): ArrayObject
    {
        $waits = new ArrayObject;
        Sleep::fake();
        Sleep::whenFakingSleep(static function ($duration) use ($waits): void {
            $waits->append((int) $duration->totalMilliseconds);
        });

        return $waits;
    }

    /** Run the callback and return what it threw; fail the test if it threw nothing. */
    public function thrownBy(Closure $callback): Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            return $exception;
        }

        $this->fail('Nothing was thrown.');
    }
}
