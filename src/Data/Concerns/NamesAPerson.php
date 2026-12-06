<?php

namespace AlexanderPoellmann\LaravelZendesk\Data\Concerns;

use InvalidArgumentException;

/**
 * The name and email address rules shared by UserData and AnonymousRequesterData, which
 * declare $firstName, $lastName, $email and $name.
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
            default => throw new InvalidArgumentException('A Zendesk user needs a name: give [name], [firstName] or [lastName].'),
        };
    }

    /** @throws InvalidArgumentException */
    private function assertNameAndEmail(): void
    {
        $this->fullName();

        if (trim($this->email) === '') {
            throw new InvalidArgumentException('A Zendesk user needs an email address, an empty [email] given.');
        }
    }
}
