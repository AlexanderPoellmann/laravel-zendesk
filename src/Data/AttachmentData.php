<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

class AttachmentData
{
    public function __construct(
        public readonly string $filePath,
        public readonly string $mimeType,
        public readonly string $fileName,
    ) {}

    /** @return array{file: string, type: string, name: string} */
    public function toPayload(): array
    {
        return [
            'file' => $this->filePath,
            'type' => $this->mimeType,
            'name' => $this->fileName,
        ];
    }
}
