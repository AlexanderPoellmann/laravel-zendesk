<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * PUT /api/v2/tickets/{id}.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#update-ticket
 */
class UpdateTicket
{
    private const string OPERATION = 'update ticket';

    public function __construct(private RequestRunner $runner) {}

    /** @param  array<string, mixed>  $attributes */
    public function execute(int $ticketId, array $attributes): TicketResponse
    {
        $response = $this->runner->send(self::OPERATION, 'PUT', "tickets/{$ticketId}.json", [
            'json' => ['ticket' => $attributes],
        ]);
        $ticket = $this->runner->requireKey($response, 'ticket', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): TicketResponse => TicketResponse::from($ticket));
    }
}
