<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use AlexanderPoellmann\LaravelZendesk\Exceptions\ApiException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Closure;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException as HttpRequestException;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use JsonException;
use Spatie\LaravelData\Exceptions\CannotCreateData;
use TypeError;
use UnexpectedValueException;
use WeakMap;

/**
 * Sends every Zendesk API request: builds it from ZendeskConnection, retries reads, refreshes
 * a rejected OAuth token once, and turns every failure into one of the package's exceptions.
 *
 * Retries: GET and HEAD only, at most RetryPolicy::MAX_ATTEMPTS attempts, after a connection
 * failure, 408, 429 or 5xx, and none that would start with less than RetryPolicy::MIN_RETRY_SECONDS
 * of max_retry_duration left, counted from the start of the first attempt (the token request
 * inside it included). The first attempt gets the full timeout; each retry gets at most the time
 * left of max_retry_duration. Writes are sent once with the full timeout: after a lost response
 * Zendesk may already have processed them.
 *
 * 401 refresh: for every method, because Zendesk processed nothing. The token provider is told
 * which token was rejected and forgets it, and the request is resent once if token() then
 * returns a different one.
 *
 * Deadline: inside withTimeout(), no request goes past the deadline ZendeskConnection holds. A
 * first attempt, retry or resend with less than Deadline::MIN_REQUEST_SECONDS left is not sent and
 * throws a ConnectionException.
 *
 * Redirects are never followed (ZendeskConnection): a 3xx response is an ApiException.
 */
class RequestRunner
{
    private const array READ_METHODS = ['GET', 'HEAD'];

    private const array OPTIONS = ['query', 'json', 'body', 'content_type', 'headers'];

    private bool $retriesEnabled = true;

    private ?RetryPolicy $retries = null;

    /** @var WeakMap<Response, array{method: string, url: string, redact: list<string>}> */
    private WeakMap $sent;

    public function __construct(private readonly ZendeskConnection $connection)
    {
        $this->sent = new WeakMap;
    }

    /**
     * Send a request and return its 2xx response.
     *
     * Options: "query" for query parameters, "json" for a JSON body, or "body" with "content_type"
     * for a raw body such as an upload. "headers" adds headers to every attempt, replacing those of
     * the same name. $authenticated false sends no credentials. Query values are strings, numbers,
     * booleans (true as "1") or null (a bare key), encoded as Query::build() does.
     *
     * @param  string  $operation  What the caller does, for messages and logs, such as "find ticket".
     * @param  string  $path  A path relative to {origin}/api/v2/, such as "tickets/42.json".
     * @param  array{query?: array<string, mixed>, json?: array<array-key, mixed>, body?: string, content_type?: string, headers?: array<string, string>}  $options
     *
     * @throws InvalidArgumentException Invalid options, or a JSON body that cannot be encoded; nothing was sent.
     * @throws ApiException A status outside 2xx, as the subclass for that status.
     * @throws ConnectionException No response arrived, or the time limit of withTimeout() was used up.
     * @throws ZendeskException The token request or the configuration failed.
     */
    public function send(string $operation, string $method, string $path, array $options = [], bool $authenticated = true): Response
    {
        $method = strtoupper($method);
        self::validateOptions($options);
        self::assertEncodable($operation, $options);
        $url = $this->url($path, $options['query'] ?? []);
        $retryable = $this->retriesEnabled && in_array($method, self::READ_METHODS, true);
        $policy = $retryable ? $this->retryPolicy() : null;
        $refreshed = false;
        $attempt = 1;
        $startedAt = RetryPolicy::now();
        $deadline = $this->connection->deadline();
        // Seconds left for the current retry; null for the first attempt.
        $left = null;

        while (true) {
            $deadline?->assertTimeLeft($operation, $method, $url);
            $request = $authenticated ? $this->connection->authenticated() : $this->connection->anonymous();
            [$bearer, $redact] = self::credentials($request);

            if ($left !== null) {
                $request = RetryPolicy::limitTimeout($request, $left);
            }

            if ($deadline !== null) {
                // Getting the token may have used up the time.
                $deadline->assertTimeLeft($operation, $method, $url);
                $request = $deadline->limit($request);
            }

            try {
                $response = self::dispatch($request, $method, $url, $options);
            } catch (HttpConnectionException $exception) {
                $next = $policy?->waitBeforeRetry($attempt, null, $startedAt, $deadline);

                if ($next !== null) {
                    $left = $next;
                    $attempt++;

                    continue;
                }

                throw ErrorMapper::connectionFailure($operation, $method, $url, $exception, self::printedRequestBody($options, $redact), $redact);
            } catch (HttpRequestException $exception) {
                // Only when a transport error carried a response. The response is used, the exception
                // dropped: its trace holds the request with the credentials.
                $response = $exception->response;
            }

            if ($response->successful()) {
                $this->sent[$response] = ['method' => $method, 'url' => $url, 'redact' => $redact];

                return $response;
            }

            // The resend after a refresh is not a retry: it does not use up an attempt.
            if ($response->status() === 401 && ! $refreshed && $this->refreshToken($bearer)) {
                $refreshed = true;

                continue;
            }

            $next = $policy !== null && RetryPolicy::isRetryableStatus($response->status())
                ? $policy->waitBeforeRetry($attempt, $response, $startedAt, $deadline)
                : null;

            if ($next !== null) {
                $left = $next;
                $attempt++;

                continue;
            }

            throw ErrorMapper::response($operation, $method, $url, $response, $redact);
        }
    }

    /**
     * A required top-level key of a JSON object response, such as "ticket" of {"ticket": {…}}.
     *
     * @return array<array-key, mixed>
     *
     * @throws UnexpectedResponseException The body is not a JSON object, or the key is missing or not an object or list.
     */
    public function requireKey(#[\SensitiveParameter] Response $response, string $key, string $operation): array
    {
        ['method' => $method, 'url' => $url, 'redact' => $redact] = $this->describe($response);
        $body = $response->body();
        $json = ErrorMapper::decode($body);

        if (! is_array($json) || ! str_starts_with(ltrim($body), '{')) {
            throw UnexpectedResponseException::notJsonObject($operation, $method, $url, $response, $redact);
        }

        $value = $json[$key] ?? null;

        if ($value === null) {
            throw UnexpectedResponseException::missingKey($operation, $method, $url, $response, $key, $redact);
        }

        if (! is_array($value)) {
            throw UnexpectedResponseException::fromResponse($operation, $method, $url, $response, "with [{$key}] that is not a JSON object or array", $redact);
        }

        return $value;
    }

    /**
     * An UnexpectedResponseException for a 2xx response this runner sent, with its request and body.
     *
     * @param  string  $problem  What is wrong with the body, such as "with [meta.has_more] but without [meta.after_cursor]".
     */
    public function unexpected(#[\SensitiveParameter] Response $response, string $operation, string $problem): UnexpectedResponseException
    {
        ['method' => $method, 'url' => $url, 'redact' => $redact] = $this->describe($response);

        return UnexpectedResponseException::fromResponse($operation, $method, $url, $response, $problem, $redact);
    }

    /**
     * Build a response object from a 2xx response, such as TicketResponse::from($ticket).
     *
     * A body the object cannot be built from, such as a ticket without an ID or a field of the
     * wrong type, becomes an UnexpectedResponseException with the body; the mapping error is
     * chained as its previous exception.
     *
     * @template TData
     *
     * @param  Closure(): TData  $build
     * @return TData
     *
     * @throws UnexpectedResponseException
     */
    public function toData(#[\SensitiveParameter] Response $response, string $operation, #[\SensitiveParameter] Closure $build): mixed
    {
        try {
            return $build();
        } catch (CannotCreateData|TypeError|UnexpectedValueException $exception) {
            ['method' => $method, 'url' => $url, 'redact' => $redact] = $this->describe($response);

            throw UnexpectedResponseException::fromResponse($operation, $method, $url, $response, 'that does not fit the expected format', $redact, $exception);
        }
    }

    /**
     * Run the callback with read retries off; they come back on when it returns or throws.
     * Nested calls keep them off until the outer call ends. The 401 refresh still applies.
     *
     * @template TResult
     *
     * @param  Closure(static): TResult  $callback  Receives this runner.
     * @return TResult
     */
    public function withoutRetries(Closure $callback): mixed
    {
        $previous = $this->retriesEnabled;
        $this->retriesEnabled = false;

        try {
            return $callback($this);
        } finally {
            $this->retriesEnabled = $previous;
        }
    }

    /**
     * What print_r() and var_dump() show, also for a runner in the arguments of an exception's
     * trace: the sent responses are left out, because each is listed with the credentials of its
     * request and holds that request with its Authorization header. The connection shows its own
     * redacted __debugInfo(). Not covered: Symfony's dump(), which also lists the real properties.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'connection' => $this->connection,
            'retriesEnabled' => $this->retriesEnabled,
            'retries' => $this->retries,
        ];
    }

    /**
     * @param  array{query?: array<string, mixed>, json?: array<array-key, mixed>, body?: string, content_type?: string, headers?: array<string, string>}  $options
     */
    private static function dispatch(#[\SensitiveParameter] PendingRequest $request, string $method, string $url, array $options): Response
    {
        if (array_key_exists('headers', $options)) {
            $request = $request->replaceHeaders($options['headers']);
        }

        if (array_key_exists('body', $options)) {
            return $request->withBody($options['body'], $options['content_type'] ?? '')->send($method, $url);
        }

        return $request->send($method, $url, array_key_exists('json', $options) ? ['json' => $options['json']] : []);
    }

    /**
     * Whether a new token was obtained after a 401: only providers that can refresh return one.
     */
    private function refreshToken(#[\SensitiveParameter] ?string $rejected): bool
    {
        if ($rejected === null) {
            return false;
        }

        $provider = $this->connection->tokenProvider();

        if ($provider === null) {
            return false;
        }

        $provider->forget($rejected);

        return $provider->token() !== $rejected;
    }

    /**
     * The Bearer token sent, and every credential value to keep out of messages.
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private static function credentials(#[\SensitiveParameter] PendingRequest $request): array
    {
        $options = $request->getOptions();
        $authorization = $options['headers']['Authorization'] ?? null;
        $bearer = null;
        $redact = [];

        if (is_string($authorization) && $authorization !== '') {
            $redact[] = $authorization;

            if (str_starts_with($authorization, 'Bearer ')) {
                $bearer = substr($authorization, 7);
                $redact[] = $bearer;
            }
        }

        $basic = $options['auth'] ?? null;

        if (is_array($basic) && is_string($basic[0] ?? null) && is_string($basic[1] ?? null)) {
            $redact[] = $basic[1];
            $redact[] = base64_encode($basic[0].':'.$basic[1]);
        }

        return [$bearer, $redact];
    }

    /**
     * @param  array{json?: array<array-key, mixed>, body?: string, content_type?: string}  $options
     * @param  list<string>  $redact
     */
    private static function printedRequestBody(array $options, #[\SensitiveParameter] array $redact): ?string
    {
        if (array_key_exists('body', $options)) {
            return ErrorMapper::body($options['body'], $options['content_type'] ?? null, $redact);
        }

        if (! array_key_exists('json', $options)) {
            return null;
        }

        $json = json_encode($options['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '[unencodable JSON body]' : ErrorMapper::body($json, 'application/json', $redact);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function url(string $path, array $query): string
    {
        if (str_contains($path, '://') || str_starts_with($path, '//')) {
            throw new InvalidArgumentException("The Zendesk API path [{$path}] must be relative to /api/v2/.");
        }

        $url = $this->connection->apiUrl($path);

        if ($query === []) {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').Query::build($query);
    }

    /**
     * @return array{method: string, url: string, redact: list<string>}
     */
    private function describe(#[\SensitiveParameter] Response $response): array
    {
        if (isset($this->sent[$response])) {
            return $this->sent[$response];
        }

        $request = $response->transferStats?->getRequest();

        return [
            'method' => $request?->getMethod() ?? 'UNKNOWN',
            'url' => $request === null ? '[unknown URL]' : (string) $request->getUri(),
            'redact' => [],
        ];
    }

    private function retryPolicy(): RetryPolicy
    {
        return $this->retries ??= new RetryPolicy($this->connection->maxRetryWait(), $this->connection->maxRetryDuration());
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    private static function validateOptions(array $options): void
    {
        $unknown = array_diff(array_keys($options), self::OPTIONS);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown Zendesk request options ['.implode(', ', $unknown).']. Use '.implode(', ', self::OPTIONS).'.');
        }

        if (array_key_exists('json', $options) && array_key_exists('body', $options)) {
            throw new InvalidArgumentException('A Zendesk request takes either a [json] or a raw [body], not both.');
        }

        if (array_key_exists('body', $options) !== array_key_exists('content_type', $options)) {
            throw new InvalidArgumentException('A raw Zendesk request [body] needs a [content_type], and only a raw body takes one.');
        }

        if (array_key_exists('headers', $options)) {
            self::validateHeaders($options['headers']);
        }
    }

    /**
     * Refuse a JSON body that Guzzle could not encode, such as text that is not valid UTF-8 or
     * NAN. Guzzle would only fail with the credentials already attached, and its exception's trace
     * would hold them. Encoded with Guzzle's flags (0) and only as a check: the array itself is
     * sent, so the request and what Http::fake() sees stay the same.
     *
     * @param  array<array-key, mixed>  $options
     */
    private static function assertEncodable(string $operation, array $options): void
    {
        if (! array_key_exists('json', $options)) {
            return;
        }

        try {
            json_encode($options['json'], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("The JSON body of the Zendesk operation [{$operation}] cannot be encoded: {$exception->getMessage()}.", previous: $exception);
        }
    }

    /**
     * Names and values as HTTP allows them. Credentials come from ZendeskConnection only, so they
     * stay known and out of messages.
     */
    private static function validateHeaders(mixed $headers): void
    {
        if (! is_array($headers)) {
            throw new InvalidArgumentException('The Zendesk request [headers] must be an array of names and values, '.get_debug_type($headers).' given.');
        }

        foreach ($headers as $name => $value) {
            if (! is_string($name) || preg_match('/^[a-zA-Z0-9!#$%&\'*+.^_`|~-]+$/D', $name) !== 1) {
                throw new InvalidArgumentException("Invalid name of a Zendesk request header: [{$name}].");
            }

            if (strtolower($name) === 'authorization') {
                throw new InvalidArgumentException('The Zendesk request [headers] cannot set Authorization: the configured credentials are sent.');
            }

            if (! is_string($value) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException("The Zendesk request header [{$name}] must be a string without control characters.");
            }
        }
    }
}
