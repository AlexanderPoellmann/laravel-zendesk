<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * DELETE /api/v2/tickets/{id}.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#delete-ticket
 */
class DeleteTicket
{
    private const string OPERATION = 'delete ticket';

    public function __construct(private RequestRunner $runner) {}

    public function execute(int $ticketId): void
    {
        $this->runner->send(self::OPERATION, 'DELETE', "tickets/{$ticketId}.json");
    }
}
