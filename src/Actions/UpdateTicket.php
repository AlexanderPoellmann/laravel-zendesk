<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class UpdateTicket
{
    public function __construct(private ZendeskClientFactory $clients) {}

    /** @param  array<string, mixed>  $attributes */
    public function execute(int $ticketId, array $attributes): TicketResponse
    {
        try {
            $response = $this->clients->authenticated()->tickets()->update($ticketId, $attributes);

            if (! isset($response->ticket)) {
                throw ZendeskException::unexpectedResponse('update ticket', 'ticket');
            }

            return TicketResponse::from($response->ticket);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('update ticket', $exception);
        }
    }
}
