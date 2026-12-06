<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Enums\Priority;

/**
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#json-format
 */
class TicketData
{
    /**
     * @param  array<int, string>  $uploads
     * @param  array<string, mixed>  $additionalAttributes
     */
    public function __construct(
        public string $subject,
        public string $body,
        public ?Priority $priority = null,
        public array $uploads = [],
        public array $additionalAttributes = [],
    ) {}

    /**
     * Without a priority, the `priority` key is left out; a `priority` in additionalAttributes
     * is then sent as given.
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
            'subject' => $this->subject,
            'comment' => $comment,
        ];

        if ($this->priority !== null) {
            $payload['priority'] = $this->priority->value;
        }

        return array_replace($this->additionalAttributes, $payload);
    }
}
