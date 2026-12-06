<?php

namespace AlexanderPoellmann\LaravelZendesk\Support;

use InvalidArgumentException;

/**
 * @internal
 */
final class Ids
{
    /**
     * Reject an ID below 1 before it is put into a URL.
     *
     * @param  string  $resource  The resource the ID belongs to, such as "ticket" or "user".
     *
     * @throws InvalidArgumentException
     */
    public static function assertPositive(int $id, string $resource): int
    {
        if ($id < 1) {
            throw new InvalidArgumentException("A Zendesk {$resource} ID must be positive, [{$id}] given.");
        }

        return $id;
    }
}
