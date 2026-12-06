<?php

namespace AlexanderPoellmann\LaravelZendesk\Support;

use AlexanderPoellmann\LaravelZendesk\Contracts\ControlsRetries;
use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory as ZendeskClientFactoryContract;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Zendesk\API\Exceptions\AuthException;
use Zendesk\API\HttpClient;
use Zendesk\API\Middleware\RetryHandler;

class ZendeskClientFactory implements ControlsRetries, ZendeskClientFactoryContract
{
    private ?HttpClient $anonymousClient = null;

    private ?HttpClient $authenticatedClient = null;

    private bool $retriesEnabled = true;

    public function anonymous(): HttpClient
    {
        return $this->anonymousClient ??= $this->makeClient();
    }

    public function authenticated(): HttpClient
    {
        if ($this->authenticatedClient instanceof HttpClient) {
            return $this->authenticatedClient;
        }

        $client = $this->makeClient();
        $method = strtolower(trim((string) $this->config('auth', 'auth', 'auto')));
        $username = $this->nullableString($this->config('username', 'username'));
        $token = $this->nullableString($this->config('token', 'token'));

        if ($method === 'auto') {
            $method = $username === null ? 'oauth' : 'basic';
        }

        try {
            match ($method) {
                'basic' => $this->setBasicAuthentication($client, $username, $token),
                'oauth' => $this->setOauthAuthentication($client, $token),
                default => throw ZendeskException::invalidAuthenticationMethod($method),
            };
        } catch (AuthException $exception) {
            throw ZendeskException::authenticationFailed($exception);
        }

        return $this->authenticatedClient = $client;
    }

    public function withoutRetries(Closure $callback): mixed
    {
        $previous = $this->retriesEnabled;
        $this->retriesEnabled = false;

        try {
            return $callback();
        } finally {
            $this->retriesEnabled = $previous;
        }
    }

    private function makeClient(): HttpClient
    {
        $subdomain = $this->nullableString($this->config('subdomain', 'subdomain'));

        if ($subdomain === null) {
            throw ZendeskException::missingConfiguration('subdomain');
        }

        // Upstream defaults: connection errors and 408/419/504, at most 2 retries.
        $retries = new RetryHandler;
        $shouldRetry = $retries->shouldRetryRequest();

        $handler = HandlerStack::create();
        $handler->push(Middleware::retry(
            // Only reads are retried. A connection error can be a response
            // timeout after Zendesk already processed the request, so a
            // retried write could create a second ticket or comment.
            fn (int $attempts, RequestInterface $request, ?ResponseInterface $response = null, mixed $exception = null): bool => $this->retriesEnabled
                && in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)
                && $shouldRetry($attempts, $request, $response, $exception),
            $retries->delay(),
        ), 'retry_handler');

        $guzzle = new GuzzleClient([
            'handler' => $handler,
            'connect_timeout' => (float) $this->config('connect_timeout', null, 5),
            'timeout' => (float) $this->config('timeout', null, 30),
        ]);

        return new HttpClient(
            subdomain: $subdomain,
            scheme: (string) $this->config('scheme', null, 'https'),
            hostname: (string) $this->config('hostname', null, 'zendesk.com'),
            port: (int) $this->config('port', null, 443),
            guzzle: $guzzle,
        );
    }

    private function setBasicAuthentication(HttpClient $client, ?string $username, ?string $token): void
    {
        if ($username === null) {
            throw ZendeskException::missingConfiguration('username');
        }

        if ($token === null) {
            throw ZendeskException::missingConfiguration('token');
        }

        $client->setAuth('basic', [
            'username' => $username,
            'token' => $token,
        ]);
    }

    private function setOauthAuthentication(HttpClient $client, ?string $token): void
    {
        if ($token === null) {
            throw ZendeskException::missingConfiguration('token');
        }

        $client->setAuth('oauth', ['token' => $token]);
    }

    private function config(string $key, ?string $legacyKey = null, mixed $default = null): mixed
    {
        $value = config("laravel-zendesk.{$key}");

        if ($value !== null && $value !== '') {
            return $value;
        }

        if ($legacyKey !== null) {
            $legacyValue = config("services.zendesk.{$legacyKey}");

            if ($legacyValue !== null && $legacyValue !== '') {
                return $legacyValue;
            }
        }

        return $default;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
