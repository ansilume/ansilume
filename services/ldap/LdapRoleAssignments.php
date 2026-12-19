<?php

declare(strict_types=1);

namespace app\services\ldap;

use yii\rbac\ManagerInterface;

/**
 * Sets the role assignments of an LDAP user to the roles their directory
 * groups map to, by the names the roles are stored under.
 *
 * A mapped name is looked up as the role table compares names (without
 * case and trailing blanks under utf8mb4_unicode_ci: `Admin`, `admin ` and
 * `admin` are one role) and compared by the name that role is stored
 * under. Up to 2.18.0 the names were compared as configured: a mapping to
 * `Admin` or `operator ` found the stored role, assigned it although the
 * user held it, and failed with a duplicate key (every web sign-in of the
 * user answered HTTP 500 and ldap/sync stopped at the user). A name that is
 * no role is skipped, logged ({@see UNKNOWN_ROLE_SKIPPED}) and reported to
 * the caller; up to 2.18.0 the audit entry listed it among the user's
 * roles.
 */
final class LdapRoleAssignments
{
    /** The log line of a mapped role that does not exist (sprintf: the role). */
    public const UNKNOWN_ROLE_SKIPPED = 'LDAP_ROLE_MAPPING or LDAP_DEFAULT_ROLE names the role "%s", which does not exist: skipped.';

    public function __construct(private readonly ManagerInterface $auth)
    {
    }

    /**
     * The stored names of the roles $names name, and the names that name no
     * role.
     *
     * @param list<string> $names
     * @return array{roles: list<string>, unknown: list<string>}
     */
    public function resolve(array $names): array
    {
        $roles = [];
        $unknown = [];
        foreach ($names as $name) {
            $role = $this->auth->getRole($name);
            if ($role === null) {
                $unknown[$name] = $name;
                continue;
            }
            $roles[self::key($role->name)] = $role->name;
        }
        return ['roles' => array_values($roles), 'unknown' => array_values($unknown)];
    }

    /**
     * What {@see apply()} would change, without changing anything.
     *
     * @param list<string> $target
     * @return array{added: list<string>, removed: list<string>, unknown: list<string>}
     */
    public function plan(int $userId, array $target): array
    {
        $resolved = $this->resolve($target);
        $wanted = [];
        foreach ($resolved['roles'] as $name) {
            $wanted[self::key($name)] = $name;
        }
        $held = [];
        foreach ($this->current($userId) as $name) {
            $held[self::key($name)] = $name;
        }
        return [
            'added' => array_values(array_diff_key($wanted, $held)),
            'removed' => array_values(array_diff_key($held, $wanted)),
            'unknown' => $resolved['unknown'],
        ];
    }

    /**
     * Set the user's assignments to $target: revoke the roles it does not
     * name, then assign those the user does not hold.
     *
     * @param list<string> $target
     * @return array{added: list<string>, removed: list<string>, unknown: list<string>, final: list<string>}
     */
    public function apply(int $userId, array $target): array
    {
        $plan = $this->plan($userId, $target);
        $removed = [];
        foreach ($plan['removed'] as $name) {
            $role = $this->auth->getRole($name);
            if ($role !== null && $this->auth->revoke($role, $userId)) {
                $removed[] = $name;
            }
        }
        $added = [];
        foreach ($plan['added'] as $name) {
            $role = $this->auth->getRole($name);
            if ($role !== null && $this->auth->getAssignment($role->name, $userId) === null) {
                $this->auth->assign($role, $userId);
                $added[] = $role->name;
            }
        }
        foreach ($plan['unknown'] as $name) {
            \Yii::warning(sprintf(self::UNKNOWN_ROLE_SKIPPED, $name), __METHOD__);
        }
        return ['added' => $added, 'removed' => $removed, 'unknown' => $plan['unknown'], 'final' => $this->current($userId)];
    }

    /**
     * The names of the roles assigned to the user, sorted.
     *
     * @return list<string>
     */
    public function current(int $userId): array
    {
        $names = array_map('strval', array_keys($this->auth->getAssignments($userId)));
        sort($names);
        return $names;
    }

    /**
     * How the role table compares a name: without case and trailing blanks.
     */
    private static function key(string $name): string
    {
        return mb_strtolower(rtrim($name), 'UTF-8');
    }
}
