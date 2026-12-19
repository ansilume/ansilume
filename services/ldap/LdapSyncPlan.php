<?php

declare(strict_types=1);

namespace app\services\ldap;

use app\models\AuditLog;
use app\models\User;

/**
 * What one ldap/sync run found for each LDAP account, before it changes any:
 * the lookups of every account first, so that the run can stop before it
 * disables one.
 *
 * A base DN or a user filter that is valid but finds nobody, a service
 * account that lost its read rights on the users' OU, an OU outside the base
 * DN after a reorganisation and a changed LDAP_ATTR_UID all look to a sync
 * like "everyone left": up to 2.18.0 such a run disabled every LDAP account,
 * deleted every API token of them for good, and exited with 0. Now a run
 * that would disable more than LDAP_SYNC_MAX_MISSING_PERCENT of the active
 * LDAP accounts, and at least {@see GUARD_MIN} of them, because the
 * directory has no entry of them (or another entry under their name) stops
 * before it changes anything ({@see GUARD_REFUSED}); `--force` runs it all
 * the same. An account Active Directory disabled or let expire does not
 * count: the directory says so of each, which no setting of Ansilume can
 * make it say, and a refused run must not keep an offboarded user in.
 *
 * A run that would revoke a role from too many of the accounts that hold
 * it stops too ({@see LdapRoleRemovalGuard}, {@see refusals()}).
 */
final class LdapSyncPlan
{
    /**
     * Why ldap/sync stopped (sprintf: the accounts it would disable as
     * missing, the active LDAP accounts, LDAP_SYNC_MAX_MISSING_PERCENT).
     */
    public const GUARD_REFUSED = "[ldap] %d of %d active LDAP account(s) would be disabled because the directory has no entry of them, more than LDAP_SYNC_MAX_MISSING_PERCENT (%d%%) allows: sync stopped, no user changed. Check LDAP_BASE_DN, LDAP_USER_FILTER, LDAP_ATTR_UID and the service account's read rights with ldap/sync --dry-run; if these users did leave, run ldap/sync --force.\n";

    /** The fewest accounts disabled as missing that stop a run. */
    public const GUARD_MIN = 2;

    /** @var list<array{user: User, lookup: LdapLookupResult}> */
    private array $entries = [];

    /** @var array<string, array{holders: int, revoked: int}>|null {@see LdapRoleRemovalGuard::counts()} of the entries, once counted */
    private ?array $roleCounts = null;

    /**
     * @param int $activeAccounts the active LDAP accounts, looked up or not
     */
    public function __construct(private readonly int $activeAccounts)
    {
    }

    /**
     * The plan of a run over $users, LDAP accounts active or not.
     *
     * @param list<User> $users
     */
    public static function of(array $users): self
    {
        $active = 0;
        foreach ($users as $user) {
            $active += (int)$user->status === User::STATUS_ACTIVE ? 1 : 0;
        }
        return new self($active);
    }

    /**
     * Audit that the run stopped for $refusal (ldap.sync.refused), without a user.
     */
    public function auditRefusal(string $refusal, int $maxPercent): void
    {
        $this->audit([
            'looked_up' => count($this->entries),
            'active_accounts' => $this->activeAccounts,
            'max_missing_percent' => $maxPercent,
            'reason' => trim($refusal),
        ]);
    }

    /**
     * Why the run must stop before it changes anything, by either guard:
     * {@see guardRefusal()} (accounts disabled as missing) and
     * {@see LdapRoleRemovalGuard} (a role revoked from too many of its
     * holders). Empty when it may run.
     *
     * @return list<string>
     */
    public function refusals(LdapConfig $config): array
    {
        $refusals = [];
        $missing = $this->guardRefusal($config->syncMaxMissingPercent);
        if ($missing !== null) {
            $refusals[] = $missing;
        }
        $roles = LdapRoleRemovalGuard::refusalOf($this->refusedRoles($config), $config->syncMaxRoleRemovalPercent);
        if ($roles !== null) {
            $refusals[] = $roles;
        }
        return $refusals;
    }

    /**
     * Audit each guard that stops the run (ldap.sync.refused), without a
     * user: the missing accounts as {@see auditRefusal()} does, the roles
     * with `roles` ({role: {holders, revoked}}) and
     * `max_role_removal_percent`.
     */
    public function auditRefusals(LdapConfig $config): void
    {
        $missing = $this->guardRefusal($config->syncMaxMissingPercent);
        if ($missing !== null) {
            $this->auditRefusal($missing, $config->syncMaxMissingPercent);
        }
        $refused = $this->refusedRoles($config);
        $roles = LdapRoleRemovalGuard::refusalOf($refused, $config->syncMaxRoleRemovalPercent);
        if ($roles === null) {
            return;
        }
        $this->audit([
            'looked_up' => count($this->entries),
            'roles' => $refused,
            'max_role_removal_percent' => $config->syncMaxRoleRemovalPercent,
            'reason' => trim($roles),
        ]);
    }

    /**
     * The roles {@see LdapRoleRemovalGuard} stops the run for.
     *
     * @return array<string, array{holders: int, revoked: int}>
     */
    private function refusedRoles(LdapConfig $config): array
    {
        $auth = \Yii::$app->authManager;
        if ($auth === null || !$config->rolesAreManaged()) {
            return [];
        }
        $this->roleCounts ??= LdapRoleRemovalGuard::counts($this->entries, $auth);
        return LdapRoleRemovalGuard::refused($this->roleCounts, $config->syncMaxRoleRemovalPercent);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function audit(array $metadata): void
    {
        if (!\Yii::$app->has('auditService')) {
            return;
        }
        /** @var \app\services\AuditService $audit */
        $audit = \Yii::$app->get('auditService');
        $audit->log(AuditLog::ACTION_LDAP_SYNC_REFUSED, null, null, null, $metadata);
    }

    public function add(User $user, LdapLookupResult $lookup): void
    {
        $this->entries[] = ['user' => $user, 'lookup' => $lookup];
        $this->roleCounts = null;
    }

    /**
     * @return list<array{user: User, lookup: LdapLookupResult}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Whether the sync disables the active account $user as missing: the
     * directory has no entry of it, or another entry under its name
     * ({@see LdapAccountMatch::isClaimable()}).
     */
    public static function disablesAsMissing(User $user, LdapLookupResult $lookup): bool
    {
        if ((int)$user->status !== User::STATUS_ACTIVE) {
            return false;
        }
        if ($lookup->outcome === LdapLookupResult::MISSING) {
            return true;
        }
        return $lookup->user !== null && !LdapAccountMatch::isClaimable($user, $lookup->user);
    }

    /**
     * Whether the sync disables the active account $user at all: as missing,
     * or because the directory disabled it ({@see LdapLookupResult::DISABLED}).
     */
    public static function disables(User $user, LdapLookupResult $lookup): bool
    {
        return self::disablesAsMissing($user, $lookup)
            || ((int)$user->status === User::STATUS_ACTIVE && $lookup->outcome === LdapLookupResult::DISABLED);
    }

    /**
     * Why the run must stop before it changes anything ({@see GUARD_REFUSED}),
     * or null.
     */
    public function guardRefusal(int $maxPercent): ?string
    {
        $missing = 0;
        foreach ($this->entries as $entry) {
            $missing += self::disablesAsMissing($entry['user'], $entry['lookup']) ? 1 : 0;
        }
        if ($missing < self::GUARD_MIN || $missing * 100 <= $maxPercent * $this->activeAccounts) {
            return null;
        }
        return sprintf(self::GUARD_REFUSED, $missing, $this->activeAccounts, $maxPercent);
    }

    /**
     * Whether the run leaves no active superadmin where there is one: it
     * disables every active superadmin.
     */
    public function leavesNoSuperadmin(): bool
    {
        $disabled = [];
        foreach ($this->entries as $entry) {
            if (self::disables($entry['user'], $entry['lookup'])) {
                $disabled[] = (int)$entry['user']->id;
            }
        }
        if ($disabled === [] || !User::activeSuperadminExists()) {
            return false;
        }
        return !User::find()
            ->where(['is_superadmin' => true, 'status' => User::STATUS_ACTIVE])
            ->andWhere(['not in', 'id', $disabled])
            ->exists();
    }
}
