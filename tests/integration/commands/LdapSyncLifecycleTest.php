<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\LdapController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\User;
use app\services\ldap\AdAccountState;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapProvisioningAudit;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSyncPlan;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;
use yii\console\ExitCode;

/**
 * ldap/sync and the lifecycle of an account: what the directory says of it
 * besides whether it has an entry. The findings of the AD campaign:
 *
 * - LC-01/02: an account Active Directory disabled or let expire stayed
 *   active with its sessions, API tokens and roles.
 * - LC-04: a user renamed in the directory was disabled at every run, as
 *   the sync looked the account up by its old name.
 * - LC-05: a wrong base DN or filter, or lost read rights, disabled every
 *   LDAP account, deleted all their API tokens and exited with 0.
 * - LC-14: a run that disabled the last active superadmin said nothing.
 * - LC-16: with LDAP_ENABLED=false the sync exited with 0 while LDAP
 *   accounts kept their sessions and tokens.
 * - LC-17: an account that could not be saved kept its roles, and the
 *   sync said only "provisionOrUpdate failed"; the dry run said nothing.
 *
 * Every other LDAP account of the test database is made inactive in the
 * test's transaction, so that the counts are this test's.
 */
final class LdapSyncLifecycleTest extends DbTestCase
{
    use RestoresComponents;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    private FakeLdapClient $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepComponent('ldapService');
        $this->originalLdapParams = is_array(\Yii::$app->params['ldap'] ?? null) ? (array)\Yii::$app->params['ldap'] : null;
        User::updateAll(['status' => User::STATUS_INACTIVE], ['auth_source' => User::AUTH_SOURCE_LDAP]);
        $this->directory = $this->configure([]);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        if ($this->originalLdapParams !== null) {
            \Yii::$app->params['ldap'] = $this->originalLdapParams;
        } else {
            unset(\Yii::$app->params['ldap']);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function configure(array $overrides): FakeLdapClient
    {
        $params = $overrides + [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
            'autoProvision' => true,
        ];
        \Yii::$app->params['ldap'] = $params;
        $svc = new LdapService();
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $svc->client = $client;
        \Yii::$app->set('ldapService', $svc);
        return $client;
    }

    /**
     * @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr
     */
    private function sync(bool $dryRun = false, bool $force = false): array
    {
        $controller = new class ('ldap', \Yii::$app) extends LdapController {
            public string $captured = '';
            public string $errors = '';

            public function stdout($string): int
            {
                $this->captured .= $string;
                return 0;
            }

            public function stderr($string): int
            {
                $this->errors .= $string;
                return 0;
            }
        };
        $controller->dryRun = $dryRun;
        $controller->force = $force;
        $exit = $controller->actionSync();
        return [$exit, $controller->captured, $controller->errors];
    }

    /**
     * An active LDAP user with the role viewer and an API token, in the
     * directory with $attributes unless $inDirectory is false.
     *
     * @param array<string, string> $attributes
     */
    private function account(string $prefix, array $attributes = [], bool $inDirectory = true): User
    {
        $user = new User();
        $user->username = $prefix . substr(md5(uniqid('', true)), 0, 10);
        $user->email = $user->username . '@example.com';
        $user->markAsLdapManaged();
        $user->ldap_uid = 'uuid-' . $user->username;
        $user->ldap_dn = 'uid=' . $user->username . ',dc=test';
        $user->generateAuthKey();
        $user->status = User::STATUS_ACTIVE;
        $user->save(false);
        $auth = \Yii::$app->authManager;
        $auth->assign($auth->getRole('viewer'), $user->id);
        ApiToken::generate((int)$user->id, 'lc-token');
        if ($inDirectory) {
            $this->directory->addUser((string)$user->username, (string)$user->ldap_dn, 'pw', [
                'uid' => (string)$user->username,
                'mail' => (string)$user->email,
                'entryUUID' => (string)$user->ldap_uid,
            ] + $attributes);
        }
        return $user;
    }

    /**
     * Rename the user of $user in the directory, as an admin does: the entry,
     * its DN and UID stay, and the username attribute changes.
     */
    private function rename(User $user, string $to): void
    {
        $this->directory->removeUser((string)$user->username);
        $this->directory->addUser($to, (string)$user->ldap_dn, 'pw', [
            'uid' => $to,
            'mail' => (string)$user->email,
            'entryUUID' => (string)$user->ldap_uid,
        ]);
    }

    private function fresh(User $user): User
    {
        $fresh = User::findOne($user->id);
        $this->assertNotNull($fresh);
        return $fresh;
    }

    private function tokensOf(User $user): int
    {
        return (int)ApiToken::find()->where(['user_id' => $user->id])->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAudit(string $action, ?int $userId = null): array
    {
        $query = AuditLog::find()->where(['action' => $action])->orderBy(['id' => SORT_DESC]);
        if ($userId !== null) {
            $query->andWhere(['object_id' => $userId]);
        }
        $row = $query->one();
        $this->assertNotNull($row, "no {$action}");
        return (array)json_decode((string)$row->metadata, true);
    }

    private function expiredYesterday(): string
    {
        return (string)((time() - 86400 + AdAccountState::FILETIME_UNIX_OFFSET) * AdAccountState::FILETIME_PER_SECOND);
    }

    // ── LC-01/02 ──────────────────────────────────────────────────────────────

    public function testRegressionAnAccountActiveDirectoryDisabledIsDisabled(): void
    {
        $user = $this->account('lc-dis-', ['userAccountControl' => '514']);
        $keyBefore = (string)$user->auth_key;

        [$exit, $out] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out);
        $fresh = $this->fresh($user);
        $this->assertSame(User::STATUS_INACTIVE, (int)$fresh->status);
        $this->assertTrue((bool)$fresh->ldap_sync_disabled, 'the next sync that finds it enabled activates it again');
        $this->assertNotSame($keyBefore, (string)$fresh->auth_key, 'its sessions end');
        $this->assertSame(0, $this->tokensOf($user));
        $this->assertSame([], \Yii::$app->authManager->getAssignments((string)$user->id));
        $this->assertStringContainsString(sprintf(LdapController::SYNC_DISABLE_DIRECTORY, $user->username, AdAccountState::DISABLED), $out);
        $this->assertStringContainsString(sprintf(LdapController::SYNC_DONE, 0, 0, 1, 0, 0), $out, 'the last line counts what the run did');
        $this->assertSame(AdAccountState::DISABLED, $this->lastAudit(AuditLog::ACTION_LDAP_USER_DISABLED, (int)$user->id)['reason']);
    }

    public function testRegressionAnExpiredAccountIsDisabled(): void
    {
        $user = $this->account('lc-exp-', ['userAccountControl' => '512', 'accountExpires' => $this->expiredYesterday()]);

        [$exit, $out] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out);
        $this->assertSame(User::STATUS_INACTIVE, (int)$this->fresh($user)->status);
        $this->assertSame(AdAccountState::EXPIRED, $this->lastAudit(AuditLog::ACTION_LDAP_USER_DISABLED, (int)$user->id)['reason']);
    }

    public function testAnAccountEnabledAgainInTheDirectoryComesBack(): void
    {
        $user = $this->account('lc-back-', ['userAccountControl' => '514']);
        $this->sync();
        $this->directory->removeUser((string)$user->username);
        $this->directory->addUser((string)$user->username, (string)$user->ldap_dn, 'pw', [
            'uid' => (string)$user->username,
            'mail' => (string)$user->email,
            'entryUUID' => (string)$user->ldap_uid,
            'userAccountControl' => '512',
        ]);

        [$exit] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit);
        $fresh = $this->fresh($user);
        $this->assertSame(User::STATUS_ACTIVE, (int)$fresh->status);
        $this->assertFalse((bool)$fresh->ldap_sync_disabled);
        $this->assertSame(0, $this->tokensOf($user), 'its deleted API tokens stay deleted');
    }

    public function testADryRunSaysItWouldDisableAndChangesNothing(): void
    {
        $user = $this->account('lc-dry-', ['userAccountControl' => '514']);

        [$exit, $out] = $this->sync(true);

        $this->assertSame(ExitCode::OK, $exit);
        $this->assertStringContainsString(sprintf(LdapController::SYNC_DISABLE_DIRECTORY, $user->username, AdAccountState::DISABLED), $out);
        $this->assertStringContainsString(sprintf(LdapController::SYNC_DONE, 0, 0, 1, 0, 0), $out);
        $this->assertSame(User::STATUS_ACTIVE, (int)$this->fresh($user)->status);
        $this->assertSame(1, $this->tokensOf($user));
    }

    public function testAccountsTheDirectoryDisabledDoNotCountTowardsTheLimit(): void
    {
        $users = [];
        for ($i = 0; $i < 3; $i++) {
            $users[] = $this->account('lc-all-', ['userAccountControl' => '514']);
        }

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        foreach ($users as $user) {
            $this->assertSame(User::STATUS_INACTIVE, (int)$this->fresh($user)->status);
        }
    }

    // ── LC-04 ─────────────────────────────────────────────────────────────────

    public function testRegressionAUserRenamedInTheDirectoryKeepsTheAccount(): void
    {
        $user = $this->account('lc-ren-');
        $old = (string)$user->username;
        $new = 'lc-new-' . substr(md5(uniqid('', true)), 0, 10);
        $this->rename($user, $new);

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        $fresh = $this->fresh($user);
        $this->assertSame(User::STATUS_ACTIVE, (int)$fresh->status, 'not disabled');
        $this->assertSame($new, $fresh->username);
        $this->assertSame(1, $this->tokensOf($user), 'its API tokens stay');
        $this->assertNotNull(\Yii::$app->authManager->getAssignment('viewer', (string)$user->id));
        $this->assertSame(['from' => $old, 'to' => $new], $this->lastAudit(AuditLog::ACTION_LDAP_USER_SYNCED, (int)$user->id)['username']);

        [$again] = $this->sync();
        $this->assertSame(ExitCode::OK, $again);
        $this->assertSame(User::STATUS_ACTIVE, (int)$this->fresh($user)->status, 'nor at the next run');
    }

    public function testARenameToTheNameOfAnotherAccountKeepsTheOldName(): void
    {
        $user = $this->account('lc-ren-');
        $other = $this->createUser('lc-taken-');
        $this->rename($user, (string)$other->username);

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        $fresh = $this->fresh($user);
        $this->assertSame(User::STATUS_ACTIVE, (int)$fresh->status);
        $this->assertSame((string)$user->username, $fresh->username);
        $this->assertSame(LdapUserProvisioner::USERNAME_TAKEN, $this->lastAudit(AuditLog::ACTION_LDAP_USER_SYNCED, (int)$user->id)['username_refused']);
    }

    public function testADryRunNamesTheRename(): void
    {
        $user = $this->account('lc-ren-');
        $new = 'lc-new-' . substr(md5(uniqid('', true)), 0, 10);
        $this->rename($user, $new);

        [$exit, $out] = $this->sync(true);

        $this->assertSame(ExitCode::OK, $exit);
        $this->assertStringContainsString("username {$user->username} → {$new}", $out);
        $this->assertSame((string)$user->username, $this->fresh($user)->username);
    }

    // ── LC-05 ─────────────────────────────────────────────────────────────────

    public function testRegressionASyncThatFindsTooManyAccountsMissingChangesNothing(): void
    {
        $users = [];
        for ($i = 0; $i < 3; $i++) {
            $users[] = $this->account('lc-gone-', [], false);
        }

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(sprintf(LdapSyncPlan::GUARD_REFUSED, 3, 3, 20), $err);
        $this->assertStringNotContainsString('DISABLE', $out);
        foreach ($users as $user) {
            $fresh = $this->fresh($user);
            $this->assertSame(User::STATUS_ACTIVE, (int)$fresh->status);
            $this->assertSame((string)$user->auth_key, (string)$fresh->auth_key);
            $this->assertSame(1, $this->tokensOf($user));
            $this->assertNotNull(\Yii::$app->authManager->getAssignment('viewer', (string)$user->id));
        }
        $audit = $this->lastAudit(AuditLog::ACTION_LDAP_SYNC_REFUSED);
        $all = (int)User::find()->where(['auth_source' => User::AUTH_SOURCE_LDAP])->count();
        $this->assertSame(
            ['looked_up' => $all, 'active_accounts' => 3, 'max_missing_percent' => 20, 'reason' => trim(sprintf(LdapSyncPlan::GUARD_REFUSED, 3, 3, 20))],
            $audit
        );
    }

    public function testADryRunShowsWhatItWouldDisableAndThatTheRunWouldStop(): void
    {
        $users = [$this->account('lc-gone-', [], false), $this->account('lc-gone-', [], false)];

        [$exit, $out, $err] = $this->sync(true);

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(sprintf(LdapController::SYNC_DISABLE_MISSING, $users[0]->username, LdapService::USER_NOT_FOUND), $out);
        $this->assertStringContainsString(sprintf(LdapSyncPlan::GUARD_REFUSED, 2, 2, 20), $err);
        $this->assertSame(User::STATUS_ACTIVE, (int)$this->fresh($users[0])->status);
    }

    public function testForceDisablesThem(): void
    {
        $users = [$this->account('lc-gone-', [], false), $this->account('lc-gone-', [], false)];

        [$exit] = $this->sync(false, true);

        $this->assertSame(ExitCode::OK, $exit);
        foreach ($users as $user) {
            $this->assertSame(User::STATUS_INACTIVE, (int)$this->fresh($user)->status);
            $this->assertSame(0, $this->tokensOf($user));
        }
    }

    public function testUpToTheLimitTheMissingAccountsAreDisabled(): void
    {
        $gone = [$this->account('lc-gone-', [], false), $this->account('lc-gone-', [], false)];
        for ($i = 0; $i < 8; $i++) {
            $this->account('lc-here-');
        }

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        foreach ($gone as $user) {
            $this->assertSame(User::STATUS_INACTIVE, (int)$this->fresh($user)->status, '2 of 10 is 20 %, no more');
        }
    }

    public function testOneMoreThanTheLimitStopsTheRun(): void
    {
        $gone = [];
        for ($i = 0; $i < 3; $i++) {
            $gone[] = $this->account('lc-gone-', [], false);
        }
        for ($i = 0; $i < 7; $i++) {
            $this->account('lc-here-');
        }

        [$exit, , $err] = $this->sync();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(sprintf(LdapSyncPlan::GUARD_REFUSED, 3, 10, 20), $err);
        $this->assertSame(User::STATUS_ACTIVE, (int)$this->fresh($gone[0])->status);
    }

    public function testTheLimitIsASetting(): void
    {
        $this->directory = $this->configure(['syncMaxMissingPercent' => '100']);
        $users = [$this->account('lc-gone-', [], false), $this->account('lc-gone-', [], false)];

        [$exit] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit);
        $this->assertSame(User::STATUS_INACTIVE, (int)$this->fresh($users[1])->status);
    }

    // ── LC-14 ─────────────────────────────────────────────────────────────────

    public function testRegressionASyncThatDisablesTheLastActiveSuperadminSaysSo(): void
    {
        User::updateAll(['is_superadmin' => 0], ['is_superadmin' => 1]);
        $chief = $this->account('lc-chief-', ['userAccountControl' => '514']);
        $chief->is_superadmin = true;
        $chief->save(false);

        [$dryExit, , $dryErr] = $this->sync(true);
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $dryExit);
        $this->assertStringContainsString(LdapController::SYNC_WOULD_LEAVE_NO_SUPERADMIN, $dryErr);
        $this->assertSame(User::STATUS_ACTIVE, (int)$this->fresh($chief)->status);

        [$exit, , $err] = $this->sync();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(LdapController::SYNC_NO_SUPERADMIN_LEFT, $err);
        $fresh = $this->fresh($chief);
        $this->assertSame(User::STATUS_INACTIVE, (int)$fresh->status);
        $this->assertTrue((bool)$fresh->is_superadmin, 'the flag stays');
    }

    public function testAnotherActiveSuperadminRaisesNoAlert(): void
    {
        $chief = $this->account('lc-chief-', ['userAccountControl' => '514']);
        $chief->is_superadmin = true;
        $chief->save(false);
        $local = $this->createUser('lc-local-chief-');
        $local->is_superadmin = true;
        $local->save(false);

        [$exit, , $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $err);
        $this->assertStringNotContainsString(LdapController::SYNC_NO_SUPERADMIN_LEFT, $err);
    }

    // ── LC-16 ─────────────────────────────────────────────────────────────────

    public function testRegressionWithLdapOffActiveLdapAccountsMakeTheSyncFail(): void
    {
        $this->account('lc-off-');
        $this->configure(['enabled' => false]);

        [$exit, , $err] = $this->sync();

        $this->assertSame(ExitCode::CONFIG, $exit);
        $this->assertStringContainsString(sprintf(LdapController::SYNC_DISABLED_WITH_ACCOUNTS, 1), $err);
    }

    // ── LC-17 ─────────────────────────────────────────────────────────────────

    public function testRegressionAnAccountThatCannotBeSavedSaysWhyAndItsRolesFollowTheDirectory(): void
    {
        $this->directory = $this->configure(['roleMapping' => ['Admins' => 'admin']]);
        $user = $this->account('lc-save-');
        $auth = \Yii::$app->authManager;
        $auth->revokeAll((int)$user->id);
        $auth->assign($auth->getRole('admin'), $user->id);
        // A name longer than the 64 characters a username may have: the
        // account cannot be saved. Its groups map to no role any more.
        $this->rename($user, str_repeat('x', 70));
        $reason = sprintf(LdapUserProvisioner::SAVE_REFUSED, 'username');

        [$dryExit, $dryOut, $dryErr] = $this->sync(true);
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $dryExit, 'the dry run predicts the error');
        $this->assertStringContainsString(sprintf(LdapController::SYNC_USER_FAILED, $user->username, $reason), $dryOut . $dryErr);
        $this->assertNotNull($auth->getAssignment('admin', (string)$user->id));

        [$exit, $out, $err] = $this->sync();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(sprintf(LdapController::SYNC_USER_FAILED, $user->username, $reason), $out . $err);
        $this->assertNull($auth->getAssignment('admin', (string)$user->id), 'the role of the group the user left is revoked');
        $this->assertSame((string)$user->username, $this->fresh($user)->username);
        $entry = $this->lastAudit(AuditLog::ACTION_LDAP_ROLES_CHANGED, (int)$user->id);
        $this->assertSame($reason, $entry['save_refused']);
        // Critic N2: the entry says that no mapped group gave the roles.
        $this->assertSame(LdapProvisioningAudit::NO_MAPPED_GROUP, $entry['no_mapped_group'] ?? null);
    }
}
