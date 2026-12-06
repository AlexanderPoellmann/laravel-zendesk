<?php

namespace AlexanderPoellmann\LaravelZendesk\Data\Concerns;

use Spatie\LaravelData\Resolvers\DataFromArrayResolver;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataConfig;

/**
 * Keeps the payload a response object was built from, available as raw() but never in
 * toArray() or toJson(): only public properties are transformed.
 *
 * raw() is filled whenever laravel-data creates the object from a single array, which goes
 * through fromArray(): from(), collect(), factory()->from(), validateAndCreate() and nested data
 * objects all keep their payload. It stays empty for an object built with `new`, from several
 * payloads or from something other than an array, and with magical creation switched off.
 *
 * @see https://spatie.be/docs/laravel-data/v4/as-a-data-transfer-object/creating-a-data-object
 */
trait KeepsRawPayload
{
    /** @var array<array-key, mixed> */
    protected array $raw = [];

    /**
     * laravel-data's magical creation method for an array: runs the class's pipeline with the
     * caller's creation context, as from() would, and keeps the array as raw().
     *
     * @param  array<array-key, mixed>  $payload
     * @param  CreationContext<static>  $context
     */
    public static function fromArray(array $payload, CreationContext $context): static
    {
        $properties = app(DataConfig::class)->getResolvedDataPipeline(static::class)->execute($payload, $context);

        /** @var static $data */
        $data = app(DataFromArrayResolver::class)->execute(static::class, $properties);
        $data->raw = $payload;

        return $data;
    }

    /**
     * The payload this object was built from, with every field Zendesk sent, including
     * those this class has no property for.
     *
     * Empty when the object was not built from a single array; see the trait's docblock.
     *
     * @return array<array-key, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
