<?php

namespace AlexanderPoellmann\LaravelZendesk\Resources;

use AlexanderPoellmann\LaravelZendesk\Actions\CreateOrUpdateUser;
use AlexanderPoellmann\LaravelZendesk\Actions\FindCurrentUser;
use AlexanderPoellmann\LaravelZendesk\Actions\FindUser;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Support\Ids;
use InvalidArgumentException;

/**
 * Authenticated user operations, from `zendesk()->users()`.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/users/users/
 */
class Users
{
    /** @internal Use `zendesk()->users()`. */
    public function __construct(
        private readonly CreateOrUpdateUser $createOrUpdateUserAction,
        private readonly FindUser $findUserAction,
        private readonly FindCurrentUser $findCurrentUserAction,
    ) {}

    /**
     * Create a user, or update the user Zendesk finds by this email address.
     *
     * The role is sent only when given, so an existing user's role is never
     * changed by accident. Zendesk creates a new user as an end user when no
     * role is sent.
     */
    public function createOrUpdate(UserData $data): UserResponse
    {
        return $this->createOrUpdateUserAction->execute($data);
    }

    /** @throws InvalidArgumentException for an ID below 1, before anything is sent. */
    public function find(int $id): UserResponse
    {
        return $this->findUserAction->execute(Ids::assertPositive($id, 'user'));
    }

    /** The user the authenticated client acts as. */
    public function me(): UserResponse
    {
        return $this->findCurrentUserAction->execute();
    }
}
