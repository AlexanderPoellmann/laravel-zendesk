<?php

namespace AlexanderPoellmann\LaravelZendesk\Support;

use InvalidArgumentException;

/**
 * @internal
 */
final class StringList
{
    /**
     * Reject a list of names or tokens, such as ticket tags, that PHP's array type cannot check:
     * keys other than 0, 1, 2, … or an entry that is not a non-empty string.
     *
     * @param  array<array-key, mixed>  $values
     * @param  string  $notAList  The message for keys other than 0, 1, 2, ….
     * @param  string  $notAString  The message for an entry that is not a non-empty string.
     *
     * @throws InvalidArgumentException
     */
    public static function assertNonEmptyStrings(array $values, string $notAList, string $notAString): void
    {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException($notAList);
        }

        foreach ($values as $value) {
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException($notAString);
            }
        }
    }
}
