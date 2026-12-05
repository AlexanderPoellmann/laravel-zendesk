<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

use RuntimeException;
use Throwable;

/** @phpstan-consistent-constructor */
class ZendeskException extends RuntimeException
{
    public static function authenticationFailed(?Throwable $previous = null): static
    {
        return new static('Zendesk authentication failed.', previous: $previous);
    }

    public static function badMethod(string $method): static
    {
        return new static("The Zendesk client method [{$method}] does not exist.");
    }

    public static function invalidAuthenticationMethod(string $method): static
    {
        return new static("Unsupported Zendesk authentication method [{$method}]. Use [auto], [basic], or [oauth].");
    }

    public static function missingConfiguration(string $key): static
    {
        return new static("Missing Zendesk configuration value [{$key}].");
    }

    public static function requestFailed(string $operation, Throwable $previous): static
    {
        return new static(
            message: "Zendesk operation [{$operation}] failed: {$previous->getMessage()}",
            previous: $previous,
        );
    }

    public static function unexpectedResponse(string $operation, string $property): static
    {
        return new static("Zendesk operation [{$operation}] returned a response without [{$property}].");
    }

    public static function attachmentNotFound(string $path): static
    {
        return new static("The attachment [{$path}] does not exist or is not a file.");
    }

    public static function missingRequester(int $ticketId): static
    {
        return new static("The Zendesk ticket [{$ticketId}] has no requester.");
    }

    public static function unusableRecipientEmail(int $ticketId, int $userId): static
    {
        return new static("The Zendesk user [{$userId}] on ticket [{$ticketId}] has no usable email address.");
    }

    public static function retriesCannotBeDisabled(string $factory): static
    {
        return new static("Zendesk retries cannot be disabled: the client factory [{$factory}] does not implement ControlsRetries.");
    }
}
