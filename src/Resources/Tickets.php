<?php

namespace AlexanderPoellmann\LaravelZendesk\Resources;

use AlexanderPoellmann\LaravelZendesk\Actions\AddTicketComment;
use AlexanderPoellmann\LaravelZendesk\Actions\CreateTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\DeleteTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\ListTickets;
use AlexanderPoellmann\LaravelZendesk\Actions\UpdateTicket;
use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConflictException;
use AlexanderPoellmann\LaravelZendesk\Support\Ids;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Authenticated ticket operations, from `zendesk()->tickets()`.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/
 */
class Tickets
{
    /** @internal Use `zendesk()->tickets()`. */
    public function __construct(
        private readonly CreateTicket $createTicketAction,
        private readonly FindTicket $findTicketAction,
        private readonly ListTickets $listTicketsAction,
        private readonly UpdateTicket $updateTicketAction,
        private readonly DeleteTicket $deleteTicketAction,
        private readonly AddTicketComment $addTicketCommentAction,
    ) {}

    public function create(TicketData $data): TicketResponse
    {
        return $this->createTicketAction->execute($data);
    }

    /**
     * @param  array<string, mixed>  $query  "include" and "sideload" take lists of names.
     *
     * @throws InvalidArgumentException for an ID below 1, before anything is sent.
     */
    public function find(int $id, array $query = []): TicketResponse
    {
        return $this->findTicketAction->execute(Ids::assertPositive($id, 'ticket'), $query);
    }

    /** @param  array<string, mixed>  $query  "include" and "sideload" take lists of names. */
    public function list(array $query = []): TicketListResponse
    {
        return $this->listTicketsAction->execute($query);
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
     * @throws InvalidArgumentException for an ID below 1 or an empty $ifUnmodifiedSince, before anything is sent.
     * @throws ConflictException 409: the ticket was updated since $ifUnmodifiedSince, or by another request at the same time.
     */
    public function update(int $id, array $attributes, DateTimeInterface|string|null $ifUnmodifiedSince = null): TicketResponse
    {
        return $this->updateTicketAction->execute(Ids::assertPositive($id, 'ticket'), $attributes, $ifUnmodifiedSince);
    }

    /**
     * Add a public comment or an internal note to the ticket; sent once, never retried.
     *
     * $ifUnmodifiedSince works as for update(). Zendesk's optimistic locking can return a 409
     * without it as well.
     *
     * @throws InvalidArgumentException for an ID below 1 or an empty $ifUnmodifiedSince, before anything is sent.
     * @throws ConflictException 409: the ticket was updated since $ifUnmodifiedSince, or by another request at the same time.
     */
    public function addComment(int $id, CommentData $comment, DateTimeInterface|string|null $ifUnmodifiedSince = null): TicketResponse
    {
        return $this->addTicketCommentAction->execute(Ids::assertPositive($id, 'ticket'), $comment, $ifUnmodifiedSince);
    }

    /** @throws InvalidArgumentException for an ID below 1, before anything is sent. */
    public function delete(int $id): void
    {
        $this->deleteTicketAction->execute(Ids::assertPositive($id, 'ticket'));
    }
}
