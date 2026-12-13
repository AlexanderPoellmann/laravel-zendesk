<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use AlexanderPoellmann\LaravelZendesk\Exceptions\ApiException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\AuthenticationException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\NotFoundException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\RateLimitedException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ServerException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnprocessableException;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Turns failed Zendesk responses and connection failures into the package's exceptions,
 * and keeps everything they print within fixed limits.
 *
 * @internal
 */
final class ErrorMapper
{
    /** Bodies in exception messages are cut to this many bytes. */
    public const int MAX_BODY_BYTES = 2048;

    /** Error codes, request IDs and transport messages are cut to this many characters. */
    private const int MAX_TEXT_LENGTH = 300;

    private const string REDACTED = '[redacted]';

    private const string HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    /**
     * The exception class for a non-2xx API response.
     *
     * @return class-string<ApiException>
     */
    public static function classFor(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => AuthenticationException::class,
            $status === 404 => NotFoundException::class,
            $status === 409 => ConflictException::class,
            $status === 400, $status === 422 => UnprocessableException::class,
            $status === 429 => RateLimitedException::class,
            $status >= 500 && $status <= 599 => ServerException::class,
            default => ApiException::class,
        };
    }

    /**
     * The exception class for a non-2xx response of the token endpoint: every 4xx that is not
     * retried rejects the client, so it becomes an AuthenticationException.
     *
     * @return class-string<ApiException>
     */
    public static function tokenClassFor(int $status): string
    {
        return match (true) {
            $status === 408 => ApiException::class,
            $status === 429 => RateLimitedException::class,
            $status >= 400 && $status <= 499 => AuthenticationException::class,
            $status >= 500 && $status <= 599 => ServerException::class,
            default => ApiException::class,
        };
    }

    /**
     * @param  list<string>  $redact  Credentials sent with the request, never printed.
     */
    public static function response(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        #[\SensitiveParameter] array $redact = [],
        ?Throwable $previous = null,
    ): ApiException {
        $class = self::classFor($response->status());

        return $class::fromResponse($operation, $method, $url, $response, $redact, $previous);
    }

    /**
     * A failed token endpoint response: no body and no chained exception, since its request
     * holds the client secret and its responses may hold a token.
     */
    public static function tokenResponse(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] Response $response,
        #[\SensitiveParameter] string $clientSecret,
    ): ApiException {
        $class = self::tokenClassFor($response->status());
        $json = self::decode($response->body());

        return $class::fromTokenResponse(
            $operation,
            $method,
            $url,
            $response,
            [$clientSecret],
            self::text(is_array($json) ? ($json['error'] ?? null) : null, [$clientSecret]),
            self::text(is_array($json) ? ($json['error_description'] ?? null) : null, [$clientSecret]),
        );
    }

    /**
     * A connection failure on the API: no chained exception, because the HTTP client exception's
     * trace holds the request options with the credentials. The cURL error number and the
     * sanitised transport message are kept.
     *
     * @param  string|null  $requestBody  The request body as printed, see RequestRunner::printedRequestBody().
     * @param  list<string>  $redact  Credentials sent with the request, never printed.
     */
    public static function connectionFailure(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] HttpConnectionException $exception,
        ?string $requestBody,
        #[\SensitiveParameter] array $redact = [],
    ): ConnectionException {
        return ConnectionException::fromTransportFailure(
            $operation,
            $method,
            $url,
            self::text($exception->getMessage(), $redact, 1000) ?? 'unknown transport error',
            self::curlError($exception),
            $requestBody === null ? null : self::redact($requestBody, $redact),
        );
    }

    /**
     * A connection failure on the token endpoint: no request body and no chained exception.
     */
    public static function tokenConnectionFailure(
        string $operation,
        string $method,
        string $url,
        #[\SensitiveParameter] HttpConnectionException $exception,
        #[\SensitiveParameter] string $clientSecret,
    ): ConnectionException {
        return ConnectionException::fromTransportFailure(
            $operation,
            $method,
            $url,
            self::text($exception->getMessage(), [$clientSecret], 1000) ?? 'unknown transport error',
            self::curlError($exception),
            null,
        );
    }

    /**
     * The cURL error number of a connection failure, from the Guzzle message, or null when the
     * message does not start with one.
     */
    public static function curlError(#[\SensitiveParameter] Throwable $exception): ?int
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof GuzzleConnectException) {
                // Guzzle 8 removed getHandlerContext(); Guzzle 7 and 8 start the message with the number.
                return preg_match('/^cURL error ([1-9]\d*):/', $current->getMessage(), $match) === 1
                    ? (int) $match[1]
                    : null;
            }
        }

        return null;
    }

    /**
     * Zendesk's error identifier from the shapes its API uses, or null.
     *
     *   {"error": "RecordInvalid", "description": "…", "details": {…}}
     *   {"error": {"title": "Forbidden", "message": "…"}}
     *   {"errors": [{"code": "…", "title": "…"}]}
     *
     * @param  list<string>  $redact
     */
    public static function errorCode(mixed $json, #[\SensitiveParameter] array $redact = []): ?string
    {
        if (! is_array($json)) {
            return null;
        }

        $error = $json['error'] ?? null;

        if (is_string($error)) {
            return self::text($error, $redact);
        }

        if (is_array($error) && is_string($error['title'] ?? null)) {
            return self::text($error['title'], $redact);
        }

        $errors = $json['errors'] ?? null;
        $first = is_array($errors) && array_is_list($errors) ? ($errors[0] ?? null) : null;

        if (is_array($first)) {
            return self::text($first['code'] ?? null, $redact) ?? self::text($first['title'] ?? null, $redact);
        }

        return null;
    }

    /**
     * Zendesk's "details" or "errors" as an array, otherwise [].
     *
     * @return array<array-key, mixed>
     */
    public static function details(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        foreach (['details', 'errors'] as $key) {
            if (is_array($json[$key] ?? null)) {
                return $json[$key];
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $redact
     */
    public static function requestId(#[\SensitiveParameter] Response $response, #[\SensitiveParameter] array $redact = []): ?string
    {
        return self::text($response->header('X-Zendesk-Request-Id'), $redact);
    }

    /**
     * Retry-After in seconds, from delta-seconds or an HTTP date; never negative, null if missing or invalid.
     */
    public static function retryAfter(#[\SensitiveParameter] Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat('!'.self::HTTP_DATE_FORMAT, $value, new DateTimeZone('UTC'));

        if ($date === false || $date->format(self::HTTP_DATE_FORMAT) !== $value) {
            return null;
        }

        return max(0, $date->getTimestamp() - Carbon::now()->getTimestamp());
    }

    /**
     * Decode a JSON body without throwing, whatever the app's JSON defaults: null if it is not JSON.
     */
    public static function decode(string $body): mixed
    {
        return $body === '' ? null : json_decode($body, true, 512, 0);
    }

    /**
     * A body as printed in a message: JSON or text cut to MAX_BODY_BYTES, anything else replaced.
     *
     * @param  list<string>  $redact
     */
    public static function body(#[\SensitiveParameter] string $body, ?string $contentType, #[\SensitiveParameter] array $redact = []): string
    {
        $length = strlen($body);

        if ($length === 0) {
            return '[empty body]';
        }

        if (! self::isText($body, $contentType)) {
            return "[binary body omitted, {$length} bytes]";
        }

        $body = self::redact($body, $redact);

        if (strlen($body) <= self::MAX_BODY_BYTES) {
            return $body;
        }

        return mb_strcut($body, 0, self::MAX_BODY_BYTES, 'UTF-8')."… [truncated, {$length} bytes total]";
    }

    /**
     * Replace every credential in the text.
     *
     * @param  list<string>  $redact
     */
    public static function redact(#[\SensitiveParameter] string $text, #[\SensitiveParameter] array $redact): string
    {
        $redact = array_values(array_filter($redact, static fn (string $value): bool => $value !== ''));

        // Longest first, so a credential that contains another is replaced whole.
        usort($redact, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $redact === [] ? $text : str_replace($redact, self::REDACTED, $text);
    }

    /**
     * A single line of text safe for a message, or null if empty or not a string.
     *
     * @param  list<string>  $redact
     */
    public static function text(#[\SensitiveParameter] mixed $value, #[\SensitiveParameter] array $redact = [], int $limit = self::MAX_TEXT_LENGTH): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = mb_scrub($value, 'UTF-8');
        $value = trim((string) preg_replace('/[[:cntrl:]]+/u', ' ', $value));
        $value = self::redact($value, $redact);

        return $value === '' ? null : mb_strimwidth($value, 0, $limit, '…', 'UTF-8');
    }

    private static function isText(string $body, ?string $contentType): bool
    {
        $type = strtolower(trim(explode(';', (string) $contentType)[0]));

        $declaredText = $type === ''
            || $type === 'application/json'
            || str_ends_with($type, '+json')
            || str_starts_with($type, 'text/');

        return $declaredText
            && mb_check_encoding($body, 'UTF-8')
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body) !== 1;
    }
}
