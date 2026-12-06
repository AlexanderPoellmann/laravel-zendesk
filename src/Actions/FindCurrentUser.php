<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * GET /api/v2/users/me.json
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/users/users/#show-the-currently-authenticated-user
 */
class FindCurrentUser
{
    private const string OPERATION = 'find current user';

    public function __construct(private RequestRunner $runner) {}

    public function execute(): UserResponse
    {
        $response = $this->runner->send(self::OPERATION, 'GET', 'users/me.json');
        $user = $this->runner->requireKey($response, 'user', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): UserResponse => UserResponse::from($user));
    }
}
