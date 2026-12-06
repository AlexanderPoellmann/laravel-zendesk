<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\ZendeskServiceProvider;
use ArrayObject;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\TestCase as Orchestra;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Throwable;

abstract class TestCase extends Orchestra
{
    protected array $zendeskHistory = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [LaravelDataServiceProvider::class, ZendeskServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('services.zendesk', []);
        $app['config']->set('laravel-zendesk', [
            'subdomain' => 'example',
            'username' => 'agent@example.com',
            'token' => 'test-token',
            'auth' => 'auto',
            'scheme' => 'https',
            'hostname' => 'zendesk.com',
            'port' => 443,
            'connect_timeout' => 5,
            'timeout' => 30,
        ]);
    }

    /** @param array<int, array|ResponseInterface|Throwable> $responses */
    protected function fakeZendesk(array $responses, bool $authenticated = true): void
    {
        $this->zendeskHistory = [];
        $handler = new MockHandler(array_map(
            static fn (array|ResponseInterface|Throwable $response) => is_array($response)
                ? new Response(200, ['Content-Type' => 'application/json'], json_encode($response, JSON_THROW_ON_ERROR))
                : $response,
            $responses,
        ));

        $factory = $this->app->make(ZendeskClientFactory::class);
        $clients = [$factory->anonymous()];

        if ($authenticated) {
            $clients[] = $factory->authenticated();
        }

        foreach ($clients as $client) {
            $stack = $client->guzzle->getConfig('handler');
            $stack->setHandler($handler);
            $stack->push(Middleware::history($this->zendeskHistory));
        }
    }

    protected function assertZendeskRequest(
        string $method,
        string $path,
        bool $authenticated = true,
        ?array $payload = null,
    ): RequestInterface {
        $this->assertCount(1, $this->zendeskHistory);
        $request = $this->zendeskHistory[0]['request'];

        $this->assertSame($method, $request->getMethod());
        $this->assertSame('example.zendesk.com', $request->getUri()->getHost());
        $this->assertSame('/api/v2/'.$path, $request->getUri()->getPath());
        $this->assertSame(
            $authenticated ? 'Basic '.base64_encode('agent@example.com/token:test-token') : '',
            $request->getHeaderLine('Authorization'),
        );

        if ($payload !== null) {
            $this->assertSame($payload, json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));
        }

        return $request;
    }

    /**
     * A faked connection failure with a cURL error number in the Guzzle handler context,
     * as the cURL handler reports it. Push it to an Http::sequence() or return it from Http::fake().
     *
     * @return Closure(Request): PromiseInterface
     */
    public static function zendeskCurlFailure(int $errno, ?string $message = null): Closure
    {
        return static fn (Request $request): PromiseInterface => Create::rejectionFor(new ConnectException(
            $message ?? "cURL error {$errno}: failure (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$request->url()}",
            $request->toPsrRequest(),
            null,
            ['errno' => $errno],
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
