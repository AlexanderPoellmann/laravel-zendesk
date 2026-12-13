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
     * @param  int|null  $count  All matching tickets, not only those on this page. For a search it can exceed the 1,000 results Zendesk returns.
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
        return self::listed($payload, 'tickets');
    }

    /**
     * The page of tickets listed under $key, each with its requester if the users were sideloaded.
     *
     * Its name must not start with "from" or "collect": laravel-data calls such static methods for
     * from() and collect() and picks them by their parameters. For the same reason fromApi() keeps
     * its single parameter.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $payload
     * @param  string|null  $resultType  Skip entries whose `result_type` is not this one; null keeps every entry.
     *
     * @throws UnexpectedValueException A ticket entry is not a JSON object.
     */
    public static function listed(array $payload, string $key, ?string $resultType = null): self
    {
        $tickets = [];

        foreach (is_array($payload[$key] ?? null) ? $payload[$key] : [] as $ticket) {
            if (! is_array($ticket)) {
                throw new UnexpectedValueException('Expected each Zendesk ticket to be a JSON object.');
            }

            if ($resultType !== null && ($ticket['result_type'] ?? null) !== $resultType) {
                continue;
            }

            $tickets[] = TicketResponse::from($ticket)->attachRequester($payload['users'] ?? null);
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
