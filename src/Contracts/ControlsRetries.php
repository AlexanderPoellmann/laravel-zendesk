<?php

namespace AlexanderPoellmann\LaravelZendesk\Contracts;

use Closure;

/**
 * A client factory whose clients can run without automatic retries.
 *
 * Implement this on a replacement ZendeskClientFactory to support
 * `zendesk()->withoutRetries()`.
 */
interface ControlsRetries
{
    /**
     * Run the callback without automatic retries on any client of this factory.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function withoutRetries(Closure $callback): mixed;
}
