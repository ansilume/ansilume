<?php

declare(strict_types=1);

namespace app\services\ldap;

use yii\rbac\ManagerInterface;

/**
 * The texts of the console commands `ldap/test-connection`,
 * `ldap/test-user` and `ldap/sync` that describe roles, changes and the CA
 * file: kept here so that the command stays a controller.
 */
final class LdapConsoleLines
{
    /** ldap/test-user: a mapped role that does not exist (sprintf: the role). */
    public const TEST_USER_UNKNOWN_ROLE = '%s (no such role: gives none)';

    /**
     * ldap/test-user while LDAP_ROLE_MAPPING maps no group (sprintf: the roles
     * a new account gets): the roles of existing accounts are managed in
     * Ansilume.
     */
    public const TEST_USER_ROLES_NOT_MANAGED = 'not managed by the directory (LDAP_ROLE_MAPPING maps no group); a new account gets: %s';

    /**
     * ldap/test-user of a user none of whose groups is mapped, who gets
     * LDAP_DEFAULT_ROLE (sprintf: the role). Up to the AD campaign's fixes
     * it read `Mapped roles: viewer`, as if a group mapped the role.
     */
    public const TEST_USER_DEFAULT_ROLE = '(none: no group of the user is mapped); LDAP_DEFAULT_ROLE gives: %s';

    /**
     * The line of ldap/test-user under the mapped roles (sprintf: the roles
     * every signed-in user holds, LdapManagedRoles::defaultRoles(), less
     * those the line above names already). Up to 2.18.0 it said only
     * `Mapped roles: (none)` of a user in no mapped group, who signs in with
     * viewer all the same.
     */
    public const TEST_USER_DEFAULT_ROLES = '%s (every signed-in user holds it, whatever the directory groups map to: limit who may sign in with LDAP_USER_FILTER)';

    /** What ldap/sync changes of the roles (sprintf: the roles it adds, those it revokes). */
    public const SYNC_PREVIEW_ROLES = 'roles +%s -%s';

    /** An attribute ldap/sync changes (sprintf: the attribute, from, to). */
    public const SYNC_PREVIEW_ATTRIBUTE = '%s %s → %s';

    /** What --dry-run says of a user it would not change. */
    public const SYNC_PREVIEW_UNCHANGED = 'unchanged';

    /**
     * The `Role mapping:` line of ldap/test-connection while keys name no
     * group of the directory (sprintf: the groups the mapping maps, the keys
     * that name none, {@see LdapMappedGroups}); the `Error:` line names them.
     */
    public const ROLE_MAPPING_NOT_FOUND = '%d group(s), %d NOT FOUND';

    /** The CA file of ldap/test-connection while LDAP_CA_CERT and LDAPTLS_CACERT are empty. */
    public const CA_FILE_SYSTEM = '(LDAP_CA_CERT not set: the system CAs)';

    /**
     * The CA file of ldap/test-connection while LDAP_CA_CERT is empty and
     * the process has LDAPTLS_CACERT (sprintf: its path), which libldap
     * reads then. Up to the AD campaign's fixes the line said `the system
     * CAs`.
     */
    public const CA_FILE_LEGACY = "(LDAP_CA_CERT not set: LDAPTLS_CACERT '%s'; set LDAP_CA_CERT instead)";

    /**
     * The `Mapped roles:` line of ldap/test-user and, when the default roles
     * add one, its `Also holds:` line, each with its prefix and line feed.
     *
     * @param list<string> $defaultRoles the roles every signed-in user holds
     */
    public static function testUserRoles(LdapAuthResult $result, LdapConfig $config, array $defaultRoles, ?ManagerInterface $auth): string
    {
        $mapped = self::rolesLine($result->roles, $result->rolesManaged, $auth);
        if ($result->rolesManaged && $result->roles !== [] && $config->mapping()->rolesFor($result->groups, $result->groupDns, '') === []) {
            $mapped = sprintf(self::TEST_USER_DEFAULT_ROLE, $mapped);
        }
        $lines = '[ldap] Mapped roles: ' . $mapped . "\n";
        $more = array_values(array_diff($defaultRoles, $result->roles));
        if ($more !== []) {
            $lines .= '[ldap] Also holds:   ' . sprintf(self::TEST_USER_DEFAULT_ROLES, implode(', ', $more)) . "\n";
        }
        return $lines;
    }

    /**
     * The roles ldap/test-user and --dry-run name: each that does not exist
     * marked (TEST_USER_UNKNOWN_ROLE), and, without a mapping, that the
     * directory manages none (TEST_USER_ROLES_NOT_MANAGED).
     *
     * @param list<string> $roles
     */
    public static function rolesLine(array $roles, bool $managed, ?ManagerInterface $auth): string
    {
        $names = [];
        foreach ($roles as $role) {
            $names[] = $auth !== null && $auth->getRole($role) === null ? sprintf(self::TEST_USER_UNKNOWN_ROLE, $role) : $role;
        }
        $line = $names === [] ? '(none)' : implode(', ', $names);
        return $managed ? $line : sprintf(self::TEST_USER_ROLES_NOT_MANAGED, $line);
    }

    /**
     * What ldap/sync changes (or, with --dry-run, would change) of an
     * account: each attribute (SYNC_PREVIEW_ATTRIBUTE), then the roles
     * (SYNC_PREVIEW_ROLES).
     *
     * @param array<string, array{from: string, to: string}> $attributes
     * @param array{added: list<string>, removed: list<string>} $roles
     * @return list<string>
     */
    public static function changes(array $attributes, array $roles): array
    {
        $changes = [];
        foreach ($attributes as $field => $change) {
            $changes[] = sprintf(self::SYNC_PREVIEW_ATTRIBUTE, $field, $change['from'], $change['to']);
        }
        if ($roles['added'] !== [] || $roles['removed'] !== []) {
            $changes[] = sprintf(self::SYNC_PREVIEW_ROLES, self::listOrNone($roles['added']), self::listOrNone($roles['removed']));
        }
        return $changes;
    }

    /**
     * The `CA file:` of ldap/test-connection: LDAP_CA_CERT, else
     * LDAPTLS_CACERT of the process environment (CA_FILE_LEGACY), else the
     * system CAs (CA_FILE_SYSTEM).
     */
    public static function caFile(string $caCert): string
    {
        if ($caCert !== '') {
            return $caCert;
        }
        $legacy = getenv('LDAPTLS_CACERT');
        $legacy = is_string($legacy) ? trim($legacy) : '';
        return $legacy !== '' ? sprintf(self::CA_FILE_LEGACY, LdapSettings::shown($legacy)) : self::CA_FILE_SYSTEM;
    }

    /**
     * The `Role mapping:` line of ldap/test-connection: INVALID, the groups
     * the mapping maps, and ROLE_MAPPING_NOT_FOUND when keys name no group.
     *
     * @param list<array{key: string, role: string, reason: string}>|null $missingKeys
     */
    public static function roleMapping(int $groups, ?string $error, ?array $missingKeys): string
    {
        if ($error !== null) {
            return 'INVALID';
        }
        return $missingKeys !== null && $missingKeys !== []
            ? sprintf(self::ROLE_MAPPING_NOT_FOUND, $groups, count($missingKeys))
            : sprintf('%d group(s)', $groups);
    }

    /**
     * @param list<string> $names
     */
    private static function listOrNone(array $names): string
    {
        return $names === [] ? '(none)' : implode(',', $names);
    }
}
