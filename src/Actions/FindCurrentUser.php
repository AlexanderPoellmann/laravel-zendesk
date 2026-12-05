<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class FindCurrentUser
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(): UserResponse
    {
        try {
            $response = $this->clients->authenticated()->users()->me();

            if (! isset($response->user)) {
                throw ZendeskException::unexpectedResponse('find current user', 'user');
            }

            return UserResponse::from($response->user);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('find current user', $exception);
        }
    }
}
