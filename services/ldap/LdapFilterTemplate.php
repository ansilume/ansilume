<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Fills the placeholders of a configured search filter (LDAP_USER_FILTER,
 * LDAP_GROUP_FILTER) with an escaped value.
 *
 * Every `%s` and every `%1$s` takes the value, `%%` stands for one `%`, and
 * any other `%` makes the filter invalid. A filter that names the value
 * more than once works, as the usual Active Directory filter
 * `(&(objectCategory=person)(objectClass=user)(|(sAMAccountName=%s)(userPrincipalName=%s)))`
 * does. Up to 2.18.0 the client filled the filter with sprintf() and one
 * argument: two `%s` threw an ArgumentCountError and a stray `%` a
 * ValueError, so every directory sign-in answered HTTP 500, and the
 * `%1$s` that worked lost its `$s` to Docker Compose's interpolation of
 * `.env` unless the value was quoted in single quotes.
 */
final class LdapFilterTemplate
{
    /** Why a filter is refused (sprintf: the setting's name, then why). */
    public const INVALID = '%s is invalid: %s';

    /** A filter without a placeholder would answer every entry alike. */
    public const NO_PLACEHOLDER = 'it has no %s placeholder for the value.';

    /** A `%` that is no placeholder (sprintf: the sequence). */
    public const UNKNOWN_SEQUENCE = 'it holds "%s"; use %%s for the value and %%%% for a literal %%.';

    private const TOKEN = '/%(?:1\$s|s|%|.?)/s';

    /**
     * The filter with every placeholder replaced by $escapedValue.
     *
     * @throws LdapException with {@see problemOf()}'s text when the filter is invalid.
     */
    public static function fill(string $setting, string $template, string $escapedValue): string
    {
        $problem = self::problemOf($setting, $template);
        if ($problem !== null) {
            throw new LdapException($problem);
        }
        return (string)preg_replace_callback(
            self::TOKEN,
            static fn (array $match): string => $match[0] === '%%' ? '%' : $escapedValue,
            $template,
        );
    }

    /**
     * Why $template cannot be used as a filter, or null when it can.
     */
    public static function problemOf(string $setting, string $template): ?string
    {
        preg_match_all(self::TOKEN, $template, $matches);
        $placeholders = 0;
        foreach ($matches[0] as $token) {
            if ($token === '%s' || $token === '%1$s') {
                $placeholders++;
            } elseif ($token !== '%%') {
                return sprintf(self::INVALID, $setting, sprintf(self::UNKNOWN_SEQUENCE, $token));
            }
        }
        return $placeholders === 0 ? sprintf(self::INVALID, $setting, self::NO_PLACEHOLDER) : null;
    }
}
