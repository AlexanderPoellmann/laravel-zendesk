<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\NamesAPerson;
use InvalidArgumentException;

/**
 * The requester of a new ticket, given by email address: the safe choice for a contact form.
 *
 * Zendesk uses the user with this email address and makes no updates to existing users; only
 * when no such user exists does it create one, and that needs a name. users()->createOrUpdate()
 * would instead overwrite the name and role of an existing user.
 *
 * @see https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-updating-tickets/#creating-a-ticket-with-a-new-requester
 */
class TicketRequesterData
{
    use NamesAPerson;

    /**
     * The name follows the same rule as UserData (see fullName()), but is optional: without
     * one, the `name` key is left out, and Zendesk cannot create a user that does not exist.
     *
     * @throws InvalidArgumentException with an empty email address or a locale ID below 1.
     */
    public function __construct(
        public readonly string $email,
        public readonly string $firstName = '',
        public readonly string $lastName = '',
        public readonly ?string $name = null,
        public readonly ?int $localeId = null,
    ) {
        $this->assertEmail();

        if ($localeId !== null && $localeId < 1) {
            throw new InvalidArgumentException("A Zendesk locale ID must be positive, [{$localeId}] given.");
        }
    }

    /** @return array{name?: string, email: string, locale_id?: int} */
    public function toPayload(): array
    {
        return array_filter([
            'name' => $this->nameIfGiven(),
            'email' => $this->email,
            'locale_id' => $this->localeId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
