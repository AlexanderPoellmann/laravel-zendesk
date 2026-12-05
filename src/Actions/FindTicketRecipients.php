<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\TicketRecipients;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Throwable;

class FindTicketRecipients
{
    /** Zendesk's limit for ids per show_many request. */
    private const int USERS_PER_REQUEST = 100;

    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(TicketResponse $ticket): TicketRecipients
    {
        if (($ticket->requester_id ?? 0) < 1) {
            throw ZendeskException::missingRequester($ticket->id);
        }

        $ccIds = $this->ids($ticket->email_cc_ids);
        $followerIds = $this->ids($ticket->follower_ids);
        $emails = $this->emails($ticket->id, array_values(array_unique([$ticket->requester_id, ...$ccIds, ...$followerIds])));

        return new TicketRecipients(
            requester_id: $ticket->requester_id,
            requester_email: $emails[$ticket->requester_id],
            cc_emails: $this->pick($emails, $ccIds),
            follower_emails: $this->pick($emails, $followerIds),
        );
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_map(intval(...), $ids)));
    }

    /**
     * @param  array<int, string>  $emails
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function pick(array $emails, array $ids): array
    {
        $picked = array_intersect_key($emails, array_flip($ids));
        ksort($picked);

        return $picked;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, string> email addresses keyed by user ID
     */
    private function emails(int $ticketId, array $userIds): array
    {
        $found = [];

        try {
            foreach (array_chunk($userIds, self::USERS_PER_REQUEST) as $chunk) {
                $response = $this->clients->authenticated()->users()->findMany(['ids' => $chunk]);

                if (! isset($response->users) || ! is_array($response->users)) {
                    throw ZendeskException::unexpectedResponse('find ticket recipients', 'users');
                }

                foreach ($response->users as $user) {
                    if (isset($user->id) && is_string($user->email ?? null)) {
                        $found[(int) $user->id] = $user->email;
                    }
                }
            }
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('find ticket recipients', $exception);
        }

        $emails = [];

        foreach ($userIds as $id) {
            $emails[$id] = $this->normalise($found[$id] ?? null)
                ?? throw ZendeskException::unusableRecipientEmail($ticketId, $id);
        }

        return $emails;
    }

    /**
     * Trim, validate, then lowercase.
     *
     * Validation runs before lowercasing so that only an address that is
     * already valid is accepted. It allows ASCII addresses only, so ASCII
     * lowercasing cannot turn an invalid address into a valid one.
     */
    private function normalise(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $email = trim($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return strtolower($email);
    }
}
