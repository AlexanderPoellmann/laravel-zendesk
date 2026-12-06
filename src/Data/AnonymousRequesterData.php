<?php

namespace AlexanderPoellmann\LaravelZendesk\Data;

use AlexanderPoellmann\LaravelZendesk\Data\Concerns\NamesAPerson;
use InvalidArgumentException;

/**
 * @see https://developer.zendesk.com/documentation/ticketing/managing-tickets/creating-and-managing-requests/#creating-anonymous-requests
 */
class AnonymousRequesterData
{
    use NamesAPerson;

    /**
     * Give `name`, or a first name, a last name or both; see fullName(). Every parameter has a
     * default so that `new AnonymousRequesterData(name: …, email: …)` works, but the email
     * address is required.
     *
     * @throws InvalidArgumentException without a name or with an empty email address.
     */
    public function __construct(
        public readonly string $firstName = '',
        public readonly string $lastName = '',
        public readonly string $email = '',
        public readonly ?string $locale = null,
        public readonly ?string $name = null,
    ) {
        $this->assertNameAndEmail();
    }

    /** @return array{name: string, email: string, locale?: string} */
    public function toPayload(): array
    {
        return array_filter([
            'name' => $this->fullName(),
            'email' => $this->email,
            'locale' => $this->locale,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
