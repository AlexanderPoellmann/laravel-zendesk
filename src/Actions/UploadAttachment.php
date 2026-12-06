<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\UploadResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;

/**
 * POST /api/v2/uploads.json?filename={name} with the file contents as the body.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-attachments/#upload-files
 */
class UploadAttachment
{
    private const string OPERATION = 'upload attachment';

    /** The type v0.2 sent for every upload; used only when no MIME type is given. */
    private const string FALLBACK_CONTENT_TYPE = 'application/binary';

    public function __construct(private RequestRunner $runner) {}

    public function execute(AttachmentData $data, bool $authenticated = false): UploadResponse
    {
        if (! is_file($data->filePath)) {
            throw ZendeskException::attachmentNotFound($data->filePath);
        }

        $contents = is_readable($data->filePath) ? file_get_contents($data->filePath) : false;

        if ($contents === false) {
            throw ZendeskException::attachmentNotReadable($data->filePath);
        }

        $mimeType = trim($data->mimeType);

        $response = $this->runner->send(self::OPERATION, 'POST', 'uploads.json', [
            'query' => ['filename' => $data->fileName],
            'body' => $contents,
            'content_type' => $mimeType === '' ? self::FALLBACK_CONTENT_TYPE : $mimeType,
        ], $authenticated);
        $upload = $this->runner->requireKey($response, 'upload', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): UploadResponse => UploadResponse::from($upload));
    }
}
