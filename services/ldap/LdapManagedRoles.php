<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\User;
use yii\rbac\BaseManager;

/**
 * The roles of an LDAP account while LDAP_ROLE_MAPPING maps a group are the
 * directory's: each sign-in and ldap/sync set them to what the user's groups
 * map to ({@see LdapUserProvisioner}), so the Edit User form and
 * PUT /api/v1/users/{id} refuse to give such an account another role
 * ({@see REFUSED}). Up to 2.18.0 both took it and said so, and the next
 * sign-in or ldap/sync replaced it without a word: an admin who demoted a
 * directory user from operator to viewer saw the change saved, and the user
 * had operator again at their next sign-in.
 *
 * Without a mapping the roles of LDAP accounts are managed in Ansilume, and
 * a new account (Edit User's New User, POST /api/v1/users) takes a role in
 * either case.
 */
final class LdapManagedRoles
{
    /** Why another role is refused. */
    public const REFUSED = 'The roles of this LDAP account come from its directory groups (LDAP_ROLE_MAPPING): change its groups in the directory, and the next sign-in or ldap/sync brings the roles here.';

    /**
     * Whether the directory manages the roles of the existing account $user:
     * an LDAP account while LDAP is enabled and LDAP_ROLE_MAPPING maps a
     * group (LdapConfig::rolesAreManaged()).
     */
    public static function apply(User $user): bool
    {
        return !$user->isNewRecord && $user->isLdap() && self::directoryManagesRoles();
    }

    /**
     * The roles every signed-in user holds whatever their directory groups
     * map to: the auth manager's default roles (viewer), which a mapping
     * neither gives nor takes. `ldap/test-user` and
     * POST /api/v1/admin/ldap/test name them (`default_roles`): up to 2.18.0
     * both said `(none)` of a user in no mapped group, who could read
     * everything that no team restricts.
     *
     * @return list<string>
     */
    public static function defaultRoles(): array
    {
        $auth = \Yii::$app->authManager;
        return $auth instanceof BaseManager ? array_values(array_map('strval', $auth->getDefaultRoles())) : [];
    }

    /**
     * Whether sign-ins and ldap/sync set the roles of LDAP accounts: LDAP is
     * enabled and LDAP_ROLE_MAPPING maps a group.
     */
    public static function directoryManagesRoles(): bool
    {
        if (!\Yii::$app->has('ldapService')) {
            return false;
        }
        $ldap = \Yii::$app->get('ldapService');
        if (!$ldap instanceof LdapService) {
            return false;
        }
        $config = $ldap->getConfig();
        return $config->enabled && $config->rolesAreManaged();
    }
}
