<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Actions\AddTicketComment;
use AlexanderPoellmann\LaravelZendesk\Actions\DeleteTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicketComment;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicketRecipients;
use AlexanderPoellmann\LaravelZendesk\Actions\UpdateTicket;
use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketRecipients;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Support\Ids;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Authenticated operations on one Zendesk ticket, created by `zendesk()->ticket($id)`.
 *
 * Creating the object sends no request; every method calls the API.
 */
class ZendeskTicket
{
    /** @internal Use `zendesk()->ticket($id)`. */
    public function __construct(
        public readonly int $id,
        private FindTicket $findTicketAction,
        private UpdateTicket $updateTicketAction,
        private DeleteTicket $deleteTicketAction,
        private FindTicketRecipients $findTicketRecipientsAction,
        private FindTicketComment $findTicketCommentAction,
        private AddTicketComment $addTicketCommentAction,
    ) {
        Ids::assertPositive($id, 'ticket');
    }

    /** @param  array<string, mixed>  $query */
    public function find(array $query = []): TicketResponse
    {
        return $this->findTicketAction->execute($this->id, $query);
    }

    /**
     * Update the ticket; sent once, never retried.
     *
     * With $ifUnmodifiedSince, usually the `updated_at` of the ticket as you loaded it, the update
     * is a safe update: `safe_update` and `updated_stamp` are sent, and Zendesk refuses the update
     * with a 409 `UpdateConflict` if the ticket was updated since. A string is sent as given; a
     * date is converted to UTC and formatted like `updated_at`. They win over the same keys in
     * $attributes. Zendesk's optimistic locking can return a 409 without this option as well.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException for an empty $ifUnmodifiedSince, before anything is sent.
     * @throws ConflictException 409: the ticket was updated since $ifUnmodifiedSince, or by another request at the same time.
     */
    public function update(array $attributes, DateTimeInterface|string|null $ifUnmodifiedSince = null): TicketResponse
    {
        return $this->updateTicketAction->execute($this->id, $attributes, $ifUnmodifiedSince);
    }

    /**
     * Add a public comment or an internal note to the ticket; sent once, never retried.
     *
     * $ifUnmodifiedSince works as for update(). Zendesk's optimistic locking can return a 409
     * without it as well.
     *
     * @throws InvalidArgumentException for an empty $ifUnmodifiedSince, before anything is sent.
     * @throws ConflictException 409: the ticket was updated since $ifUnmodifiedSince, or by another request at the same time.
     */
    public function addComment(CommentData $comment, DateTimeInterface|string|null $ifUnmodifiedSince = null): TicketResponse
    {
        return $this->addTicketCommentAction->execute($this->id, $comment, $ifUnmodifiedSince);
    }

    public function delete(): void
    {
        $this->deleteTicketAction->execute($this->id);
    }

    /**
     * The email addresses of the ticket's requester, CCs and followers.
     *
     * Pass a ticket you have already loaded to read the recipients of exactly
     * that version, for example before a `safe_update` based on its
     * `updated_at`; otherwise the ticket is loaded first.
     */
    public function recipients(?TicketResponse $ticket = null): TicketRecipients
    {
        $ticket ??= $this->find();

        if ($ticket->id !== $this->id) {
            throw new InvalidArgumentException("The given ticket [{$ticket->id}] is not ticket [{$this->id}].");
        }

        return $this->findTicketRecipientsAction->execute($ticket);
    }

    /**
     * The newest comment with exactly this body, optionally also with this ID.
     *
     * The plain `body` must match exactly, so a comment sent as `html_body` or
     * reformatted by Zendesk may not match. Searches at most `$maxPages` pages
     * of 100 comments, newest first. Null means no match was found in those
     * pages, not that no such comment exists.
     *
     * Pages are read with cursor pagination: the next page is requested with the
     * cursor of the previous one, on the configured Zendesk host only.
     *
     * @throws InvalidArgumentException for $maxPages below 1, before anything is sent.
     * @throws UnexpectedResponseException a page without `comments`, or one that says
     *                                     there are more pages but has no cursor for them.
     */
    public function findComment(string $body, ?int $commentId = null, int $maxPages = 5): ?CommentResponse
    {
        return $this->findTicketCommentAction->execute($this->id, $body, $commentId, $maxPages);
    }
}
