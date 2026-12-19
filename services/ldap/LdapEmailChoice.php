<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\User;
use yii\validators\EmailValidator;

/**
 * The email address an LDAP account gets from the directory.
 *
 * An address Ansilume cannot store, as the email rules of {@see User}
 * refuse it (not an address of the form those rules take, longer than 255
 * characters, or the address of another account), never refuses the
 * sign-in: an existing account keeps its address, a new one gets an
 * address of the `ldap.local` domain made of its username. Up to 2.18.0 the
 * save of such an account failed, so a directory user whose mail was the
 * local admin's address, a non-ASCII address, or who had no mail and a
 * space or an umlaut in their name, could not sign in, and the audit entry
 * said auto-provisioning was disabled.
 */
final class LdapEmailChoice
{
    /** The domain of the addresses Ansilume makes for accounts without a usable one. */
    public const FALLBACK_DOMAIN = 'ldap.local';

    /** The directory's address is that of another Ansilume account. */
    public const TAKEN = 'The directory email address is that of another Ansilume account; the account keeps its address.';

    /** The directory's address is not one Ansilume stores. */
    public const INVALID = 'The directory email address is not one Ansilume accepts; the account keeps its address.';

    /**
     * Why the directory's address $email cannot be the address of the
     * account $userId (null: a new account), or null when it can.
     */
    public static function refusalOf(string $email, ?int $userId): ?string
    {
        if (mb_strlen($email, 'UTF-8') > 255 || !(new EmailValidator())->validate($email)) {
            return self::INVALID;
        }
        $query = User::find()->where(['email' => $email]);
        if ($userId !== null) {
            $query->andWhere(['<>', 'id', $userId]);
        }
        return $query->exists() ? self::TAKEN : null;
    }

    /**
     * The address of a new account: the directory's when it can be stored,
     * else `<username>@ldap.local` with the username reduced to letters,
     * digits, dots, hyphens and underscores, and a part of the hash of the
     * UID when that address is taken.
     */
    public static function forNewAccount(LdapAuthResult $result): string
    {
        if ($result->email !== '' && self::refusalOf($result->email, null) === null) {
            return $result->email;
        }
        $local = (string)preg_replace(['/[^a-z0-9._-]+/', '/\.{2,}/'], ['-', '.'], strtolower($result->username));
        $local = trim(substr(trim($local, '-.'), 0, 40), '-.');
        $local = $local !== '' ? $local : 'user';
        $address = $local . '@' . self::FALLBACK_DOMAIN;
        if (self::refusalOf($address, null) === null) {
            return $address;
        }
        return $local . '-' . substr(hash('sha256', $result->uid), 0, 12) . '@' . self::FALLBACK_DOMAIN;
    }
}
