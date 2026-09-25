<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class FindTicket
{
    public function __construct(private ZendeskClientFactory $clients) {}

    /** @param  array<string, mixed>  $query */
    public function execute(int $ticketId, array $query = []): TicketResponse
    {
        try {
            $response = $this->clients->authenticated()->tickets()->find($ticketId, $query);

            if (! isset($response->ticket)) {
                throw ZendeskException::unexpectedResponse('find ticket', 'ticket');
            }

            return TicketResponse::from($response->ticket);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('find ticket', $exception);
        }
    }
}
