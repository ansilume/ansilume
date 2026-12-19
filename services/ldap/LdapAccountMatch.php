<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\User;

/**
 * Which Ansilume account a directory entry is.
 *
 * The account whose `ldap_uid` is the entry's UID is the entry's. Without
 * one, an LDAP account of the same username is the entry's only while it
 * names no other UID: an account an administrator pre-created without a UID
 * (or with this entry's GUID in its string form, {@see LdapGuid}), or one
 * whose UID was the DN the directory still names. An LDAP account of that
 * username with another UID belongs to another directory entry, one that
 * was deleted and created again under the same name, and is never taken
 * over ({@see LdapUserProvisioner::UID_CONFLICT}).
 *
 * Usernames are the same when they are equal but for their case. The
 * column's collation (utf8mb4_unicode_ci) also holds `jurgen` and `jürgen`,
 * `strauss` and `strauß`, and `admin` and `admin ` for one value, which
 * Active Directory keeps apart: up to 2.18.0 the sign-in of `jürgen` took
 * the account of `jurgen`, and each sign-in of either wrote its own UID
 * into it.
 */
final class LdapAccountMatch
{
    /**
     * Whether two usernames name the same account: equal but for their case.
     */
    public static function sameName(string $a, string $b): bool
    {
        return mb_strtolower($a, 'UTF-8') === mb_strtolower($b, 'UTF-8');
    }

    /**
     * The account whose LDAP UID is $uid, equal but for its case, or null.
     * The column's collation would also take a UID that differs by an
     * accent (a DN the directory sent as the UID) for the same.
     */
    public static function accountOfUid(string $uid): ?User
    {
        /** @var list<User> $rows */
        $rows = User::find()->where(['ldap_uid' => $uid])->all();
        foreach ($rows as $row) {
            if (self::sameName((string)$row->ldap_uid, $uid)) {
                return $row;
            }
        }
        return null;
    }

    /**
     * The account whose username is $username ({@see sameName()}), of any
     * source and status, or null.
     */
    public static function accountNamed(string $username): ?User
    {
        /** @var User|null $row */
        $row = User::find()->where(['username' => $username])->one();
        return $row !== null && self::sameName((string)$row->username, $username) ? $row : null;
    }

    /**
     * The LDAP account named as the directory entry of $result, whatever
     * its UID, or null.
     */
    public static function ldapAccountNamed(LdapAuthResult $result): ?User
    {
        $row = self::accountNamed($result->username);
        return $row !== null && $row->auth_source === User::AUTH_SOURCE_LDAP ? $row : null;
    }

    /**
     * Whether the LDAP account $row, named as the entry of $result, is that
     * entry's: it names no UID, the entry's UID (in any form), or the DN the
     * entry has, which the account got as its UID while the directory did
     * not send the UID attribute.
     */
    public static function isClaimable(User $row, LdapAuthResult $result): bool
    {
        $stored = (string)$row->ldap_uid;
        return $stored === ''
            || $stored === $result->uid
            || LdapGuid::toStoredForm($stored) === $result->uid
            || $stored === $result->dn;
    }
}
