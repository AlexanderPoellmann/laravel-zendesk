<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;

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
        public Priorities $priority = Priorities::Normal,
        public array $uploads = [],
        public array $additionalAttributes = [],
    ) {}

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $comment = array_replace($this->additionalAttributes['comment'] ?? [], ['body' => $this->body]);

        if ($this->uploads !== []) {
            $comment['uploads'] = $this->uploads;
        }

        return array_replace($this->additionalAttributes, [
            'subject' => $this->subject,
            'comment' => $comment,
            'priority' => $this->priority->value,
        ]);
    }
}
