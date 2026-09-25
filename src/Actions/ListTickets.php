<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class ListTickets
{
    public function __construct(private ZendeskClientFactory $clients) {}

    /** @param  array<string, mixed>  $query */
    public function execute(array $query = []): TicketListResponse
    {
        try {
            $response = $this->clients->authenticated()->tickets()->findAll($query);

            if (! is_object($response) || ! isset($response->tickets) || ! is_array($response->tickets)) {
                throw ZendeskException::unexpectedResponse('list tickets', 'tickets');
            }

            return TicketListResponse::fromApi($response);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('list tickets', $exception);
        }
    }
}
