<?php

namespace AlexanderPoellmann\LaravelZendesk\Tests\Fixtures;

use AlexanderPoellmann\LaravelZendesk\Data\AttachmentResponse;
use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/** A response with a nested data object and a typed collection, as an app might write one. */
class NestedResponse extends Data
{
    use KeepsRawPayload;

    /** @param  array<int, AttachmentResponse>  $attachments */
    public function __construct(
        public TicketResponse $ticket,
        #[DataCollectionOf(AttachmentResponse::class)]
        public array $attachments = [],
    ) {}
}
