<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use Spatie\LaravelData\Data;

/**
 * A Zendesk request, such as an anonymous request. A field Zendesk did not send is null.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/#json-format
 */
class RequestResponse extends Data
{
    use KeepsRawPayload;

    /**
     * Lists keep their entries as Zendesk sent them, so their item type is mixed.
     *
     * @param  array<array-key, mixed>  $collaborator_ids
     * @param  array<array-key, mixed>  $email_cc_ids
     */
    public function __construct(
        public int $id,
        public ?string $url = null,
        public ?string $status = null,
        public ?string $type = null,
        public ?string $subject = null,
        public ?string $description = null,
        public ?int $requester_id = null,
        public array $collaborator_ids = [],
        public array $email_cc_ids = [],
        public ?string $created_at = null,
        public ?string $updated_at = null,
        public ?string $due_at = null,
        public ?string $priority = null,
        public ?int $organization_id = null,
        public ?string $recipient = null,
        public ?int $assignee_id = null,
        public ?int $custom_status_id = null,
        public ?bool $is_public = null,
    ) {}
}
