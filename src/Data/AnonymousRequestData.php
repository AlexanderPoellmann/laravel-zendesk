<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Enums\Priority;

/**
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket-requests/#json-format
 */
class AnonymousRequestData
{
    /**
     * @param  array<int, string>  $uploads
     * @param  array<int, array{id: int, value: mixed}>  $customFields
     * @param  array<string, mixed>  $additionalAttributes
     */
    public function __construct(
        public AnonymousRequesterData $requester,
        public ?string $recipientEmailAddress,
        public string $subject,
        public string $body,
        public ?Priority $priority = null,
        public array $uploads = [],
        public array $customFields = [],
        public ?int $ticketFormId = null,
        public ?string $type = null,
        public array $additionalAttributes = [],
    ) {}

    /**
     * A null priority, a null or empty recipient and a null or empty type are left out; a
     * `priority` or `type` in additionalAttributes is then sent as given.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $comment = array_replace($this->additionalAttributes['comment'] ?? [], ['body' => $this->body]);

        if ($this->uploads !== []) {
            $comment['uploads'] = $this->uploads;
        }

        $payload = [
            'requester' => $this->requester->toPayload(),
            'subject' => $this->subject,
            'comment' => $comment,
        ];

        if ($this->priority !== null) {
            $payload['priority'] = $this->priority->value;
        }

        if ($this->recipientEmailAddress !== null && $this->recipientEmailAddress !== '') {
            $payload['recipient'] = $this->recipientEmailAddress;
        }

        if ($this->customFields !== []) {
            $payload['custom_fields'] = $this->customFields;
        }

        if ($this->ticketFormId !== null) {
            $payload['ticket_form_id'] = $this->ticketFormId;
        }

        if ($this->type !== null && $this->type !== '') {
            $payload['type'] = $this->type;
        }

        return array_replace($this->additionalAttributes, $payload);
    }
}
