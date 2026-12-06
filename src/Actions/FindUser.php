<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * GET /api/v2/users/{id}.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/users/users/#show-user
 */
class FindUser
{
    private const string OPERATION = 'find user';

    public function __construct(private RequestRunner $runner) {}

    public function execute(int $userId): UserResponse
    {
        $response = $this->runner->send(self::OPERATION, 'GET', "users/{$userId}.json");
        $user = $this->runner->requireKey($response, 'user', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): UserResponse => UserResponse::from($user));
    }
}
