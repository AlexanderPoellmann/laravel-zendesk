<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class CreateTicket
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(TicketData $data): TicketResponse
    {
        try {
            $response = $this->clients->authenticated()->tickets()->create($data->toPayload());

            if (! isset($response->ticket)) {
                throw ZendeskException::unexpectedResponse('create ticket', 'ticket');
            }

            return TicketResponse::from($response->ticket);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('create ticket', $exception);
        }
    }
}
