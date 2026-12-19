<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Looks up the group a key of LDAP_ROLE_MAPPING names, for
 * {@see PhpLdapClient::hasGroupOfKey()}: a DN key by a read of that entry
 * (base scope), a name key by a subtree search of the group search base for
 * an entry whose LDAP_GROUP_NAME_ATTR has that name. Neither asks for an
 * attribute (`1.1`).
 */
final class LdapGroupKeyRead
{
    /** Why the lookup of a key failed (sprintf: the key); the directory's error follows. */
    public const FAILED = 'Looking up the group of the LDAP_ROLE_MAPPING key "%s" failed';

    /**
     * The results of a read that say the DN names no entry: noSuchObject
     * (32, also when an RDN above it does not exist) and invalidDNSyntax
     * (34, a key the directory cannot read as a DN).
     */
    public const NO_ENTRY_CODES = [32, 34];

    /**
     * Whether the directory has the group of $key, on the bound connection
     * $conn: `exists` true or false, or null with the reason in `error`
     * when the lookup failed.
     *
     * @return array{exists: ?bool, error: ?string}
     */
    public static function of(\LDAP\Connection $conn, LdapConfig $config, string $key): array
    {
        $isDn = LdapDistinguishedName::canonical($key) !== null;
        $start = microtime(true);
        $result = LdapCall::silently(static fn () => $isDn
            ? ldap_read($conn, $key, '(objectClass=*)', ['1.1'])
            : ldap_search($conn, $config->groupSearchBase(), self::nameFilter($config, $key), ['1.1'], 0, 0, -1, LDAP_DEREF_NEVER));
        $code = (int)LdapCall::silently(static fn () => ldap_errno($conn));
        if ($isDn && in_array($code, self::NO_ENTRY_CODES, true)) {
            return ['exists' => false, 'error' => null];
        }
        if (!$result instanceof \LDAP\Result || $code !== 0) {
            $error = LdapConnector::errorOf($conn, sprintf(self::FAILED, $key), $config->timeout, microtime(true) - $start);
            return ['exists' => null, 'error' => $error];
        }
        $count = LdapCall::silently(static fn () => ldap_count_entries($conn, $result));
        return ['exists' => $count > 0, 'error' => null];
    }

    /**
     * `(<LDAP_GROUP_NAME_ATTR>=<name>)`, the name escaped.
     */
    public static function nameFilter(LdapConfig $config, string $name): string
    {
        return '(' . $config->groupNameAttr . '=' . ldap_escape($name, '', LDAP_ESCAPE_FILTER) . ')';
    }
}
