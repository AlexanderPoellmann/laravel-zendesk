<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\UploadResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class UploadAttachment
{
    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(AttachmentData $data, bool $authenticated = false): UploadResponse
    {
        if (! is_file($data->filePath)) {
            throw ZendeskException::attachmentNotFound($data->filePath);
        }

        try {
            $client = $authenticated ? $this->clients->authenticated() : $this->clients->anonymous();
            $response = $client->attachments()->upload($data->toPayload());

            if (! isset($response->upload)) {
                throw ZendeskException::unexpectedResponse('upload attachment', 'upload');
            }

            return UploadResponse::from($response->upload);
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('upload attachment', $exception);
        }
    }
}
