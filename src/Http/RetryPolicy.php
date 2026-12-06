<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

/**
 * When to resend a retryable request and how long to wait first: reads and the token request.
 *
 * At most MAX_ATTEMPTS attempts, and none that would start more than max_retry_duration seconds
 * after the first one: the time since the first attempt started plus the planned wait must not
 * exceed it. A Retry-After header is honoured up to max_retry_wait; a longer one ends the
 * retries. Without it, the waits back off with jitter.
 *
 * Time is read from Carbon, so Carbon::setTestNow(), travel() and Sleep::fake(syncWithCarbon: true)
 * control it in tests.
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

    /**
     * @param  int  $maxRetryWait  The longest Retry-After, in seconds, a retry waits for.
     * @param  int  $maxRetryDuration  Seconds from the start of the first attempt after which no retry starts; 0 disables retries.
     */
    public function __construct(
        private readonly int $maxRetryWait,
        private readonly int $maxRetryDuration = 20,
    ) {}

    /** 408, 429 and 5xx; a connection failure is retryable as well. */
    public static function isRetryableStatus(int $status): bool
    {
        return $status === 408 || $status === 429 || ($status >= 500 && $status <= 599);
    }

    /** The current time in milliseconds: pass it as $startedAt before the first attempt. */
    public static function now(): int
    {
        return (int) Carbon::now()->getPreciseTimestamp(3);
    }

    /**
     * Wait before the attempt after $attempt and return true, or return false when there is none:
     * the attempts are used up, Retry-After asks for longer than max_retry_wait, or the wait would
     * end more than max_retry_duration after the first attempt started.
     *
     * @param  Response|null  $response  The retryable response, or null after a connection failure.
     * @param  int  $startedAt  When the first attempt started, from now().
     */
    public function waitBeforeRetry(int $attempt, ?Response $response, int $startedAt): bool
    {
        if ($attempt >= self::MAX_ATTEMPTS || $this->maxRetryDuration === 0) {
            return false;
        }

        $retryAfter = $response === null ? null : ErrorMapper::retryAfter($response);

        if ($retryAfter !== null && $retryAfter > $this->maxRetryWait) {
            return false;
        }

        $waitMs = $retryAfter !== null
            ? $retryAfter * 1000
            : self::BACKOFF_MS[$attempt] + random_int(0, self::MAX_JITTER_MS);

        if (self::now() - $startedAt + $waitMs > $this->maxRetryDuration * 1000) {
            return false;
        }

        Sleep::for($waitMs)->milliseconds();

        return true;
    }
}
