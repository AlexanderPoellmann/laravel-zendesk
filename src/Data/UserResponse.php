<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;
use Spatie\LaravelData\Data;

/**
 * A Zendesk user. A field Zendesk did not send is null.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/users/users/#json-format
 */
class UserResponse extends Data
{
    use KeepsRawPayload;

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
        public ?string $role = null,
        public ?string $phone = null,
        public ?int $organization_id = null,
        public ?string $details = null,
        public ?string $notes = null,
        public ?string $ticket_restriction = null,
        public ?bool $verified = null,
        public ?bool $active = null,
        public ?bool $suspended = null,
        public ?bool $restricted_agent = null,
    ) {}

    /**
     * Whether the user can act as an agent now: an active, unsuspended agent or admin.
     *
     * A field Zendesk did not send counts as "no": without `active` the user is not active,
     * without `suspended` not suspended, and without `role` not an agent.
     */
    public function isActiveAgent(): bool
    {
        return $this->active === true
            && $this->suspended !== true
            && in_array($this->role, [UserRoles::Agent->value, UserRoles::Admin->value], true);
    }
}
