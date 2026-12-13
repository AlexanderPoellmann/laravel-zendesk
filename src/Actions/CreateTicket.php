<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use InvalidArgumentException;

/**
 * POST /api/v2/tickets.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#create-ticket
 * @see https://developer.zendesk.com/api-reference/ticketing/introduction/#idempotency
 */
class CreateTicket
{
    private const string OPERATION = 'create ticket';

    public function __construct(private RequestRunner $runner) {}

    /** @throws InvalidArgumentException for a blank $idempotencyKey, before anything is sent. */
    public function execute(TicketData $data, ?string $idempotencyKey = null): TicketResponse
    {
        $key = $idempotencyKey === null ? null : trim($idempotencyKey);

        if ($key === '') {
            throw new InvalidArgumentException('The idempotency key of a Zendesk ticket must not be blank; pass null to send none.');
        }

        $payload = $data->toPayload();
        $options = ['json' => ['ticket' => $payload]];

        // A truthy "async" attribute also asks for asynchronous creation in the query.
        // See https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#create-ticket-asynchronously
        if (isset($payload['async']) && $payload['async'] == true) {
            $options['query'] = ['async' => true];
        }

        if ($key !== null) {
            $options['headers'] = ['Idempotency-Key' => $key];
        }

        $response = $this->runner->send(self::OPERATION, 'POST', 'tickets.json', $options);
        $ticket = $this->runner->requireKey($response, 'ticket', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): TicketResponse => TicketResponse::from($ticket));
    }
}
