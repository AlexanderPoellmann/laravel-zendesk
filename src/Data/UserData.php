<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\NamesAPerson;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;
use InvalidArgumentException;

/**
 * @see https://developer.zendesk.com/api-reference/ticketing/users/users/#json-format
 */
class UserData
{
    use NamesAPerson;

    /**
     * Give `name`, or a first name, a last name or both; see fullName(). Every parameter has a
     * default so that `new UserData(name: …, email: …)` works, but the email address is required.
     *
     * @throws InvalidArgumentException without a name or with an empty email address.
     */
    public function __construct(
        public string $firstName = '',
        public string $lastName = '',
        public string $email = '',
        public ?string $phone = null,
        public ?UserRole $role = null,
        public ?string $name = null,
    ) {
        $this->assertNameAndEmail();
    }

    /**
     * The `role` key is sent only when a role was given: Zendesk matches an
     * existing user by email, so a default role would change that user's role.
     *
     * @return array<string, string>
     */
    public function toPayload(): array
    {
        return array_filter([
            'name' => $this->fullName(),
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
