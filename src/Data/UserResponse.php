<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;
use Spatie\LaravelData\Data;

class UserResponse extends Data
{
    public function __construct(
        public int $id,
        public ?string $url = null,
        public ?string $name = null,
        public ?string $email = null,
        public ?string $created_at = null,
        public ?string $updated_at = null,
        public ?string $time_zone = null,
        public ?string $iana_time_zone = null,
        public ?string $locale = null,
        public string $role = UserRoles::EndUser->value,
        public ?string $phone = null,
        public ?int $organization_id = null,
        public ?string $details = null,
        public ?string $notes = null,
        public ?string $ticket_restriction = null,
        public bool $verified = false,
        public bool $active = false,
        public bool $suspended = false,
        public bool $restricted_agent = true,
    ) {}

    /** Whether the user can act as an agent now: an active, unsuspended agent or admin. */
    public function isActiveAgent(): bool
    {
        return $this->active
            && ! $this->suspended
            && in_array($this->role, [UserRoles::Agent->value, UserRoles::Admin->value], true);
    }
}
