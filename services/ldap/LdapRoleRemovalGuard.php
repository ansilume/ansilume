<?php

declare(strict_types=1);

namespace app\services\ldap;

use yii\rbac\ManagerInterface;

/**
 * The guard of ldap/sync against mass role removal: a run that would revoke
 * a role from more than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT of the LDAP
 * accounts that hold it, and from at least {@see GUARD_MIN} of them, stops
 * before it changes anything ({@see REFUSED}); `--force` runs it all the
 * same.
 *
 * A group filter that is valid but finds no group (`groupOfNames` where the
 * directory has `group`), a key of LDAP_ROLE_MAPPING with a typo, and a
 * mapped group that was moved to another OU or renamed (its DN key then
 * names no group) all look to a sync like "every user left the group": up
 * to the AD campaign's fixes such a run revoked the role from every LDAP
 * user who held it, every LDAP admin lost admin, and the run exited with 0.
 * The guard counts only the accounts whose entry the directory has and
 * whose roles the directory manages; the accounts a run disables lose every
 * role, and {@see LdapSyncPlan::guardRefusal()} guards those.
 */
final class LdapRoleRemovalGuard
{
    /**
     * Why ldap/sync stopped (sprintf: the roles it would revoke,
     * {@see ROLE_COUNT} joined by ", ", then LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT).
     */
    public const REFUSED = "[ldap] This sync would revoke %s, more than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT (%d%%) of the LDAP accounts that hold a role allows: sync stopped, no user changed. Check LDAP_GROUP_FILTER, LDAP_GROUP_BASE_DN and the keys of LDAP_ROLE_MAPPING with ldap/test-connection and ldap/sync --dry-run (a group moved or renamed in the directory has another DN); if these users did leave their groups, run ldap/sync --force.\n";

    /** One role of {@see REFUSED} (sprintf: the role, the accounts it would lose, the accounts that hold it). */
    public const ROLE_COUNT = 'the role "%s" from %d of %d LDAP account(s)';

    /** The fewest accounts losing one role that stop a run. */
    public const GUARD_MIN = 2;

    /**
     * For each role an LDAP account of $entries holds whose entry the
     * directory has and whose roles it manages: how many such accounts hold
     * it and from how many the sync would revoke it, by the role's stored
     * name.
     *
     * @param list<array{user: \app\models\User, lookup: LdapLookupResult}> $entries
     * @return array<string, array{holders: int, revoked: int}>
     */
    public static function counts(array $entries, ManagerInterface $auth): array
    {
        $assignments = new LdapRoleAssignments($auth);
        $counts = [];
        foreach ($entries as $entry) {
            $result = $entry['lookup']->user;
            if ($result === null || !$result->rolesManaged || !LdapAccountMatch::isClaimable($entry['user'], $result)) {
                continue;
            }
            $userId = (int)$entry['user']->id;
            $revoked = $assignments->plan($userId, $result->roles)['removed'];
            foreach ($assignments->current($userId) as $role) {
                $counts[$role] ??= ['holders' => 0, 'revoked' => 0];
                $counts[$role]['holders']++;
                $counts[$role]['revoked'] += in_array($role, $revoked, true) ? 1 : 0;
            }
        }
        ksort($counts);
        return $counts;
    }

    /**
     * The roles of $counts the guard stops a run for: revoked from at least
     * GUARD_MIN accounts and from more than $maxPercent of their holders.
     *
     * @param array<string, array{holders: int, revoked: int}> $counts
     * @return array<string, array{holders: int, revoked: int}>
     */
    public static function refused(array $counts, int $maxPercent): array
    {
        return array_filter(
            $counts,
            static fn (array $count): bool => $count['revoked'] >= self::GUARD_MIN
                && $count['revoked'] * 100 > $maxPercent * $count['holders'],
        );
    }

    /**
     * Why the run must stop ({@see REFUSED}) for the roles $refused, or null
     * when there are none.
     *
     * @param array<string, array{holders: int, revoked: int}> $refused
     */
    public static function refusalOf(array $refused, int $maxPercent): ?string
    {
        if ($refused === []) {
            return null;
        }
        $roles = [];
        foreach ($refused as $role => $count) {
            $roles[] = sprintf(self::ROLE_COUNT, (string)$role, $count['revoked'], $count['holders']);
        }
        return sprintf(self::REFUSED, implode(', ', $roles), $maxPercent);
    }
}
