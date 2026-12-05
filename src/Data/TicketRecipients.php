<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use Spatie\LaravelData\Data;

/**
 * The email addresses of a ticket's requester, CCs and followers.
 *
 * Addresses are trimmed and lowercased. CCs and followers are keyed by user ID
 * and sorted by it.
 */
class TicketRecipients extends Data
{
    /**
     * @param  array<int, string>  $cc_emails  from the ticket's `email_cc_ids`
     * @param  array<int, string>  $follower_emails  from the ticket's `follower_ids`
     */
    public function __construct(
        public int $requester_id,
        public string $requester_email,
        public array $cc_emails = [],
        public array $follower_emails = [],
    ) {}
}
