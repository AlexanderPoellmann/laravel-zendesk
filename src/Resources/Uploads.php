<?php

namespace AlexanderPoellmann\LaravelZendesk\Resources;

use AlexanderPoellmann\LaravelZendesk\Actions\UploadAttachment;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\UploadResponse;

/**
 * File uploads for ticket and request comments, from `zendesk()->uploads()`.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-attachments/#upload-files
 */
class Uploads
{
    /** @internal Use `zendesk()->uploads()`. */
    public function __construct(
        private readonly UploadAttachment $uploadAttachmentAction,
    ) {}

    /** Upload with the configured credentials, for backends that require agent authentication. */
    public function create(AttachmentData $data): UploadResponse
    {
        return $this->uploadAttachmentAction->execute($data, authenticated: true);
    }

    /** Upload without credentials, as a contact form does. */
    public function createAnonymous(AttachmentData $data): UploadResponse
    {
        return $this->uploadAttachmentAction->execute($data, authenticated: false);
    }
}
