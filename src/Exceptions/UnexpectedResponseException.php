<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

use AlexanderPoellmann\LaravelZendesk\Http\ErrorMapper;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Zendesk answered with 2xx, but the body is not what the operation needs.
 */
class UnexpectedResponseException extends ZendeskException
{
    protected int $status = 0;

    protected ?string $requestId = null;

    protected string $responseBody = '';

    /**
     * @param  string  $problem  What is wrong with the body, such as "without [ticket]".
     * @param  list<string>  $redact  Credentials sent with the request, never printed.
     * @param  Throwable|null  $previous  Why the body could not be used, such as a mapping error.
     */
    public static function fromResponse(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        string $problem,
        #[\SensitiveParameter] array $redact = [],
        ?Throwable $previous = null,
    ): static {
        $body = $response->body();
        $requestId = ErrorMapper::requestId($response, $redact);
        $message = self::headline($operation, $method, $url, $response, $requestId)
            ." {$problem}: ".ErrorMapper::body($body, $response->header('Content-Type'), $redact);

        $exception = new static(ErrorMapper::redact($message, $redact), $response->status(), $previous);
        $exception->forRequest($operation, $method, $url);
        $exception->status = $response->status();
        $exception->requestId = $requestId;
        $exception->responseBody = $body;

        return $exception;
    }

    /**
     * @param  list<string>  $redact
     */
    public static function missingKey(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        string $key,
        #[\SensitiveParameter] array $redact = [],
    ): static {
        return static::fromResponse($operation, $method, $url, $response, "without [{$key}]", $redact);
    }

    /**
     * @param  list<string>  $redact
     */
    public static function notJsonObject(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        #[\SensitiveParameter] array $redact = [],
    ): static {
        return static::fromResponse($operation, $method, $url, $response, 'that is not a JSON object', $redact);
    }

    /**
     * A token endpoint response without a usable access token: never with its body, which may hold a token.
     */
    public static function tokenResponseWithout(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        string $key,
    ): static {
        $requestId = ErrorMapper::requestId($response);
        $exception = new static(self::headline($operation, $method, $url, $response, $requestId)." without [{$key}]", $response->status());
        $exception->forRequest($operation, $method, $url);
        $exception->status = $response->status();
        $exception->requestId = $requestId;

        return $exception;
    }

    /** The HTTP status code. */
    public function status(): int
    {
        return $this->status;
    }

    /** The X-Zendesk-Request-Id header, for Zendesk support. */
    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /** The full response body; empty for the token endpoint, whose responses are never kept. */
    public function responseBody(): string
    {
        return $this->responseBody;
    }

    protected function additionalContext(): array
    {
        return [
            'status' => $this->status,
            'request_id' => $this->requestId,
        ];
    }

    private static function headline(string $operation, string $method, string $url, #[\SensitiveParameter] Response $response, ?string $requestId): string
    {
        $reason = ErrorMapper::text($response->reason());

        return sprintf('Zendesk operation [%s] failed: %s %s returned %d', $operation, strtoupper($method), $url, $response->status())
            .($reason === null ? '' : " {$reason}")
            .($requestId === null ? '' : " [request {$requestId}]");
    }
}
