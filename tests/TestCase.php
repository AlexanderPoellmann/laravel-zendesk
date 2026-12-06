<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\ZendeskServiceProvider;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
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
}
