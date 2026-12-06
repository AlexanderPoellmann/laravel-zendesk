<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\RequestResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * POST /api/v2/requests.json without credentials.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/#create-request
 */
class CreateAnonymousRequest
{
    private const string OPERATION = 'create anonymous request';

    public function __construct(private RequestRunner $runner) {}

    public function execute(AnonymousRequestData $data): RequestResponse
    {
        $response = $this->runner->send(self::OPERATION, 'POST', 'requests.json', [
            'json' => ['request' => $data->toPayload()],
        ], authenticated: false);

        // Zendesk may answer a request it suspends without a "request" object: requireKey()
        // then throws an UnexpectedResponseException with the body.
        $request = $this->runner->requireKey($response, 'request', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): RequestResponse => RequestResponse::from($request));
    }
}
