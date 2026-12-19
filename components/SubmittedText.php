<?php

declare(strict_types=1);

namespace app\components;

/**
 * A text that a request body submits (a username, an auth source, a DN),
 * read without a plain (string) cast.
 *
 * A JSON body gives a list or an object as an array, and since PHP 8 a
 * (string) cast of an array warns ("Array to string conversion"), which the
 * error handlers turn into an exception: up to 2.18.0
 * PUT /api/v1/users/{id} with {"auth_source": ["ldap"]} or {"ldap_dn": ["x"]}
 * and POST /api/v1/admin/ldap/test with {"username": ["x"]} answered 500
 * instead of 422. A boolean and a float are no text either: (string) made
 * true "1" and 1.5 "1.5", which a username or a DN then stored.
 */
final class SubmittedText
{
    /** The 422 of a field that is no text (sprintf: the field). */
    public const NOT_TEXT = '%s must be a string.';

    /**
     * The text $value stands for: a string as it is, a whole number (int) as
     * its digits, and null as ''; null for anything else (a list, an object,
     * a boolean, a float), which the caller refuses with NOT_TEXT.
     */
    public static function of(mixed $value): ?string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        return is_int($value) ? (string)$value : null;
    }

    /**
     * The 422 message of $field when $body holds it as no text (NOT_TEXT),
     * else null; a field $body does not hold is no refusal.
     *
     * @param array<array-key, mixed> $body
     * @param list<string> $fields
     */
    public static function refusalOf(#[\SensitiveParameter] array $body, array $fields): ?string
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $body) && self::of($body[$field]) === null) {
                return sprintf(self::NOT_TEXT, $field);
            }
        }
        return null;
    }
}
