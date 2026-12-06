<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Support\StringList;
use InvalidArgumentException;

/**
 * A comment to add to an existing ticket, sent as the ticket's `comment`.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#json-format
 */
class CommentData
{
    /**
     * Give exactly one of $body (plain text, Markdown supported) and $htmlBody.
     *
     * `public` is always sent: otherwise Zendesk would use the visibility of the ticket's first
     * comment, so a ticket created with an internal note would get another internal note.
     *
     * @param  bool  $public  False adds an internal note that the requester does not see.
     * @param  list<string>  $uploads  Tokens from uploads()->create() or uploads()->createAnonymous().
     * @param  int|null  $authorId  Without one, Zendesk uses the authenticated user.
     *
     * @throws InvalidArgumentException without a body, with both bodies, an empty body, an upload token
     *                                  that is not a non-empty string, or an author ID below 1.
     */
    public function __construct(
        public readonly ?string $body = null,
        public readonly ?string $htmlBody = null,
        public readonly bool $public = true,
        public readonly array $uploads = [],
        public readonly ?int $authorId = null,
    ) {
        if (($body === null) === ($htmlBody === null)) {
            throw new InvalidArgumentException('A Zendesk comment takes exactly one of [body] and [htmlBody].');
        }

        if (trim($body ?? $htmlBody ?? '') === '') {
            throw new InvalidArgumentException('A Zendesk comment needs a non-empty '.($body === null ? '[htmlBody]' : '[body]').'.');
        }

        StringList::assertNonEmptyStrings($uploads, 'The Zendesk comment [uploads] must be a list of upload tokens.', 'Every Zendesk upload token must be a non-empty string.');

        if ($authorId !== null && $authorId < 1) {
            throw new InvalidArgumentException("A Zendesk comment author ID must be positive, [{$authorId}] given.");
        }
    }

    /** @return array{body?: string, html_body?: string, public: bool, uploads?: list<string>, author_id?: int} */
    public function toPayload(): array
    {
        $payload = $this->body !== null ? ['body' => $this->body] : ['html_body' => (string) $this->htmlBody];
        $payload['public'] = $this->public;

        if ($this->uploads !== []) {
            $payload['uploads'] = $this->uploads;
        }

        if ($this->authorId !== null) {
            $payload['author_id'] = $this->authorId;
        }

        return $payload;
    }
}
