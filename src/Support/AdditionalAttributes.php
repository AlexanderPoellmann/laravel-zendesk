<?php

namespace AlexanderPoellmann\LaravelZendesk\Support;

use InvalidArgumentException;

/**
 * Checks for the additionalAttributes of TicketData and AnonymousRequestData.
 *
 * @internal
 */
final class AdditionalAttributes
{
    /**
     * A `comment` is merged with the body and uploads into the payload's comment object, so it
     * must be an array of comment fields. Null counts as absent.
     *
     * @param  array<array-key, mixed>  $attributes
     * @param  string  $subject  What the attributes belong to, such as "ticket".
     *
     * @throws InvalidArgumentException
     */
    public static function assertComment(array $attributes, string $subject): void
    {
        $comment = $attributes['comment'] ?? null;

        if ($comment !== null && ! is_array($comment)) {
            throw new InvalidArgumentException(
                "The Zendesk {$subject} [additionalAttributes.comment] must be an array of comment fields, such as ['public' => false]; "
                .get_debug_type($comment).' given. Pass the comment text as [body].',
            );
        }
    }
}
