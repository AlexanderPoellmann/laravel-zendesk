<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/**
 * When to resend a retryable request and how long to wait first: reads and the token request.
 *
 * At most MAX_ATTEMPTS attempts. A Retry-After header is honoured up to the configured
 * maximum; a longer one ends the retries. Without it, the waits back off with jitter.
 *
 * @internal
 */
final class RetryPolicy
{
    public const int MAX_ATTEMPTS = 3;

    /** Milliseconds to wait before attempt 2 and 3 when the response sets no Retry-After. */
    public const array BACKOFF_MS = [1 => 200, 2 => 600];

    /** Random milliseconds added to each backoff. */
    public const int MAX_JITTER_MS = 100;

    public function __construct(private readonly int $maxRetryWait) {}

    /** 408, 429 and 5xx; a connection failure is retryable as well. */
    public static function isRetryableStatus(int $status): bool
    {
        return $status === 408 || $status === 429 || ($status >= 500 && $status <= 599);
    }

    /**
     * Wait before the attempt after $attempt and return true, or return false when there is none:
     * the attempts are used up, or Retry-After asks for longer than max_retry_wait.
     *
     * @param  Response|null  $response  The retryable response, or null after a connection failure.
     */
    public function waitBeforeRetry(int $attempt, ?Response $response): bool
    {
        if ($attempt >= self::MAX_ATTEMPTS) {
            return false;
        }

        $retryAfter = $response === null ? null : ErrorMapper::retryAfter($response);

        if ($retryAfter !== null) {
            if ($retryAfter > $this->maxRetryWait) {
                return false;
            }

            Sleep::for($retryAfter)->seconds();

            return true;
        }

        Sleep::for(self::BACKOFF_MS[$attempt] + random_int(0, self::MAX_JITTER_MS))->milliseconds();

        return true;
    }
}
