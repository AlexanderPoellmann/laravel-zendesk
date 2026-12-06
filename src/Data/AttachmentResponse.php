<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use Spatie\LaravelData\Data;

class AttachmentResponse extends Data
{
    use KeepsRawPayload;

    public function __construct(
        public int $id,
        public string $file_name,
        public string $content_type,
        public string $url,
        public string $content_url,
    ) {
        //
    }
}
