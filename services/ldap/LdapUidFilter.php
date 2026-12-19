<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * The search filter that finds a directory entry by the LDAP UID an account
 * stores (LDAP_ATTR_UID), for ldap/sync ({@see LdapService::lookupAccount()}).
 *
 * A binary attribute (`objectGUID`, {@see LdapConfig::$binaryAttributes}) is
 * stored as the hexadecimal of its bytes (`26b796dd94f1b84c…`); the filter
 * names each byte escaped (RFC 4515: `(objectGUID=\26\b7\96\dd…)`). A text
 * attribute (`entryUUID`) is escaped as a filter value: `*`, `(`, `)`, `\`
 * and NUL as `\2a`, `\28`, `\29`, `\5c`, `\00`.
 */
final class LdapUidFilter
{
    /**
     * Whether an entry can be searched for by $uid: always for a text
     * attribute, and for a binary one only when $uid is the hexadecimal of
     * whole bytes (an LDAP UID an admin entered in another form is not).
     */
    public static function isSearchable(LdapConfig $config, string $uid): bool
    {
        if ($uid === '') {
            return false;
        }
        return !self::isBinary($config) || preg_match('/^(?:[0-9a-fA-F]{2})+$/', $uid) === 1;
    }

    /**
     * The filter `(<LDAP_ATTR_UID>=<value>)` of $uid; call only for a UID
     * that {@see isSearchable()}.
     */
    public static function of(LdapConfig $config, string $uid): string
    {
        $value = self::isBinary($config)
            ? implode('', array_map(static fn (string $byte): string => '\\' . strtolower($byte), str_split($uid, 2)))
            : self::escape($uid);
        return '(' . $config->attrUid . '=' . $value . ')';
    }

    private static function isBinary(LdapConfig $config): bool
    {
        return in_array(strtolower($config->attrUid), $config->binaryAttributes, true);
    }

    /**
     * $value with the characters RFC 4515 reserves in a filter value escaped.
     */
    private static function escape(string $value): string
    {
        return strtr($value, ['\\' => '\\5c', '*' => '\\2a', '(' => '\\28', ')' => '\\29', "\0" => '\\00']);
    }
}
