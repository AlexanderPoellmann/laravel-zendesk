<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\KeepsRawPayload;
use Spatie\LaravelData\Data;

/**
 * A Zendesk ticket. A field Zendesk did not send is null; a list it did not send is empty.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/tickets/#json-format
 */
class TicketResponse extends Data
{
    use KeepsRawPayload;

    /** Not public, so not in toArray() or toJson(). */
    protected ?UserResponse $requester = null;

    /**
     * Lists keep their entries as Zendesk sent them, so their item type is mixed.
     *
     * @param  array<array-key, mixed>  $collaborator_ids
     * @param  array<array-key, mixed>  $follower_ids
     * @param  array<array-key, mixed>  $email_cc_ids
     * @param  array<array-key, mixed>  $tags
     * @param  array<array-key, mixed>  $custom_fields
     */
    public function __construct(
        public int $id,
        public ?string $url = null,
        public ?string $subject = null,
        public ?string $raw_subject = null,
        public ?string $description = null,
        public ?string $status = null,
        public ?int $custom_status_id = null,
        public ?string $type = null,
        public ?string $priority = null,
        public ?int $requester_id = null,
        public ?int $submitter_id = null,
        public ?int $assignee_id = null,
        public ?int $organization_id = null,
        public ?int $group_id = null,
        public ?string $recipient = null,
        public array $collaborator_ids = [],
        public array $follower_ids = [],
        public array $email_cc_ids = [],
        public array $tags = [],
        public array $custom_fields = [],
        public ?string $created_at = null,
        public ?string $updated_at = null,
        public ?string $due_at = null,
    ) {}

    /**
     * The requester, when the response came with its users: `tickets()->search()` always asks for
     * them, `find()` and `list()` with `['include' => ['users']]`.
     *
     * Null when the users were not sideloaded or the requester is not among them. Zendesk documents
     * side-loaded records as a top-level list of the response, but shows no search response with
     * them; if a search returned them elsewhere, this would be null as well.
     *
     * @see https://developer.zendesk.com/documentation/api-basics/working-with-data/side_loading/
     */
    public function requester(): ?UserResponse
    {
        return $this->requester;
    }

    /**
     * Pick the requester from the top-level `users` of the response this ticket came in.
     *
     * @internal
     *
     * @param  mixed  $users  As decoded; entries that are not objects with an `id` are ignored.
     * @return $this
     */
    public function attachRequester(mixed $users): static
    {
        if ($this->requester_id === null || ! is_array($users)) {
            return $this;
        }

        foreach ($users as $user) {
            if (is_array($user) && is_numeric($user['id'] ?? null) && (int) $user['id'] === $this->requester_id) {
                $this->requester = UserResponse::from($user);

                break;
            }
        }

        return $this;
    }
}
