<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use Spatie\LaravelData\Data;
use UnexpectedValueException;

class TicketListResponse extends Data
{
    use KeepsRawPayload;

    /**
     * @param  array<int, TicketResponse>  $tickets
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $links
     */
    public function __construct(
        public array $tickets,
        public ?int $count = null,
        public ?string $next_page = null,
        public ?string $previous_page = null,
        public array $meta = [],
        public array $links = [],
    ) {}

    /**
     * Build the page from a decoded list response; raw() returns the whole response.
     *
     * @param  array<array-key, mixed>  $payload
     *
     * @throws UnexpectedValueException A ticket entry is not a JSON object.
     */
    public static function fromApi(array $payload): self
    {
        $tickets = [];

        foreach (is_array($payload['tickets'] ?? null) ? $payload['tickets'] : [] as $ticket) {
            if (! is_array($ticket)) {
                throw new UnexpectedValueException('Expected each Zendesk ticket to be a JSON object.');
            }

            $tickets[] = TicketResponse::from($ticket);
        }

        $list = new self(
            tickets: $tickets,
            count: isset($payload['count']) ? (int) $payload['count'] : null,
            next_page: isset($payload['next_page']) ? (string) $payload['next_page'] : null,
            previous_page: isset($payload['previous_page']) ? (string) $payload['previous_page'] : null,
            meta: isset($payload['meta']) ? (array) $payload['meta'] : [],
            links: isset($payload['links']) ? (array) $payload['links'] : [],
        );
        $list->raw = $payload;

        return $list;
    }
}
