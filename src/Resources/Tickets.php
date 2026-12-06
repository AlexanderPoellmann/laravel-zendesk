<?php

namespace AlexanderPoellmann\LaravelZendesk\Resources;

use AlexanderPoellmann\LaravelZendesk\Actions\CreateTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\DeleteTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\ListTickets;
use AlexanderPoellmann\LaravelZendesk\Actions\UpdateTicket;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Support\Ids;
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
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException for an ID below 1, before anything is sent.
     */
    public function update(int $id, array $attributes): TicketResponse
    {
        return $this->updateTicketAction->execute(Ids::assertPositive($id, 'ticket'), $attributes);
    }

    /** @throws InvalidArgumentException for an ID below 1, before anything is sent. */
    public function delete(int $id): void
    {
        $this->deleteTicketAction->execute(Ids::assertPositive($id, 'ticket'));
    }
}
