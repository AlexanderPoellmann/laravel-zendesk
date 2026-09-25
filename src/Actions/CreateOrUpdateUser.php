<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class CreateOrUpdateUser
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(UserData $data): UserResponse
    {
        try {
            $response = $this->clients->authenticated()->users()->createOrUpdate($data->toPayload());

            if (! isset($response->user)) {
                throw ZendeskException::unexpectedResponse('create or update user', 'user');
            }

            return UserResponse::from($response->user);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('create or update user', $exception);
        }
    }
}
