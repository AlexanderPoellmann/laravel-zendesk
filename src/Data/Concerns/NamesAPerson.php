<?php

namespace AlexanderPoellmann\LaravelZendesk\Data\Concerns;

use InvalidArgumentException;

/**
 * The name and email address rules shared by UserData, AnonymousRequesterData and
 * TicketRequesterData, which declare $firstName, $lastName, $email and $name.
 */
trait NamesAPerson
{
    /**
     * The name sent to Zendesk.
     *
     * A non-empty `name` is sent as given, only trimmed. Otherwise "Last, First" with both
     * parts trimmed; when one part is empty, only the other part, without a comma.
     *
     * @throws InvalidArgumentException when there is no name to send.
     */
    public function fullName(): string
    {
        return $this->nameIfGiven()
            ?? throw new InvalidArgumentException('A Zendesk user needs a name: give [name], [firstName] or [lastName].');
    }

    /** The name fullName() sends, or null when none was given. */
    private function nameIfGiven(): ?string
    {
        $name = trim($this->name ?? '');

        if ($name !== '') {
            return $name;
        }

        $firstName = trim($this->firstName);
        $lastName = trim($this->lastName);

        return match (true) {
            $firstName !== '' && $lastName !== '' => $lastName.', '.$firstName,
            $firstName !== '' => $firstName,
            $lastName !== '' => $lastName,
            default => null,
        };
    }

    /** @throws InvalidArgumentException */
    private function assertNameAndEmail(): void
    {
        $this->fullName();
        $this->assertEmail();
    }

    /** @throws InvalidArgumentException */
    private function assertEmail(): void
    {
        if (trim($this->email) === '') {
            throw new InvalidArgumentException('A Zendesk user needs an email address, an empty [email] given.');
        }
    }
}
