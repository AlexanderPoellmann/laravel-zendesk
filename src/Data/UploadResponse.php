<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use Spatie\LaravelData\Data;

class UploadResponse extends Data
{
    use KeepsRawPayload;

    /** @param  array<array-key, mixed>  $attachments  The attachments as Zendesk sent them. */
    public function __construct(
        public string $token,
        public string $expires_at,
        public array $attachments,
    ) {
        //
    }
}
