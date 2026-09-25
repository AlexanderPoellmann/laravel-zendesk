<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

class AttachmentData
{
    public function __construct(
        public string $filePath,
        public string $mimeType,
        public string $fileName,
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
