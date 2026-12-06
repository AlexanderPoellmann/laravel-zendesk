<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use Spatie\LaravelData\Data;

/**
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#json-format
 */
class CommentResponse extends Data
{
    use KeepsRawPayload;

    /**
     * @param  array<int, array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $via
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public int $id,
        public ?string $type = null,
        public ?string $body = null,
        public ?string $html_body = null,
        public ?string $plain_body = null,
        public ?bool $public = null,
        public ?int $author_id = null,
        public ?int $audit_id = null,
        public array $attachments = [],
        public array $via = [],
        public array $metadata = [],
        public ?string $created_at = null,
    ) {}
}
