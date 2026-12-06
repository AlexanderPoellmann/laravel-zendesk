<?php

namespace AlexanderPoellmann\LaravelZendesk\Http;

use InvalidArgumentException;
use Stringable;

/**
 * Builds query strings byte for byte as v0.2 sent them through the upstream client
 * (Guzzle's Uri::withQueryValue()), so the port to Laravel's HTTP client changes nothing on the wire.
 *
 * Keys and values keep RFC 3986 unreserved characters, sub-delimiters (such as the comma in
 * "ids=1,2,3") and ":@/?" as they are; "=", "&" and "+" are percent-encoded, every other byte is
 * percent-encoded, and an existing "%XX" escape is left alone.
 *
 * @internal
 */
final class Query
{
    private const array SEPARATORS = ['=' => '%3D', '&' => '%26', '+' => '%2B'];

    private const string ENCODE = '/(?:[^a-zA-Z0-9_\-\.~!\$&\'\(\)\*\+,;=%:@\/\?]++|%(?![A-Fa-f0-9]{2}))/';

    /**
     * Merge the "include" and "sideload" lists into one comma-separated "include" parameter.
     *
     * "include" keeps its position, or is appended when only "sideload" was given.
     *
     * @param  array<array-key, mixed>  $query
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException "include" or "sideload" is not a list of names.
     */
    public static function withSideloads(array $query): array
    {
        $lists = array_intersect_key($query, ['include' => true, 'sideload' => true]);

        if ($lists === []) {
            return $query;
        }

        foreach ($lists as $key => $names) {
            if (! is_array($names)) {
                throw new InvalidArgumentException("The Zendesk query parameter [{$key}] must be a list of names, such as ['users', 'groups'].");
            }

            foreach ($names as $name) {
                if (! is_string($name) && ! is_int($name)) {
                    throw new InvalidArgumentException("The Zendesk query parameter [{$key}] must list names as strings.");
                }
            }
        }

        $query['include'] = implode(',', array_merge(...array_values($lists)));
        unset($query['sideload']);

        return $query;
    }

    /**
     * The query string without "?": null gives a bare key, true "1", false an empty value.
     *
     * @param  array<array-key, mixed>  $query
     *
     * @throws InvalidArgumentException A value is an array or another value without a string form.
     */
    public static function build(array $query): string
    {
        $pairs = [];

        foreach ($query as $key => $value) {
            $pair = self::encode((string) $key);

            if ($value !== null) {
                $pair .= '='.self::encode(self::string($key, $value));
            }

            $pairs[] = $pair;
        }

        return implode('&', $pairs);
    }

    private static function string(int|string $key, mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '',
            is_scalar($value), $value instanceof Stringable => (string) $value,
            default => throw new InvalidArgumentException("The Zendesk query parameter [{$key}] must be a string, number, boolean or null, ".get_debug_type($value).' given.'),
        };
    }

    private static function encode(string $value): string
    {
        return (string) preg_replace_callback(
            self::ENCODE,
            static fn (array $match): string => rawurlencode($match[0]),
            strtr($value, self::SEPARATORS),
        );
    }
}
