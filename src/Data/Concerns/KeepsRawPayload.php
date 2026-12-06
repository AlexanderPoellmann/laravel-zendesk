<?php

namespace AlexanderPoellmann\LaravelZendesk\Data\Concerns;

/**
 * Keeps the payload a response object was built from, available as raw() but never in
 * toArray() or toJson(): only public properties are transformed.
 */
trait KeepsRawPayload
{
    /** @var array<array-key, mixed> */
    protected array $raw = [];

    /**
     * Data::from(); a single array payload is also kept as raw().
     */
    public static function from(mixed ...$payloads): static
    {
        $data = parent::from(...$payloads);

        if (count($payloads) === 1 && is_array($payloads[0])) {
            $data->raw = $payloads[0];
        }

        return $data;
    }

    /**
     * The payload this object was built from, with every field Zendesk sent, including
     * those this class has no property for.
     *
     * Empty when the object was not built from an array with from() or the package's operations.
     *
     * @return array<array-key, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
