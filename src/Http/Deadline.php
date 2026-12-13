<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;

/**
 * The moment by which every request of a withTimeout() callback must have ended.
 *
 * An absolute time on the clock of RetryPolicy::now(), so tests control it with Carbon.
 * ZendeskConnection holds the current one.
 *
 * @internal
 */
final class Deadline
{
    /** The least time, in seconds, that must be left for a request to start. */
    public const float MIN_REQUEST_SECONDS = 0.1;

    /** About 23 days: in milliseconds it still fits the 32-bit integer cURL takes on some platforms. */
    private const float MAX_SECONDS = 2_000_000.0;

    /**
     * @param  int  $at  In milliseconds, as RetryPolicy::now().
     * @param  float  $seconds  The limit given to withTimeout(), for messages.
     */
    private function __construct(
        private readonly int $at,
        private readonly float $seconds,
    ) {}

    /** @throws InvalidArgumentException for less than MIN_REQUEST_SECONDS, INF or NAN. */
    public static function after(float $seconds): self
    {
        // Guzzle reads a timeout of 0 as "no timeout".
        if (! is_finite($seconds) || $seconds < self::MIN_REQUEST_SECONDS) {
            throw new InvalidArgumentException('The time limit of Zendesk::withTimeout() must be a finite number of at least '.self::MIN_REQUEST_SECONDS.' seconds, ['.(is_nan($seconds) ? 'NAN' : $seconds).'] given.');
        }

        return new self(RetryPolicy::now() + (int) round(min($seconds, self::MAX_SECONDS) * 1000), $seconds);
    }

    /** This deadline or the other one, whichever ends first. */
    public function earliest(?self $other): self
    {
        return $other !== null && $other->at < $this->at ? $other : $this;
    }

    /** Milliseconds left; negative once the deadline has passed. */
    public function millisecondsLeft(): int
    {
        return $this->at - RetryPolicy::now();
    }

    /** The time left as a request timeout in seconds: never 0, which Guzzle reads as "no timeout". */
    public function requestTimeout(): float
    {
        return max(1, $this->millisecondsLeft()) / 1000;
    }

    /**
     * Refuse to start a request with less than MIN_REQUEST_SECONDS left.
     *
     * @param  string|null  $method  Null when the request is not known yet, as for http().
     *
     * @throws ConnectionException with outcomeUnknown() false: the request was not sent.
     */
    public function assertTimeLeft(string $operation, ?string $method, string $url): void
    {
        if ($this->millisecondsLeft() < self::MIN_REQUEST_SECONDS * 1000) {
            throw ConnectionException::timeLimitUsedUp($operation, $method, $url, $this->seconds);
        }
    }

    /**
     * Give the request at most the time left now. Its own timeouts are kept where they are shorter.
     */
    public function limit(#[\SensitiveParameter] PendingRequest $request): PendingRequest
    {
        $options = $request->getOptions();
        $left = $this->requestTimeout();

        return $request
            ->timeout(RetryPolicy::shorterTimeout($options['timeout'] ?? null, $left))
            ->connectTimeout(RetryPolicy::shorterTimeout($options['connect_timeout'] ?? null, $left));
    }
}
