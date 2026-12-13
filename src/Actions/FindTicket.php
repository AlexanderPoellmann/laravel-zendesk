<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Http\Query;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * GET /api/v2/tickets/{id}.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#show-ticket
 */
class FindTicket
{
    private const string OPERATION = 'find ticket';

    public function __construct(private RequestRunner $runner) {}

    /** @param  array<string, mixed>  $query  "include" and "sideload" take lists of names. */
    public function execute(int $ticketId, array $query = []): TicketResponse
    {
        $response = $this->runner->send(self::OPERATION, 'GET', "tickets/{$ticketId}.json", [
            'query' => Query::withSideloads($query),
        ]);
        $ticket = $this->runner->requireKey($response, 'ticket', self::OPERATION);
        $users = $response->json('users');

        return $this->runner->toData($response, self::OPERATION, fn (): TicketResponse => TicketResponse::from($ticket)->attachRequester($users));
    }
}
