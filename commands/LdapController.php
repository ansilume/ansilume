<?php

declare(strict_types=1);

namespace app\commands;

use app\components\ErrorText;
use app\models\User;
use app\services\ldap\LdapAccountMatch;
use app\services\ldap\LdapAuthResult;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapConsoleLines;
use app\services\ldap\LdapLookupResult;
use app\services\ldap\LdapManagedRoles;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSyncPlan;
use app\services\ldap\LdapSyncStatus;
use app\services\ldap\LdapUserProvisioner;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * LDAP maintenance commands.
 *
 * Usage:
 *   php yii ldap/test-connection           — verify the directory is reachable and the service bind works
 *   php yii ldap/test-user <username>      — look up a single user (no password needed)
 *   php yii ldap/sync                      — reconcile every LDAP-backed user with the directory:
 *                                            update attributes/roles, disable accounts the directory
 *                                            no longer has, re-enable the ones it disabled once the
 *                                            directory has them again.
 *   php yii ldap/sync --dry-run            — same as above, but reports without making changes.
 *   php yii ldap/sync --force              — disables the accounts it finds missing even when they
 *                                            exceed LDAP_SYNC_MAX_MISSING_PERCENT (LdapSyncPlan), and
 *                                            revokes roles beyond LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT
 *                                            (LdapRoleRemovalGuard).
 *
 * Run `php yii ldap/sync` from cron (e.g. nightly) so accounts that have been
 * removed or disabled in the directory lose their Ansilume access too.
 *
 * A user search that ran and found no entry, and an account Active Directory
 * disabled or let expire, disable an account; a lookup that fails changes
 * nothing and counts an error, a failed service bind stops the run. An
 * account deactivated in Ansilume stays inactive (SYNC_LEFT_INACTIVE,
 * CLAUDE.md security rule 15). The command exits non-zero whenever it
 * counted an error or printed an alert.
 */
class LdapController extends Controller
{
    /**
     * ldap/sync while LDAP is enabled but its host or base DN is not set: it
     * looks up no user, changes nothing and exits with ExitCode::CONFIG (78).
     */
    public const SYNC_NOT_USABLE = "[ldap] LDAP is enabled but not fully configured (host or base DN missing): sync stopped, no user changed.\n";

    /**
     * The service bind failed, so no lookup can succeed: ldap/sync stops
     * before the user it was about to sync (the reason, then the number of
     * users it did not sync), counts one error and exits non-zero.
     */
    public const SYNC_BIND_FAILED = "[ldap] Service bind failed (%s): sync stopped, %d user(s) left unchanged.\n";

    /**
     * A user whose lookup failed (the username, then the reason): ldap/sync
     * leaves the account, its roles and its API tokens as they are, and
     * counts an error.
     */
    public const SYNC_LOOKUP_FAILED = "  - %s: lookup failed → left unchanged (%s)\n";

    /**
     * A user the directory has whose account was deactivated in Ansilume, not
     * by ldap/sync (the username; LdapUserProvisioner::staysInactive()):
     * ldap/sync updates what the directory says of it (DN, email, roles) but
     * leaves it inactive, and counts it as updated, not as re-enabled.
     * --dry-run prints the same line.
     */
    public const SYNC_LEFT_INACTIVE = "  - %s: deactivated in Ansilume, not by ldap/sync → left inactive\n";

    /**
     * ldap/sync while LDAP_ROLE_MAPPING is invalid (the reason,
     * LdapRoleMapping::INVALID), or a transport or account setting cannot be
     * used (LdapSettings, LdapHosts): it looks up no user, changes nothing
     * and exits with ExitCode::CONFIG (78). Up to 2.18.0 such a mapping
     * became an empty one and the sync revoked every mapped role.
     */
    public const SYNC_CONFIG_INVALID = "[ldap] %s: sync stopped, no user changed.\n";

    /**
     * A user whose update failed with an error (the username, then
     * ErrorText's text of it, a database error by its SQLSTATE and code
     * only): ldap/sync counts an error and goes on with the next user. Up to
     * 2.18.0 the error ended the run, and the users after it were not
     * synced, not even those the directory no longer has.
     */
    public const SYNC_USER_FAILED = "  - %s: update failed → counted as an error (%s)\n";

    /** A user ldap/sync disables because the directory has no entry of them (the username, the reason). */
    public const SYNC_DISABLE_MISSING = "  - %s: missing in directory → DISABLE (%s)\n";

    /**
     * A user ldap/sync disables because Active Directory disabled the
     * account or let it expire (the username, AdAccountState::DISABLED or
     * EXPIRED). Up to 2.18.0 such an account stayed active.
     */
    public const SYNC_DISABLE_DIRECTORY = "  - %s: disabled in the directory → DISABLE (%s)\n";

    /** A user ldap/sync would disable whose account is inactive already (the username). */
    public const SYNC_ALREADY_INACTIVE = "  - %s: missing, already inactive — skipped\n";

    /**
     * ldap/sync while LDAP_ENABLED=false and active LDAP accounts exist (their
     * number): it exits with ExitCode::CONFIG (78).
     */
    public const SYNC_DISABLED_WITH_ACCOUNTS = "[ldap] LDAP is disabled, but %d active LDAP account(s) keep their sessions and API tokens, and nothing disables those the directory no longer has: deactivate them in Ansilume, or enable LDAP again.\n";

    /**
     * After an ldap/sync that disabled the last active superadmin: it exits
     * non-zero. The account stays disabled; a local superadmin signs in, or
     * `php yii setup/admin` creates one.
     */
    public const SYNC_NO_SUPERADMIN_LEFT = "[ldap] No active superadmin is left after this sync: sign in with a local superadmin, or run php yii setup/admin to create one.\n";

    /** SYNC_NO_SUPERADMIN_LEFT of --dry-run. */
    public const SYNC_WOULD_LEAVE_NO_SUPERADMIN = "[ldap] This sync would leave no active superadmin: keep a local superadmin before it runs.\n";

    /**
     * The last line of ldap/sync: the users it changed (updated), those it
     * found without a change (unchanged; up to 2.18.0 counted as updated),
     * disabled, activated again, and the errors.
     */
    public const SYNC_DONE = "[ldap] Done. updated=%d unchanged=%d disabled=%d re-enabled=%d errors=%d\n";

    /**
     * SYNC_DONE of a run that SYNC_BIND_FAILED stopped. Up to the AD
     * campaign's fixes such a run ended with `Done.`, which the output of
     * `docker compose exec` could print before the line that it stopped.
     */
    public const SYNC_STOPPED = "[ldap] Stopped at the failed service bind. updated=%d unchanged=%d disabled=%d re-enabled=%d errors=%d\n";

    /**
     * A user ldap/sync changed (the username, then what it changed:
     * LdapConsoleLines::changes(), and `RE-ENABLED`). Up to the AD
     * campaign's fixes only --dry-run named the changes.
     */
    public const SYNC_CHANGED = "  - %s: updated: %s\n";

    /**
     * The line of a user --dry-run finds (the username, the DN, the roles the
     * groups map to, then what would change: LdapConsoleLines::changes() or
     * LdapConsoleLines::SYNC_PREVIEW_UNCHANGED).
     */
    public const SYNC_PREVIEW = "  - %s: present (dn=%s, roles=%s)%s\n";

    /** Whether a failed service bind stopped the lookups of this run. */
    private bool $stoppedAtBind = false;

    /**
     * @var bool When true, sync prints planned changes but commits nothing.
     */
    public bool $dryRun = false;

    /**
     * @var bool When true, sync disables the accounts it finds missing even
     *     when they exceed LDAP_SYNC_MAX_MISSING_PERCENT (LdapSyncPlan), and
     *     revokes roles beyond LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT
     *     (LdapRoleRemovalGuard).
     */
    public bool $force = false;

    public function options($actionID): array
    {
        $opts = parent::options($actionID);
        if ($actionID === 'sync') {
            $opts[] = 'dryRun';
            $opts[] = 'force';
        }
        return $opts;
    }

    /**
     * @return array<string, string>
     */
    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['dry-run' => 'dryRun']);
    }

    public function actionTestConnection(): int
    {
        $svc = $this->ldap();
        if ($svc === null) {
            $this->stderr("[ldap] Service not registered.\n");
            return ExitCode::CONFIG;
        }
        $diag = $svc->diagnose();
        $this->printDiagnostic($diag);

        if ($diag['error'] !== null) {
            $this->stderr("[ldap] Error:             {$diag['error']}\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
        return $diag['service_bind'] ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Render the LdapService::diagnose() output as aligned operator-readable lines.
     *
     * @param array<string, mixed> $diag
     */
    private function printDiagnostic(array $diag): void
    {
        /** @var array{groups: int, managed: bool, default_role: string, error: ?string, warnings: list<string>, missing_keys: list<array{key: string, role: string, reason: string}>|null} $mapping */
        $mapping = $diag['role_mapping'];
        $rows = [
            'Enabled' => $this->yesNo((bool)$diag['enabled']),
            'Host' => $this->orMissing((string)$diag['host']),
            'Port' => (string)$diag['port'],
            'URI' => $this->orMissing((string)$diag['uri']),
            'Encryption' => (string)$diag['encryption'],
            'Verify peer' => $this->yesNo((bool)$diag['verify_peer']),
            'CA file' => LdapConsoleLines::caFile((string)$diag['ca_cert']),
            'Timeout' => sprintf('%d s', (int)$diag['timeout']),
            'Base DN' => $this->orMissing((string)$diag['base_dn']),
            'Group base DN' => $this->orMissing((string)$diag['group_base_dn']),
            'Bind DN set' => $this->yesNo((bool)$diag['bind_dn_configured']),
            'Service bind' => $diag['service_bind'] ? 'OK' : 'FAILED',
            'Base DN search' => $this->okFailed($diag['base_dn_search']),
            'Role mapping' => LdapConsoleLines::roleMapping($mapping['groups'], $mapping['error'], $mapping['missing_keys']),
            'Default role' => $this->orMissing($mapping['default_role']),
        ];
        foreach ($rows as $label => $value) {
            $this->stdout(sprintf("[ldap] %-17s %s\n", $label . ':', $value));
        }
        /** @var list<string> $transport */
        $transport = $diag['warnings'];
        foreach (array_merge($transport, $mapping['warnings']) as $warning) {
            $this->stdout("[ldap] Warning:          {$warning}\n");
        }
    }

    /**
     * OK, FAILED, or `(not tried)` for a check that did not run.
     */
    private function okFailed(mixed $value): string
    {
        return $value === null ? '(not tried)' : ($value === true ? 'OK' : 'FAILED');
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    private function orMissing(string $value): string
    {
        return $value !== '' ? $value : '(not set)';
    }

    public function actionTestUser(string $username): int
    {
        $svc = $this->ldap();
        if ($svc === null) {
            $this->stderr("[ldap] Service not registered.\n");
            return ExitCode::CONFIG;
        }
        $result = $svc->lookupByUsername($username);
        if ($result === null) {
            $this->stderr("[ldap] Lookup failed: " . ($svc->getLastError() ?? 'unknown') . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("[ldap] DN:           {$result->dn}\n");
        $this->stdout("[ldap] UID:          {$result->uid}\n");
        $this->stdout("[ldap] Username:     {$result->username}\n");
        $this->stdout("[ldap] Email:        {$result->email}\n");
        $this->stdout("[ldap] Display name: {$result->displayName}\n");
        $this->stdout("[ldap] Groups:       " . (empty($result->groups) ? '(none)' : implode(', ', $result->groups)) . "\n");
        foreach ($result->groupDns as $dn) {
            $this->stdout("[ldap]   group DN:   {$dn}\n");
        }
        $this->stdout(LdapConsoleLines::testUserRoles($result, $svc->getConfig(), LdapManagedRoles::defaultRoles(), \Yii::$app->authManager));
        return ExitCode::OK;
    }

    public function actionSync(): int
    {
        $code = $this->sync();
        // Every run with LDAP enabled that is no dry run, for bin/diagnose
        // and /metrics (LdapSyncStatus).
        if (!$this->dryRun && $this->ldap()?->isEnabled() === true) {
            try {
                (new LdapSyncStatus(\Yii::$app->db))->record($code, time());
            } catch (\yii\db\Exception | \PDOException $e) {
                $this->stderr(sprintf(LdapSyncStatus::RECORD_FAILED, ErrorText::of($e)));
            }
        }
        return $code;
    }

    private function sync(): int
    {
        $svc = $this->ldap();
        $prov = $this->provisioner();
        if ($svc === null || $prov === null) {
            $this->stderr("[ldap] LDAP services not registered.\n");
            return ExitCode::CONFIG;
        }
        if (!$svc->isEnabled()) {
            return $this->syncWhileDisabled();
        }

        $config = $svc->getConfig();
        if (!$config->isUsable()) {
            $this->stderr(self::SYNC_NOT_USABLE);
            return ExitCode::CONFIG;
        }
        $problem = $config->blockingProblem();
        if ($problem !== null) {
            $this->stderr(sprintf(self::SYNC_CONFIG_INVALID, $problem));
            return ExitCode::CONFIG;
        }

        // By ID, so that the users a stopped run did not sync are the last ones.
        /** @var list<User> $users */
        $users = User::find()->where(['auth_source' => User::AUTH_SOURCE_LDAP])->orderBy(['id' => SORT_ASC])->all();
        $this->stdout("[ldap] Syncing " . count($users) . " LDAP-backed user(s)"
            . ($this->dryRun ? ' (dry-run)' : '') . "\n");

        $counts = ['updated' => 0, 'unchanged' => 0, 'disabled' => 0, 'reEnabled' => 0, 'errors' => 0];
        $plan = $this->planSync($users, $svc, $counts);
        // runPlan() counts into $counts: call it before finishSync() reads them.
        $alerts = $this->runPlan($plan, $prov, $config, $counts);
        return $this->finishSync($counts, $alerts);
    }

    /**
     * The last line of a run and its alerts; the exit code.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     * @param list<string> $alerts
     */
    private function finishSync(array $counts, array $alerts): int
    {
        $this->stdout(sprintf(
            $this->stoppedAtBind ? self::SYNC_STOPPED : self::SYNC_DONE,
            $counts['updated'],
            $counts['unchanged'],
            $counts['disabled'],
            $counts['reEnabled'],
            $counts['errors'],
        ));
        foreach ($alerts as $alert) {
            $this->stderr($alert);
        }
        return $counts['errors'] === 0 && $alerts === [] ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * ldap/sync while LDAP_ENABLED=false: it looks up nobody. While active
     * LDAP accounts exist, it says that they keep their sessions and API
     * tokens and that nothing disables those the directory no longer has,
     * and exits with ExitCode::CONFIG (78), so that the cron job's alert
     * fires; up to 2.18.0 it exited with 0. Without one it exits with 0.
     */
    private function syncWhileDisabled(): int
    {
        $active = (int)User::find()->where(['auth_source' => User::AUTH_SOURCE_LDAP, 'status' => User::STATUS_ACTIVE])->count();
        if ($active === 0) {
            $this->stderr("[ldap] LDAP is disabled — nothing to sync.\n");
            return ExitCode::OK;
        }
        $this->stderr(sprintf(self::SYNC_DISABLED_WITH_ACCOUNTS, $active));
        return ExitCode::CONFIG;
    }

    /**
     * Look every user up before any is changed ({@see LdapSyncPlan}): by the
     * LDAP UID the account stores, else by its username
     * ({@see LdapService::lookupAccount()}). A failed service bind stops the
     * lookups, since no lookup can succeed then: the users not looked up keep
     * their state.
     *
     * @param list<User> $users
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     */
    private function planSync(array $users, LdapService $svc, array &$counts): LdapSyncPlan
    {
        $plan = LdapSyncPlan::of($users);
        foreach ($users as $index => $user) {
            $lookup = $svc->lookupAccount((string)$user->username, (string)$user->ldap_uid, (string)$user->ldap_dn);
            if ($lookup->outcome === LdapLookupResult::BIND_FAILED) {
                $this->stderr(sprintf(self::SYNC_BIND_FAILED, (string)$lookup->error, count($users) - $index));
                $this->stoppedAtBind = true;
                $counts['errors']++;
                break;
            }
            $plan->add($user, $lookup);
        }
        return $plan;
    }

    /**
     * Sync every user of $plan, unless the plan disables too many as missing
     * or revokes a role from too many of its holders
     * (LdapSyncPlan::refusals(), not with --force): then nothing is
     * changed, the refusal is audited (ldap.sync.refused), and --dry-run
     * shows what the run would do and says that it would stop. Returns the
     * alerts to print after the last line, each of which makes the command
     * exit non-zero: the guards' refusals, and SYNC_NO_SUPERADMIN_LEFT
     * (SYNC_WOULD_LEAVE_NO_SUPERADMIN with --dry-run) when the run leaves no
     * active superadmin.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     * @return list<string>
     */
    private function runPlan(LdapSyncPlan $plan, LdapUserProvisioner $prov, LdapConfig $config, array &$counts): array
    {
        // The sync's audit entries name no actor (LdapProvisioningAudit::VIA_SYNC).
        $prov = $prov->forSync();
        $alerts = $this->force ? [] : $plan->refusals($config);
        if ($alerts !== [] && !$this->dryRun) {
            $plan->auditRefusals($config);
            return $alerts;
        }
        if ($plan->leavesNoSuperadmin()) {
            \Yii::warning(trim(self::SYNC_NO_SUPERADMIN_LEFT), __METHOD__);
            $alerts[] = $this->dryRun ? self::SYNC_WOULD_LEAVE_NO_SUPERADMIN : self::SYNC_NO_SUPERADMIN_LEFT;
        }
        foreach ($plan->entries() as $entry) {
            $user = $entry['user'];
            try {
                $this->syncOne($user, $entry['lookup'], $prov, $config, $counts);
            } catch (\Exception $e) {
                // One user's failure (a database error, say) is that user's:
                // the run goes on, so that the users after it are synced too.
                $this->stderr(sprintf(self::SYNC_USER_FAILED, (string)$user->username, ErrorText::of($e)));
                $counts['errors']++;
            }
        }
        return $alerts;
    }

    /**
     * Sync a single user with what their lookup found. Mutates $counts in place.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     */
    private function syncOne(
        User $user,
        LdapLookupResult $lookup,
        LdapUserProvisioner $prov,
        LdapConfig $config,
        array &$counts
    ): void {
        $username = (string)$user->username;
        $result = $lookup->user;

        if ($result === null) {
            $this->handleNoUser($user, $username, $lookup, $prov, $counts);
            return;
        }
        if (!LdapAccountMatch::isClaimable($user, $result)) {
            // The directory has an entry of this name with another UID: the
            // account's own entry was deleted (and one created again under
            // its name), so the account is disabled as missing, never taken
            // over by the new entry.
            $this->handleMissingUser($user, $username, LdapUserProvisioner::ENTRY_REPLACED, $prov, $counts);
            return;
        }

        $wasInactive = (int)$user->status !== User::STATUS_ACTIVE;
        if ($this->dryRun) {
            $this->preview($user, $username, $result, $prov, $wasInactive, $counts);
            return;
        }

        $persisted = $prov->provisionOrUpdate($result, $config);
        if ($persisted === null) {
            // Why: the save Ansilume refused (the roles follow the directory
            // all the same), or the account belongs to another entry.
            $this->stderr(sprintf(self::SYNC_USER_FAILED, $username, (string)$prov->getLastRefusal()));
            $counts['errors']++;
            return;
        }
        $leftInactive = (int)$persisted->status !== User::STATUS_ACTIVE;
        if ($prov->changedLastAccount()) {
            $changes = $prov->lastChanges();
            $done = LdapConsoleLines::changes($changes['attributes'], $changes['roles']);
            $this->stdout(sprintf(self::SYNC_CHANGED, $username, implode('; ', $wasInactive && !$leftInactive ? [...$done, 'RE-ENABLED'] : $done)));
        }
        $this->countFound($username, $wasInactive, $leftInactive, $prov->changedLastAccount(), $counts);
    }

    /**
     * The --dry-run line of a user the directory has: the roles their groups
     * map to and what a sync would change, the roles it would add and revoke
     * included (up to 2.18.0 only the roles, so a role a sync would revoke
     * went unsaid), and the error the sync would count when Ansilume would
     * refuse to save the account (up to 2.18.0 the dry run counted none).
     * Mutates $counts in place.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     */
    private function preview(User $user, string $username, LdapAuthResult $result, LdapUserProvisioner $prov, bool $wasInactive, array &$counts): void
    {
        $leftInactive = $prov->staysInactive($user);
        $plan = $prov->preview($user, $result);
        $changes = LdapConsoleLines::changes($plan['attributes'], $plan['roles']);
        $reEnables = $wasInactive && !$leftInactive;
        $this->stdout(sprintf(
            self::SYNC_PREVIEW,
            $username,
            $result->dn,
            LdapConsoleLines::rolesLine($result->roles, $result->rolesManaged, \Yii::$app->authManager),
            ($changes === [] ? ': ' . LdapConsoleLines::SYNC_PREVIEW_UNCHANGED : ': ' . implode('; ', $changes))
                . ($reEnables ? ' → would RE-ENABLE' : ''),
        ));
        if ($plan['error'] !== null) {
            $this->stderr(sprintf(self::SYNC_USER_FAILED, $username, $plan['error']));
            $counts['errors']++;
            return;
        }
        $this->countFound($username, $wasInactive, $leftInactive, $changes !== [] || $reEnables, $counts);
    }

    /**
     * Count a user the directory has as updated when the sync changed (or,
     * with --dry-run, would change) the account, else as unchanged, and as
     * re-enabled when the account was inactive, unless it stays inactive
     * because it was deactivated in Ansilume (SYNC_LEFT_INACTIVE). Mutates
     * $counts in place.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     */
    private function countFound(string $username, bool $wasInactive, bool $leftInactive, bool $changed, array &$counts): void
    {
        $counts[$changed ? 'updated' : 'unchanged']++;
        if ($leftInactive) {
            $this->stdout(sprintf(self::SYNC_LEFT_INACTIVE, $username));
            return;
        }
        if ($wasInactive) {
            $counts['reEnabled']++;
        }
    }

    /**
     * A user the lookup did not answer. Disabled when the directory no
     * longer has them, or disabled the account or let it expire (Active
     * Directory, LdapLookupResult::DISABLED); when the lookup failed, left
     * as they are and counted as an error, since a failed lookup says
     * nothing about the user.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     */
    private function handleNoUser(
        User $user,
        string $username,
        LdapLookupResult $lookup,
        LdapUserProvisioner $prov,
        array &$counts
    ): void {
        if ($lookup->outcome === LdapLookupResult::MISSING) {
            $this->handleMissingUser($user, $username, LdapService::USER_NOT_FOUND, $prov, $counts);
            return;
        }
        if ($lookup->outcome === LdapLookupResult::DISABLED) {
            $this->handleMissingUser($user, $username, (string)$lookup->error, $prov, $counts, self::SYNC_DISABLE_DIRECTORY);
            return;
        }
        $this->stderr(sprintf(self::SYNC_LOOKUP_FAILED, $username, (string)$lookup->error));
        $counts['errors']++;
    }

    /**
     * Disable (or report as already inactive) a user the directory no longer
     * recognises or no longer lets sign in, printing $line (the username, the
     * reason): SYNC_DISABLE_MISSING or SYNC_DISABLE_DIRECTORY.
     *
     * @param array{updated: int, unchanged: int, disabled: int, reEnabled: int, errors: int} $counts
     */
    private function handleMissingUser(
        User $user,
        string $username,
        string $reason,
        LdapUserProvisioner $prov,
        array &$counts,
        string $line = self::SYNC_DISABLE_MISSING
    ): void {
        if ((int)$user->status !== User::STATUS_ACTIVE) {
            $this->stdout(sprintf(self::SYNC_ALREADY_INACTIVE, $username));
            return;
        }
        $this->stdout(sprintf($line, $username, $reason));
        if ($this->dryRun) {
            $counts['disabled']++;
            return;
        }
        if ($prov->disableMissingUser($user, $reason)) {
            $counts['disabled']++;
        }
    }

    private function ldap(): ?LdapService
    {
        if (!\Yii::$app->has('ldapService')) {
            return null;
        }
        /** @var LdapService $svc */
        $svc = \Yii::$app->get('ldapService');
        return $svc;
    }

    private function provisioner(): ?LdapUserProvisioner
    {
        if (!\Yii::$app->has('ldapUserProvisioner')) {
            return null;
        }
        /** @var LdapUserProvisioner $svc */
        $svc = \Yii::$app->get('ldapUserProvisioner');
        return $svc;
    }
}
