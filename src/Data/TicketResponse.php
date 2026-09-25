<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use Spatie\LaravelData\Data;

class TicketResponse extends Data
{
    public function __construct(
        public int $id,
        public ?string $url = null,
        public ?string $subject = null,
        public ?string $raw_subject = null,
        public ?string $description = null,
        public ?string $status = null,
        public ?int $custom_status_id = null,
        public ?string $type = null,
        public ?string $priority = null,
        public ?int $requester_id = null,
        public ?int $submitter_id = null,
        public ?int $assignee_id = null,
        public ?int $organization_id = null,
        public ?int $group_id = null,
        public ?string $recipient = null,
        public array $collaborator_ids = [],
        public array $follower_ids = [],
        public array $email_cc_ids = [],
        public array $tags = [],
        public array $custom_fields = [],
        public ?string $created_at = null,
        public ?string $updated_at = null,
        public ?string $due_at = null,
    ) {}
}
