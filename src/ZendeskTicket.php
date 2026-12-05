<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Actions\DeleteTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicketComment;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicketRecipients;
use AlexanderPoellmann\LaravelZendesk\Actions\UpdateTicket;
use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketRecipients;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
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
    ) {
        if ($id < 1) {
            throw new InvalidArgumentException("A Zendesk ticket ID must be positive, [{$id}] given.");
        }
    }

    /** @param  array<string, mixed>  $query */
    public function find(array $query = []): TicketResponse
    {
        return $this->findTicketAction->execute($this->id, $query);
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(array $attributes): TicketResponse
    {
        return $this->updateTicketAction->execute($this->id, $attributes);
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
     */
    public function findComment(string $body, ?int $commentId = null, int $maxPages = 5): ?CommentResponse
    {
        return $this->findTicketCommentAction->execute($this->id, $body, $commentId, $maxPages);
    }
}
