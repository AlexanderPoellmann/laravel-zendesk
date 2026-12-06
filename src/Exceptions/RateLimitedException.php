<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

/**
 * Zendesk rate limit reached (429); see retryAfter().
 */
class RateLimitedException extends ApiException {}
