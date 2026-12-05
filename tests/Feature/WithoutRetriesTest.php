<?php

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Zendesk;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Zendesk\API\HttpClient;

/** A response timeout: Zendesk may have processed the request, but no answer arrived. */
function lostResponse(): ConnectException
{
    return new ConnectException('Operation timed out', new Request('POST', 'https://example.zendesk.com/api/v2/tickets.json'));
}

it('retries a lost response by default', function (): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42]]]);

    expect(zendesk()->createTicket('Help', 'Body')->id)->toBe(42)
        ->and($this->zendeskHistory)->toHaveCount(2);
});

it('does not retry a timeout status code', function (int $status): void {
    $this->fakeZendesk([new Response($status), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->createTicket('Help', 'Body'))->toThrow(ZendeskException::class);
    expect($this->zendeskHistory)->toHaveCount(1);
})->with([408, 419, 504]);

it('keeps the upstream name of the retry middleware', function (bool $authenticated): void {
    $client = $authenticated ? zendesk()->authenticatedClient() : zendesk()->anonymousClient();

    expect((string) $client->guzzle->getConfig('handler'))->toContain("Name: 'retry_handler'");
})->with(['anonymous client' => false, 'authenticated client' => true]);

it('sends a state-changing request only once inside withoutRetries', function (Closure $operation, string $path): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42], 'request' => ['id' => 42]]]);

    expect(fn () => zendesk()->withoutRetries($operation))->toThrow(ZendeskException::class);
    expect($this->zendeskHistory)->toHaveCount(1)
        ->and($this->zendeskHistory[0]['request']->getUri()->getPath())->toBe("/api/v2/{$path}");
})->with([
    'authenticated ticket' => [fn (Zendesk $zendesk) => $zendesk->createTicket('Help', 'Body'), 'tickets.json'],
    'anonymous request' => [fn (Zendesk $zendesk) => $zendesk->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body'), 'requests.json'],
]);

it('passes the instance whose retries are switched off to the callback', function (): void {
    $zendesk = zendesk();

    expect($zendesk->withoutRetries(fn (Zendesk $received): Zendesk => $received))->toBe($zendesk);
});

it('returns the result and restores retries afterwards', function (bool $callbackThrows): void {
    $this->fakeZendesk([['ticket' => ['id' => 41]], lostResponse(), ['ticket' => ['id' => 42]]]);

    if ($callbackThrows) {
        expect(fn () => zendesk()->withoutRetries(function (): never {
            zendesk()->findTicket(41);

            throw new RuntimeException('Callback failed');
        }))->toThrow(RuntimeException::class, 'Callback failed');
    } else {
        expect(zendesk()->withoutRetries(fn () => zendesk()->findTicket(41)->id))->toBe(41);
    }

    expect(zendesk()->createTicket('Help', 'Body')->id)->toBe(42)
        ->and($this->zendeskHistory)->toHaveCount(3);
})->with(['callback returns' => false, 'callback throws' => true]);

it('keeps retries off in nested calls until the outer call ends', function (): void {
    $this->fakeZendesk([lostResponse(), ['ticket' => ['id' => 42]]]);

    expect(fn () => zendesk()->withoutRetries(function (): void {
        zendesk()->withoutRetries(fn () => null);
        zendesk()->createTicket('Help', 'Body');
    }))->toThrow(ZendeskException::class);
    expect($this->zendeskHistory)->toHaveCount(1);
});

it('works without authenticated credentials', function (): void {
    config()->set('laravel-zendesk.token', null);
    $this->fakeZendesk([lostResponse(), ['request' => ['id' => 42]]], authenticated: false);

    expect(fn () => zendesk()->withoutRetries(
        fn () => zendesk()->createAnonymousRequest('John', 'Doe', 'john@example.com', 'support@example.com', 'Help', 'Body'),
    ))->toThrow(ZendeskException::class, 'create anonymous request');
    expect($this->zendeskHistory)->toHaveCount(1);
});

it('refuses to run with a replacement client factory that cannot control retries', function (): void {
    $factory = new class($this->app->make(ZendeskClientFactory::class)) implements ZendeskClientFactory
    {
        public function __construct(private ZendeskClientFactory $inner) {}

        public function anonymous(): HttpClient
        {
            return $this->inner->anonymous();
        }

        public function authenticated(): HttpClient
        {
            return $this->inner->authenticated();
        }
    };
    $called = false;

    expect(fn () => $this->app->make(Zendesk::class, ['clients' => $factory])->withoutRetries(function () use (&$called): void {
        $called = true;
    }))->toThrow(ZendeskException::class, 'does not implement ControlsRetries');
    expect($called)->toBeFalse();
});
