<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;

class UserData
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $email,
        public ?string $phone = null,
        public ?UserRoles $role = null,
    ) {}

    public function fullName(): string
    {
        return $this->lastName.', '.$this->firstName;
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
