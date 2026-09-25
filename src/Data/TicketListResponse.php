<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use Spatie\LaravelData\Data;
use UnexpectedValueException;

class TicketListResponse extends Data
{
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

    public static function fromApi(object $response): self
    {
        $payload = (array) $response;
        $tickets = [];

        foreach ($payload['tickets'] ?? [] as $ticket) {
            if (! is_object($ticket) && ! is_array($ticket)) {
                throw new UnexpectedValueException('Expected each Zendesk ticket to be an object or array.');
            }

            $tickets[] = TicketResponse::from($ticket);
        }

        return new self(
            tickets: $tickets,
            count: isset($payload['count']) ? (int) $payload['count'] : null,
            next_page: isset($payload['next_page']) ? (string) $payload['next_page'] : null,
            previous_page: isset($payload['previous_page']) ? (string) $payload['previous_page'] : null,
            meta: isset($payload['meta']) ? (array) $payload['meta'] : [],
            links: isset($payload['links']) ? (array) $payload['links'] : [],
        );
    }
}
