<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\components\SubmittedText;
use app\models\User;

/**
 * The LDAP fields of POST and PUT /api/v1/users: `ldap_dn` and `ldap_uid`
 * of an LDAP account, and the `role` of one whose roles the directory
 * manages. Each answer is why the request is refused (its 422), or null.
 */
final class LdapAccountFields
{
    /**
     * Copies ldap_dn and ldap_uid of $body onto the LDAP account $model, an
     * empty value as null; the caller checked that they are text
     * (SubmittedText::refusalOf()). Refused: an ldap_uid that is no
     * objectGUID while LDAP_ATTR_UID is objectGUID (LdapGuid::NOT_A_GUID).
     * One that another account has is refused by the model's rule
     * (User::LDAP_UID_TAKEN).
     *
     * @param array<string, mixed> $body
     */
    public static function apply(User $model, #[\SensitiveParameter] array $body): ?string
    {
        if (array_key_exists('ldap_dn', $body)) {
            $dn = (string)SubmittedText::of($body['ldap_dn']);
            $model->ldap_dn = $dn !== '' ? $dn : null;
        }
        if (!array_key_exists('ldap_uid', $body)) {
            return null;
        }
        $uid = (string)SubmittedText::of($body['ldap_uid']);
        $refusal = LdapGuid::refusalOfEntered($uid);
        if ($refusal === null) {
            // AD's GUID in its string form is stored as the directory sends it (LdapGuid).
            $model->ldap_uid = $uid !== '' ? LdapGuid::asEntered($uid) : null;
        }
        return $refusal;
    }

    /**
     * Why $role, the body's "role", may not be given to the existing account
     * $model (LdapManagedRoles::REFUSED), or null: a role it does not have
     * ($assigned) while the directory manages its roles, which the next
     * sign-in or ldap/sync would replace.
     *
     * @param list<string> $assigned the roles assigned to $model before the request
     */
    public static function roleRefusal(User $model, mixed $role, array $assigned): ?string
    {
        if (!is_string($role) || $role === '' || in_array($role, $assigned, true) || !LdapManagedRoles::apply($model)) {
            return null;
        }
        return LdapManagedRoles::REFUSED;
    }
}
