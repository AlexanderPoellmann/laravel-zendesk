<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

use AlexanderPoellmann\LaravelZendesk\Http\ErrorMapper;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Zendesk answered with a status outside 2xx.
 *
 * Subclasses name the common cases; any other status is an ApiException itself.
 */
class ApiException extends ZendeskException
{
    protected int $status = 0;

    protected ?string $errorCode = null;

    /** @var array<array-key, mixed> */
    protected array $details = [];

    protected ?string $requestId = null;

    protected ?int $retryAfter = null;

    protected string $responseBody = '';

    /**
     * An API response. The message shows the body within ErrorMapper's limits; responseBody() keeps it whole.
     *
     * @param  list<string>  $redact  Credentials sent with the request, never printed.
     */
    public static function fromResponse(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        #[\SensitiveParameter] array $redact = [],
        ?Throwable $previous = null,
    ): static {
        $body = $response->body();
        $json = ErrorMapper::decode($body);
        $errorCode = ErrorMapper::errorCode($json, $redact);
        $requestId = ErrorMapper::requestId($response, $redact);
        $printed = ErrorMapper::body($body, $response->header('Content-Type'), $redact);

        $message = self::headline($operation, $method, $url, $response, $errorCode, $requestId).': '.$printed;

        $exception = new static(ErrorMapper::redact($message, $redact), $response->status(), $previous);
        $exception->forRequest($operation, $method, $url);
        $exception->status = $response->status();
        $exception->errorCode = $errorCode;
        $exception->details = ErrorMapper::details($json);
        $exception->requestId = $requestId;
        $exception->retryAfter = ErrorMapper::retryAfter($response);
        $exception->responseBody = $body;

        return $exception;
    }

    /**
     * A token endpoint response: only Zendesk's error and error_description, already sanitised,
     * no body and no chained exception, because the request holds the client secret.
     *
     * @param  list<string>  $redact  The client secret.
     */
    public static function fromTokenResponse(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        #[\SensitiveParameter] array $redact,
        ?string $error,
        ?string $description,
    ): static {
        $requestId = ErrorMapper::requestId($response, $redact);
        $message = self::headline($operation, $method, $url, $response, $error, $requestId);

        if ($description !== null) {
            $message .= ': '.$description;
        }

        $exception = new static($message, $response->status());
        $exception->forRequest($operation, $method, $url);
        $exception->status = $response->status();
        $exception->errorCode = $error;
        $exception->requestId = $requestId;
        $exception->retryAfter = ErrorMapper::retryAfter($response);

        return $exception;
    }

    /** The HTTP status code. */
    public function status(): int
    {
        return $this->status;
    }

    /** Zendesk's error identifier, such as "RecordInvalid" or "invalid_client". */
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * Zendesk's "details" or "errors", such as the invalid fields of a RecordInvalid error.
     *
     * @return array<array-key, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    /** The X-Zendesk-Request-Id header, for Zendesk support. */
    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /** Seconds to wait from the Retry-After header, never negative. */
    public function retryAfter(): ?int
    {
        return $this->retryAfter;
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
            'error_code' => $this->errorCode,
            'request_id' => $this->requestId,
            'retry_after' => $this->retryAfter,
        ];
    }

    /** "Zendesk operation [x] failed: GET https://… returned 404 Not Found (RecordNotFound) [request abc]" */
    protected static function headline(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        ?string $errorCode,
        ?string $requestId,
    ): string {
        $reason = ErrorMapper::text($response->reason());

        return sprintf('Zendesk operation [%s] failed: %s %s returned %d', $operation, strtoupper($method), $url, $response->status())
            .($reason === null ? '' : " {$reason}")
            .($errorCode === null ? '' : " ({$errorCode})")
            .($requestId === null ? '' : " [request {$requestId}]");
    }
}
