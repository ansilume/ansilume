<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Whether the directory has the group of every key of LDAP_ROLE_MAPPING,
 * for ldap/test-connection and the LDAP diagnostics (GET and POST
 * /api/v1/admin/ldap/test, `connection.role_mapping.missing_keys`).
 *
 * A key that names no group gives its role to nobody, and every sign-in and
 * ldap/sync then revoke that role from the users who held it through the
 * key. A DN key names the group where it is: a group moved to another OU or
 * renamed in the directory has another DN, so a routine move demoted every
 * user of the group at their next sign-in or the next ldap/sync. Up to the
 * AD campaign's fixes ldap/test-connection said OK of such a mapping, as of
 * a key with a typo. Now every key is looked up: a DN key by a read of its
 * entry, after a check that it lies under the group search base (the group
 * search finds no group outside it), and a name key by a search of the
 * group search base ({@see LdapClientInterface::hasGroupOfKey()}); a key
 * that names no group fails the check ({@see NOT_FOUND}).
 */
final class LdapMappedGroups
{
    /**
     * Why the check fails (sprintf: the number of keys, then each as
     * {@see KEY}, joined by "; ").
     */
    public const NOT_FOUND = '%d key(s) of LDAP_ROLE_MAPPING name no group of the directory: %s. No user gets the role of such a key, and each sign-in and ldap/sync revoke it from the users who hold it through that key. Correct the key (a group moved or renamed in the directory has another DN; ldap/test-user <member> lists the DNs of a user\'s groups) or remove it.';

    /** One key of {@see NOT_FOUND} (sprintf: the key, its role, why). */
    public const KEY = '"%s" (role "%s"): %s';

    /** A DN key whose entry the directory does not have. */
    public const NO_SUCH_DN = 'the directory has no entry of this DN';

    /** A DN key outside the group search base (sprintf: the group search base). */
    public const OUTSIDE_GROUP_BASE = 'this DN lies outside the group search base %s, where the group search never finds it';

    /** A name key that no entry under the group search base has (sprintf: the base, LDAP_GROUP_NAME_ATTR). */
    public const NO_SUCH_NAME = 'no entry under %s has this %s';

    /**
     * The keys of the mapping that name no group of the directory, each with
     * its role and why, and why the check failed (NOT_FOUND, or the error of
     * a lookup that failed: then the keys after it are not checked).
     *
     * @return array{missing: list<array{key: string, role: string, reason: string}>, error: ?string}
     */
    public static function check(LdapClientInterface $client, LdapConfig $config): array
    {
        $missing = [];
        foreach ($config->roleMapping as $key => $role) {
            $key = (string)$key;
            $reason = self::outsideGroupBase($config, $key);
            if ($reason === null) {
                $exists = $client->hasGroupOfKey($key);
                if ($exists === null) {
                    return ['missing' => $missing, 'error' => (string)$client->getLastError()];
                }
                $reason = $exists ? null : self::notFound($config, $key);
            }
            if ($reason !== null) {
                $missing[] = ['key' => $key, 'role' => $role, 'reason' => $reason];
            }
        }
        return ['missing' => $missing, 'error' => self::errorOf($missing)];
    }

    /**
     * NOT_FOUND for $missing, or null when it is empty.
     *
     * @param list<array{key: string, role: string, reason: string}> $missing
     */
    public static function errorOf(array $missing): ?string
    {
        if ($missing === []) {
            return null;
        }
        $keys = array_map(
            static fn (array $key): string => sprintf(self::KEY, $key['key'], $key['role'], $key['reason']),
            $missing,
        );
        return sprintf(self::NOT_FOUND, count($missing), implode('; ', $keys));
    }

    /**
     * OUTSIDE_GROUP_BASE when $key is a DN that does not lie under the group
     * search base, else null.
     */
    private static function outsideGroupBase(LdapConfig $config, string $key): ?string
    {
        $dn = LdapDistinguishedName::canonical($key);
        $base = LdapDistinguishedName::canonical($config->groupSearchBase());
        if ($dn === null || $base === null || $dn === $base || str_ends_with($dn, ',' . $base)) {
            return null;
        }
        return sprintf(self::OUTSIDE_GROUP_BASE, $config->groupSearchBase());
    }

    private static function notFound(LdapConfig $config, string $key): string
    {
        return LdapDistinguishedName::canonical($key) !== null
            ? self::NO_SUCH_DN
            : sprintf(self::NO_SUCH_NAME, $config->groupSearchBase(), $config->groupNameAttr);
    }
}
