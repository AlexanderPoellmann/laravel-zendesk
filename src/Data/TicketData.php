<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Support\StringList;
use InvalidArgumentException;

/**
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#json-format
 */
class TicketData
{
    /**
     * Without $requester or $requesterId, Zendesk makes the authenticated user the requester.
     *
     * @param  array<int, string>  $uploads
     * @param  array<string, mixed>  $additionalAttributes
     * @param  list<string>  $tags  Sent as `tags`, which replaces the tags Zendesk would set.
     * @param  array<int, array{id: int, value: mixed}>  $customFields  As AnonymousRequestData's: sent as given.
     * @param  string|null  $type  "problem", "incident", "question" or "task".
     *
     * @throws InvalidArgumentException with both $requester and $requesterId, an ID below 1, or a tag that is not a non-empty string.
     */
    public function __construct(
        public string $subject,
        public string $body,
        public ?Priority $priority = null,
        public array $uploads = [],
        public array $additionalAttributes = [],
        public ?TicketRequesterData $requester = null,
        public ?int $requesterId = null,
        public array $tags = [],
        public array $customFields = [],
        public ?string $externalId = null,
        public ?int $ticketFormId = null,
        public ?int $brandId = null,
        public ?int $groupId = null,
        public ?int $assigneeId = null,
        public ?string $type = null,
    ) {
        if ($requester !== null && $requesterId !== null) {
            throw new InvalidArgumentException('A Zendesk ticket takes either a [requester] or a [requesterId], not both.');
        }

        foreach (['requesterId' => $requesterId, 'ticketFormId' => $ticketFormId, 'brandId' => $brandId, 'groupId' => $groupId, 'assigneeId' => $assigneeId] as $field => $id) {
            if ($id !== null && $id < 1) {
                throw new InvalidArgumentException("The Zendesk ticket field [{$field}] must be a positive ID, [{$id}] given.");
            }
        }

        StringList::assertNonEmptyStrings($tags, 'The Zendesk ticket [tags] must be a list of strings.', 'Every Zendesk ticket tag must be a non-empty string.');
    }

    /**
     * A named field that is null or empty is left out, so the same key in additionalAttributes is
     * sent as given; a named field that is set wins over it. The same holds for `priority`.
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

        $fields = array_filter([
            'requester' => $this->requester?->toPayload(),
            'requester_id' => $this->requesterId,
            'tags' => $this->tags,
            'custom_fields' => $this->customFields,
            'external_id' => $this->externalId,
            'ticket_form_id' => $this->ticketFormId,
            'brand_id' => $this->brandId,
            'group_id' => $this->groupId,
            'assignee_id' => $this->assigneeId,
            'type' => $this->type,
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        return array_replace($this->additionalAttributes, $payload, $fields);
    }
}
