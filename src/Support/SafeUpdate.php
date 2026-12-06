<?php

namespace AlexanderPoellmann\LaravelZendesk\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The `safe_update` and `updated_stamp` ticket attributes of an `ifUnmodifiedSince:` argument.
 *
 * @see https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#protecting-against-ticket-update-collisions
 *
 * @internal
 */
final class SafeUpdate
{
    /** As Zendesk formats `updated_at`, such as "2011-05-05T10:38:52Z": UTC, whole seconds. */
    private const string FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * Nothing for null; otherwise `safe_update` true and the `updated_stamp`: a string as given,
     * a date converted to UTC and formatted like `updated_at`.
     *
     * @return array{}|array{safe_update: true, updated_stamp: string}
     *
     * @throws InvalidArgumentException for an empty string.
     */
    public static function attributes(DateTimeInterface|string|null $ifUnmodifiedSince): array
    {
        if ($ifUnmodifiedSince === null) {
            return [];
        }

        if (is_string($ifUnmodifiedSince) && trim($ifUnmodifiedSince) === '') {
            throw new InvalidArgumentException('A Zendesk safe update needs the ticket\'s [updated_at], an empty [ifUnmodifiedSince] given.');
        }

        return [
            'safe_update' => true,
            'updated_stamp' => is_string($ifUnmodifiedSince)
                ? $ifUnmodifiedSince
                : DateTimeImmutable::createFromInterface($ifUnmodifiedSince)->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT),
        ];
    }
}
