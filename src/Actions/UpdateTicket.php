<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Support\SafeUpdate;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * PUT /api/v2/tickets/{id}.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#update-ticket
 */
class UpdateTicket
{
    private const string OPERATION = 'update ticket';

    public function __construct(private RequestRunner $runner) {}

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException for an empty $ifUnmodifiedSince, before anything is sent.
     */
    public function execute(int $ticketId, array $attributes, DateTimeInterface|string|null $ifUnmodifiedSince = null): TicketResponse
    {
        $attributes = array_replace($attributes, SafeUpdate::attributes($ifUnmodifiedSince));

        $response = $this->runner->send(self::OPERATION, 'PUT', "tickets/{$ticketId}.json", [
            'json' => ['ticket' => $attributes],
        ]);
        $ticket = $this->runner->requireKey($response, 'ticket', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): TicketResponse => TicketResponse::from($ticket));
    }
}
