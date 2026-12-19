<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Reads the answers of PHP's ldap extension into Ansilume's value objects,
 * for {@see PhpLdapClient}: a search entry into an {@see LdapEntry}, a page
 * of ldap_get_entries() into {@see LdapGroup}s.
 *
 * The ldap functions report a failure by a return value and a warning; each
 * call runs with the warning kept from the error handler, which would turn
 * it into an exception, and the return value is checked instead.
 */
final class LdapEntryReader
{
    /**
     * Convert an ldap_first_entry handle into the neutral LdapEntry value
     * object. Binary attributes (objectGUID etc., lower case in
     * $binaryAttributes) are hex-encoded for stable storage.
     *
     * @param list<string> $binaryAttributes
     */
    public static function entry(\LDAP\Connection $conn, \LDAP\ResultEntry $entry, array $binaryAttributes): LdapEntry
    {
        $dn = (string)LdapCall::silently(static fn () => ldap_get_dn($conn, $entry));
        $rawAttrs = LdapCall::silently(static fn () => ldap_get_attributes($conn, $entry));
        if (!is_array($rawAttrs)) {
            return new LdapEntry($dn, []);
        }
        $attrs = [];
        $count = (int)($rawAttrs['count'] ?? 0);
        for ($i = 0; $i < $count; $i++) {
            $rawName = $rawAttrs[$i] ?? '';
            $name = is_string($rawName) ? $rawName : '';
            if ($name === '') {
                continue;
            }
            $lower = strtolower($name);
            $values = self::values($conn, $entry, $name);
            if (in_array($lower, $binaryAttributes, true)) {
                $values = array_map(static fn (string $v): string => bin2hex($v), $values);
            }
            $attrs[$lower] = $values;
        }
        return new LdapEntry($dn, $attrs);
    }

    /**
     * The groups of a page of ldap_get_entries(): each entry's DN, and the
     * first value of the group name attribute $key ('' when it has none).
     *
     * @param array<int|string, mixed> $entries
     * @return list<LdapGroup>
     */
    public static function groups(array $entries, string $key): array
    {
        $groups = [];
        $count = (int)($entries['count'] ?? 0);
        for ($i = 0; $i < $count; $i++) {
            $row = $entries[$i] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $values = $row[$key] ?? null;
            $name = is_array($values) && is_scalar($values[0] ?? null) ? (string)$values[0] : '';
            $dn = $row['dn'] ?? '';
            $groups[] = new LdapGroup(is_string($dn) ? $dn : '', $name);
        }
        return $groups;
    }

    /**
     * Every value of one attribute, read with ldap_get_values_len so that
     * binary data (objectGUID) is kept as it is.
     *
     * @return list<string>
     */
    private static function values(\LDAP\Connection $conn, \LDAP\ResultEntry $entry, string $name): array
    {
        $values = LdapCall::silently(static fn () => ldap_get_values_len($conn, $entry, $name));
        if (!is_array($values)) {
            return [];
        }
        $out = [];
        $count = (int)($values['count'] ?? 0);
        for ($i = 0; $i < $count; $i++) {
            $out[] = (string)$values[$i];
        }
        return $out;
    }
}
