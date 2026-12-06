<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * POST /api/v2/tickets.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#create-ticket
 */
class CreateTicket
{
    private const string OPERATION = 'create ticket';

    public function __construct(private RequestRunner $runner) {}

    public function execute(TicketData $data): TicketResponse
    {
        $payload = $data->toPayload();
        $options = ['json' => ['ticket' => $payload]];

        // As in v0.2: a truthy "async" attribute also asks for asynchronous creation in the query.
        // See https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#create-ticket-asynchronously
        if (isset($payload['async']) && $payload['async'] == true) {
            $options['query'] = ['async' => true];
        }

        $response = $this->runner->send(self::OPERATION, 'POST', 'tickets.json', $options);
        $ticket = $this->runner->requireKey($response, 'ticket', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): TicketResponse => TicketResponse::from($ticket));
    }
}
