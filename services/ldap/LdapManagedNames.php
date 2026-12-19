<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\User;

/**
 * The username and the email address of an LDAP account bound to its
 * directory entry (it stores an LDAP UID) are the directory's: each sign-in
 * and ldap/sync set them to the entry's ({@see LdapUserProvisioner}), so the
 * Edit User form and PUT /api/v1/users/{id} refuse to change them
 * ({@see REFUSED}). Up to 2.18.0 both took a new username, and the next
 * ldap/sync, which looked accounts up by it, disabled the account, revoked
 * its roles and deleted its API tokens; the form said that the email could
 * not be edited while it could.
 *
 * An account an admin created for a directory user who has not signed in
 * yet (no LDAP UID) keeps both editable: its first sign-in takes the entry
 * of its username.
 */
final class LdapManagedNames
{
    /** Why a change is refused (sprintf: the attribute, `username` or `email`). */
    public const REFUSED = 'The %s of an LDAP account comes from the directory: change it there, and the next sign-in or ldap/sync brings it here.';

    /** The attributes the directory owns. */
    public const ATTRIBUTES = ['username', 'email'];

    /**
     * Whether the directory owns the username and email address of $user: an
     * LDAP account that stores an LDAP UID (as saved).
     */
    public static function apply(User $user): bool
    {
        return $user->isLdap() && trim((string)$user->getOldAttribute('ldap_uid')) !== '';
    }

    /**
     * Why $value may not become the $attribute of $user, or null: the
     * directory owns it and $value is not what is stored.
     */
    public static function refusalOf(User $user, string $attribute, string $value): ?string
    {
        if ($user->isNewRecord || !self::apply($user) || $value === (string)$user->getOldAttribute($attribute)) {
            return null;
        }
        return sprintf(self::REFUSED, $attribute);
    }

    /**
     * Why the username or the email address $user holds now may not be
     * saved ({@see refusalOf()} of the first that is refused), or null.
     */
    public static function changeRefusal(User $user): ?string
    {
        foreach (self::ATTRIBUTES as $attribute) {
            $refusal = self::refusalOf($user, $attribute, (string)$user->$attribute);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        return null;
    }
}
