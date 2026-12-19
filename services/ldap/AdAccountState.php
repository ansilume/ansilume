<?php

declare(strict_types=1);

namespace app\services\ldap;

/**
 * Whether Active Directory has disabled an account, or let it expire.
 *
 * Active Directory answers a search for a disabled or expired account like
 * one for any other: the entry is there, with the bit ACCOUNTDISABLE (0x2)
 * of `userAccountControl` set, or with `accountExpires` (a FILETIME, 100 ns
 * intervals since 1601-01-01 UTC) in the past. Only its bind is refused
 * (`data 533`, `data 701`). Up to 2.18.0 ldap/sync read neither, so an
 * account disabled in the directory, the usual first step of an
 * offboarding, kept its Ansilume account active: its sessions, its
 * remember-me cookie and its API tokens went on working, with its roles.
 * ldap/sync now disables such an account as it disables one the directory
 * no longer has, and a sign-in refuses it, also where a directory accepted
 * its bind.
 *
 * Only these two count. A lockout (`lockoutTime`) and a password that must
 * be changed (`pwdLastSet` 0) are passing states that the user or the
 * helpdesk ends; the bind refuses them. A directory without the attributes
 * (OpenLDAP) is never judged here. A value that is no number is not read.
 */
final class AdAccountState
{
    /** Why ldap/sync disables an account, and a sign-in refuses it: the bit ACCOUNTDISABLE of userAccountControl. */
    public const DISABLED = 'Account disabled in the directory (userAccountControl).';

    /** Why ldap/sync disables an account, and a sign-in refuses it: accountExpires lies in the past. */
    public const EXPIRED = 'Account expired in the directory (accountExpires).';

    /** The attributes that every user search asks for, so that the state can be read. */
    public const ATTRIBUTES = ['userAccountControl', 'accountExpires'];

    /** The bit of userAccountControl of a disabled account (ADS_UF_ACCOUNTDISABLE). */
    public const ACCOUNTDISABLE = 0x2;

    /** accountExpires of an account that never expires (besides 0): 0x7FFFFFFFFFFFFFFF. */
    public const NEVER_EXPIRES = '9223372036854775807';

    /** Seconds from 1601-01-01 (FILETIME's start) to 1970-01-01 (Unix time's). */
    public const FILETIME_UNIX_OFFSET = 11644473600;

    /** FILETIME intervals (100 ns) a second. */
    public const FILETIME_PER_SECOND = 10000000;

    /**
     * Why the directory no longer lets the account of $entry sign in at the
     * Unix time $now, or null: DISABLED, EXPIRED, or null for an account
     * that is neither (or whose directory has no such attributes).
     */
    public static function refusalOf(LdapEntry $entry, int $now): ?string
    {
        if (self::hasDisableBit($entry->first('userAccountControl'))) {
            return self::DISABLED;
        }
        return self::hasExpired($entry->first('accountExpires'), $now) ? self::EXPIRED : null;
    }

    /**
     * Whether userAccountControl (a signed 32-bit number as text) has the
     * bit ACCOUNTDISABLE.
     */
    private static function hasDisableBit(?string $userAccountControl): bool
    {
        if ($userAccountControl === null || preg_match('/^-?\d{1,11}$/', $userAccountControl) !== 1) {
            return false;
        }
        return ((int)$userAccountControl & self::ACCOUNTDISABLE) !== 0;
    }

    /**
     * Whether accountExpires (a FILETIME as text) lies at or before $now;
     * 0 and NEVER_EXPIRES never expire.
     */
    private static function hasExpired(?string $accountExpires, int $now): bool
    {
        if ($accountExpires === null || preg_match('/^\d{1,19}$/', $accountExpires) !== 1) {
            return false;
        }
        if ($accountExpires === '0' || $accountExpires === self::NEVER_EXPIRES) {
            return false;
        }
        $value = (int)$accountExpires;
        if ((string)$value !== ltrim($accountExpires, '0')) {
            // Beyond PHP's int range: later than every time PHP counts.
            return false;
        }
        return intdiv($value, self::FILETIME_PER_SECOND) - self::FILETIME_UNIX_OFFSET <= $now;
    }
}
