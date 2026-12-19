<?php

declare(strict_types=1);

namespace app\services\ldap;

use yii\rbac\ManagerInterface;

/**
 * What ldap/test-connection and the LDAP diagnostics (GET and POST
 * /api/v1/admin/ldap/test, `connection.role_mapping`) say of
 * LDAP_ROLE_MAPPING and LDAP_DEFAULT_ROLE: how many groups it maps, whether
 * the directory manages the roles of LDAP users, why it is invalid, and
 * what works but should be changed, and which keys name no group of the
 * directory (`missing_keys`, {@see LdapMappedGroups}).
 *
 * Up to 2.18.0 none of it was reported: a mapping that did not parse, a key
 * that is a group name any group of that name matches, and a role that does
 * not exist all looked alike in `ldap/test-user` ("Mapped roles").
 */
final class LdapRoleMappingCheck
{
    /**
     * A key that is a group name (sprintf: the key, the group search base,
     * the role): Active Directory keeps a `cn` unique only within its OU.
     */
    public const NAME_KEY = 'LDAP_ROLE_MAPPING maps the group name "%s": every group of that name under %s gives the role "%s", also one created in another OU. Map the group\'s DN instead.';

    /** A mapped role that does not exist (sprintf: the key, the role). */
    public const UNKNOWN_ROLE = 'LDAP_ROLE_MAPPING maps "%s" to the role "%s", which does not exist: it gives no role.';

    /** A default role that does not exist (sprintf: the role). */
    public const UNKNOWN_DEFAULT_ROLE = 'LDAP_DEFAULT_ROLE names the role "%s", which does not exist: it gives no role.';

    /**
     * $missingKeys: the keys that name no group of the directory
     * ({@see LdapMappedGroups::check()}), or null when they were not checked
     * (LDAP is not usable, the service bind or the read of a search base
     * failed).
     *
     * @param list<array{key: string, role: string, reason: string}>|null $missingKeys
     * @return array{groups: int, managed: bool, default_role: string, error: ?string, warnings: list<string>, missing_keys: list<array{key: string, role: string, reason: string}>|null}
     */
    public static function of(LdapConfig $config, ?ManagerInterface $auth, ?array $missingKeys = null): array
    {
        return [
            'groups' => count($config->roleMapping),
            'managed' => $config->rolesAreManaged(),
            'default_role' => $config->defaultRole,
            'error' => $config->roleMappingError,
            'warnings' => self::warnings($config, $auth),
            'missing_keys' => $missingKeys,
        ];
    }

    /**
     * @return list<string>
     */
    private static function warnings(LdapConfig $config, ?ManagerInterface $auth): array
    {
        $warnings = [];
        foreach ($config->mapping()->nameKeys() as $name) {
            $warnings[] = sprintf(self::NAME_KEY, $name, $config->groupSearchBase(), $config->roleMapping[$name]);
        }
        if ($auth === null) {
            return $warnings;
        }
        foreach ($config->roleMapping as $group => $role) {
            if ($auth->getRole($role) === null) {
                $warnings[] = sprintf(self::UNKNOWN_ROLE, (string)$group, $role);
            }
        }
        if ($config->defaultRole !== '' && $auth->getRole($config->defaultRole) === null) {
            $warnings[] = sprintf(self::UNKNOWN_DEFAULT_ROLE, $config->defaultRole);
        }
        return $warnings;
    }
}
