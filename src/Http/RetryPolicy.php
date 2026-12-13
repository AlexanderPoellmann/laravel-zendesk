<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

/**
 * When to resend a retryable request and how long to wait first: reads and the token request.
 *
 * At most MAX_ATTEMPTS attempts, and none that would start with less than MIN_RETRY_SECONDS of
 * max_retry_duration left: the time since the first attempt started plus the planned wait plus
 * MIN_RETRY_SECONDS must not exceed it. A retry gets only the time that is left as its timeout
 * (limitTimeout()), so a read ends about max_retry_duration after it started, or one timeout
 * after it when the first attempt is slow. Inside withTimeout(), the deadline counts instead of
 * max_retry_duration where it ends first. A Retry-After header is honoured up to max_retry_wait;
 * a longer one ends the retries. Without it, the waits back off with jitter.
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

    /** The least time, in seconds, that must be left of max_retry_duration, and before the deadline, for a retry to start. */
    public const int MIN_RETRY_SECONDS = 1;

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
     * Wait before the attempt after $attempt and return the seconds left when it starts: of
     * max_retry_duration, or until the deadline if that is sooner. Return null when there is no
     * such attempt: the attempts are used up, Retry-After asks for longer than max_retry_wait, or
     * less than MIN_RETRY_SECONDS would be left after the wait. Pass the result to limitTimeout()
     * for the retry.
     *
     * @param  Response|null  $response  The retryable response, or null after a connection failure.
     * @param  int  $startedAt  When the first attempt started, from now().
     * @param  Deadline|null  $deadline  The deadline of withTimeout(), if any.
     */
    public function waitBeforeRetry(int $attempt, #[\SensitiveParameter] ?Response $response, int $startedAt, ?Deadline $deadline = null): ?float
    {
        if ($attempt >= self::MAX_ATTEMPTS || $this->maxRetryDuration === 0) {
            return null;
        }

        $retryAfter = $response === null ? null : ErrorMapper::retryAfter($response);

        if ($retryAfter !== null && $retryAfter > $this->maxRetryWait) {
            return null;
        }

        $waitMs = $retryAfter !== null
            ? $retryAfter * 1000
            : self::BACKOFF_MS[$attempt] + random_int(0, self::MAX_JITTER_MS);

        $leftMs = $this->maxRetryDuration * 1000 - (self::now() - $startedAt) - $waitMs;

        if ($deadline !== null) {
            $leftMs = min($leftMs, $deadline->millisecondsLeft() - $waitMs);
        }

        if ($leftMs < self::MIN_RETRY_SECONDS * 1000) {
            return null;
        }

        Sleep::for($waitMs)->milliseconds();

        return $leftMs / 1000;
    }

    /**
     * Give a retry at most the $seconds that are left: the request's own timeout when it is
     * shorter. A request without a timeout gets $seconds.
     */
    public static function limitTimeout(#[\SensitiveParameter] PendingRequest $request, float $seconds): PendingRequest
    {
        return $request->timeout(self::shorterTimeout($request->getOptions()['timeout'] ?? null, $seconds));
    }

    /** A request's own timeout option or $seconds, whichever is shorter; null and 0 mean no timeout, so $seconds. */
    public static function shorterTimeout(mixed $timeout, float $seconds): float
    {
        $own = (is_int($timeout) || is_float($timeout)) && $timeout > 0 ? (float) $timeout : INF;

        return min($own, $seconds);
    }
}
