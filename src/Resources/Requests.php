<?php

namespace AlexanderPoellmann\LaravelZendesk\Resources;

use AlexanderPoellmann\LaravelZendesk\Actions\CreateAnonymousRequest;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\RequestResponse;

/**
 * End-user requests, from `zendesk()->requests()`.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/
 */
class Requests
{
    /** @internal Use `zendesk()->requests()`. */
    public function __construct(
        private readonly CreateAnonymousRequest $createAnonymousRequestAction,
    ) {}

    /** Create a request without credentials, as a contact form does. */
    public function createAnonymous(AnonymousRequestData $data): RequestResponse
    {
        return $this->createAnonymousRequestAction->execute($data);
    }
}
