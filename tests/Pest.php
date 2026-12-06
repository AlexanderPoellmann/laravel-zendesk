<?php

use AlexanderPoellmann\LaravelZendesk\Tests\TestCase;

uses(TestCase::class)->in('Feature');

/** Run the callback and return the E_USER_DEPRECATED messages it triggered. */
function captureZendeskDeprecations(Closure $callback): array
{
    $messages = [];
    set_error_handler(function (int $level, string $message) use (&$messages): bool {
        $messages[] = $message;

        return true;
    }, E_USER_DEPRECATED);

    try {
        $callback();
    } finally {
        restore_error_handler();
    }

    return $messages;
}
