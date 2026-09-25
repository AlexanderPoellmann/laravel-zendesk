<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class DeleteTicket
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(int $ticketId): void
    {
        try {
            $this->clients->authenticated()->tickets()->delete($ticketId);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('delete ticket', $exception);
        }
    }
}
