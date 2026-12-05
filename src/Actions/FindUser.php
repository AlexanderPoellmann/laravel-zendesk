<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class FindUser
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(int $userId): UserResponse
    {
        try {
            $response = $this->clients->authenticated()->users()->find($userId);

            if (! isset($response->user)) {
                throw ZendeskException::unexpectedResponse('find user', 'user');
            }

            return UserResponse::from($response->user);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('find user', $exception);
        }
    }
}
