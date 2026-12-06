<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Http\Query;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * GET /api/v2/tickets.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#list-tickets
 */
class ListTickets
{
    private const string OPERATION = 'list tickets';

    public function __construct(private RequestRunner $runner) {}

    /** @param  array<string, mixed>  $query  "include" and "sideload" take lists of names. */
    public function execute(array $query = []): TicketListResponse
    {
        $response = $this->runner->send(self::OPERATION, 'GET', 'tickets.json', [
            'query' => Query::withSideloads($query),
        ]);
        $this->runner->requireKey($response, 'tickets', self::OPERATION);

        // requireKey() has checked that the body is a JSON object.
        $payload = (array) $response->json();

        return $this->runner->toData($response, self::OPERATION, fn (): TicketListResponse => TicketListResponse::fromApi($payload));
    }
}
