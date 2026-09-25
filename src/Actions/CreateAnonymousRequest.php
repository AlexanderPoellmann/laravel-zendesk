<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\RequestResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class CreateAnonymousRequest
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(AnonymousRequestData $data): RequestResponse
    {
        try {
            $response = $this->clients->anonymous()->requests()->create($data->toPayload());

            if (! isset($response->request)) {
                throw ZendeskException::unexpectedResponse('create anonymous request', 'request');
            }

            return RequestResponse::from($response->request);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('create anonymous request', $exception);
        }
    }
}
