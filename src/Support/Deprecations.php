<?php

namespace AlexanderPoellmann\LaravelZendesk\Support;

/**
 * Triggers each deprecation notice of the package once per process.
 *
 * @internal
 */
final class Deprecations
{
    /** @var array<string, true> */
    private static array $triggered = [];

    /** Trigger an E_USER_DEPRECATED with the message, unless one with this key was triggered before. */
    public static function triggerOnce(string $key, string $message): void
    {
        if (isset(self::$triggered[$key])) {
            return;
        }

        self::$triggered[$key] = true;

        trigger_error($message, E_USER_DEPRECATED);
    }

    /**
     * Let every deprecation trigger again.
     *
     * @internal For tests.
     */
    public static function flushState(): void
    {
        self::$triggered = [];
    }
}
