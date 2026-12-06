<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * POST /api/v2/users/create_or_update.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/users/users/#create-or-update-user
 */
class CreateOrUpdateUser
{
    private const string OPERATION = 'create or update user';

    public function __construct(private RequestRunner $runner) {}

    public function execute(UserData $data): UserResponse
    {
        $response = $this->runner->send(self::OPERATION, 'POST', 'users/create_or_update.json', [
            'json' => ['user' => $data->toPayload()],
        ]);
        $user = $this->runner->requireKey($response, 'user', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): UserResponse => UserResponse::from($user));
    }
}
