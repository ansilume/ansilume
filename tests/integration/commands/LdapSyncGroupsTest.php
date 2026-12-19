<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\LdapController;
use app\models\AuditLog;
use app\models\User;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapAuthResult;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapConsoleLines;
use app\services\ldap\LdapMappedGroups;
use app\services\ldap\LdapRoleAssignments;
use app\services\ldap\LdapRoleMapping;
use app\services\ldap\LdapRoleMappingCheck;
use app\services\ldap\LdapService;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;
use yii\console\ExitCode;

/**
 * ldap/sync, ldap/test-user and ldap/test-connection with the groups
 * findings of the AD campaign; each test is a regression of one.
 *
 * - GR-F01: an error while one user was synced (a duplicate key) ended the
 *   run: the users after it were not synced, not even disabled.
 * - GR-F03: test-user named the groups only by name; a group of a mapped
 *   name in another OU looked like the mapped one.
 * - GR-F06: a mapping that did not parse made the sync revoke every mapped
 *   role, and test-connection said nothing of it.
 * - GR-F10: test-user listed a role that does not exist as mapped.
 * - GR-F14: --dry-run named the roles the groups map to, never a role it
 *   would revoke, and every user found counted as updated.
 */
final class LdapSyncGroupsTest extends DbTestCase
{
    use RestoresComponents;

    private const MAPPING = ['Admins' => 'admin', 'Ops' => 'operator'];

    private FakeLdapClient $directory;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        $auth = \Yii::$app->authManager;
        foreach (['admin', 'operator', 'viewer'] as $name) {
            if ($auth->getRole($name) === null) {
                $auth->add($auth->createRole($name));
            }
        }
        $this->swapComponent('ldapUserProvisioner', new LdapUserProvisioner());
        $this->configure(self::MAPPING);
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
     * @param array<string, string>|string $mapping
     * @param array<string, mixed> $extra
     */
    private function configure(array|string $mapping, array $extra = []): void
    {
        $params = $extra + [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
            'autoProvision' => true,
            'roleMapping' => $mapping,
        ];
        \Yii::$app->params['ldap'] = $params;
        $this->directory = new FakeLdapClient(LdapConfig::fromArray($params));
        $service = new LdapService();
        $service->client = $this->directory;
        $this->swapComponent('ldapService', $service);
    }

    /**
     * An LDAP account and its entry in the directory, a member of $groups,
     * holding $role.
     *
     * @param list<string> $groups
     */
    private function ldapUser(string $prefix, array $groups, ?string $role = null): User
    {
        $user = new User();
        $user->username = $prefix . uniqid('', true);
        $user->email = $user->username . '@example.com';
        $user->markAsLdapManaged();
        $user->ldap_uid = 'uuid-' . $user->username;
        $user->ldap_dn = 'uid=' . $user->username . ',dc=test';
        $user->generateAuthKey();
        $user->status = User::STATUS_ACTIVE;
        $user->save(false);
        $this->directory->addUser($user->username, $user->ldap_dn, 'pw', ['uid' => $user->username, 'entryUUID' => $user->ldap_uid, 'mail' => $user->email]);
        foreach ($groups as $group) {
            $this->directory->addGroupMembership($user->ldap_dn, $group);
        }
        if ($role !== null) {
            $auth = \Yii::$app->authManager;
            $auth->assign($auth->getRole($role), $user->id);
        }
        return $user;
    }

    /**
     * @return LdapController&object{captured: string, errors: string}
     */
    private function controller(bool $dryRun = false): LdapController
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
        // The test database holds the LDAP accounts of other tests, which the
        // fake directory does not have: without --force the mass-disable
        // guard (LdapSyncPlan, LdapSyncLifecycleTest) would stop the run.
        $controller->force = true;
        return $controller;
    }

    /**
     * @return list<string>
     */
    private function rolesOf(User $user): array
    {
        return (new LdapRoleAssignments(\Yii::$app->authManager))->current((int)$user->id);
    }

    // ── GR-F01 ─────────────────────────────────────────────────────────────

    /**
     * regression GR-F01: an error while one user is synced is counted for
     * that user, and the run goes on with the users after it: one the
     * directory no longer has is still disabled.
     */
    public function testRegressionAnErrorOfOneUserDoesNotStopTheRun(): void
    {
        $failing = $this->ldapUser('gr01-sync-fails-', ['Ops'], 'operator');
        $gone = $this->ldapUser('gr01-sync-gone-', [], 'operator');
        $this->directory->removeUser((string)$gone->username);
        $later = $this->ldapUser('gr01-sync-later-', ['Admins']);
        $this->swapComponent('ldapUserProvisioner', new class ((string)$failing->username) extends LdapUserProvisioner {
            public function __construct(private readonly string $failFor)
            {
                parent::__construct();
            }

            public function provisionOrUpdate(LdapAuthResult $result, LdapConfig $config): ?User
            {
                if ($result->username === $this->failFor) {
                    throw new \yii\db\IntegrityException('SQLSTATE[23000]: Duplicate entry \'operator-1\' for key \'PRIMARY\'', ['23000', 1062, 'Duplicate entry']);
                }
                return parent::provisionOrUpdate($result, $config);
            }
        });
        $ctrl = $this->controller();

        $exit = $ctrl->actionSync();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(
            sprintf(LdapController::SYNC_USER_FAILED, $failing->username, 'yii\db\IntegrityException (SQLSTATE 23000, driver error 1062)'),
            $ctrl->errors
        );
        $this->assertStringNotContainsString('Duplicate entry', $ctrl->errors, 'no SQL or values of the database error');
        $this->assertSame(User::STATUS_INACTIVE, (int)User::findOne($gone->id)?->status, 'the user after it is still disabled');
        $this->assertSame(['admin'], $this->rolesOf($later));
        $this->assertMatchesRegularExpression('/errors=1\n/', $ctrl->captured);
    }

    // ── GR-F06 ─────────────────────────────────────────────────────────────

    /**
     * regression GR-F06: ldap/sync stops before the first user while the
     * mapping is invalid, and changes nothing; up to 2.18.0 it revoked every
     * mapped role.
     */
    public function testRegressionABrokenMappingStopsTheSyncBeforeAnyUser(): void
    {
        $admin = $this->ldapUser('gr06-sync-', ['Admins'], 'admin');
        $this->configure('{"Admins":"admin",}');
        $this->directory->addUser((string)$admin->username, (string)$admin->ldap_dn, 'pw', ['uid' => (string)$admin->username, 'entryUUID' => (string)$admin->ldap_uid]);
        $since = (int)AuditLog::find()->max('id');
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::CONFIG, $ctrl->actionSync());

        $reason = (string)LdapConfig::fromArray(['roleMapping' => '{"Admins":"admin",}'])->roleMappingError;
        $this->assertSame(sprintf(LdapController::SYNC_CONFIG_INVALID, $reason), $ctrl->errors);
        $this->assertSame(['admin'], $this->rolesOf($admin));
        $this->assertSame($since, (int)AuditLog::find()->max('id'), 'nothing written');
    }

    /**
     * regression GR-F06: test-connection reports an invalid mapping and
     * exits non-zero; test-user names the reason instead of "(none)".
     */
    public function testRegressionTestConnectionAndTestUserReportABrokenMapping(): void
    {
        $this->configure('{"Team');
        $this->directory->addUser('jdoe', 'uid=jdoe,dc=test', 'pw', ['uid' => 'jdoe']);
        $reason = (string)LdapConfig::fromArray(['roleMapping' => '{"Team'])->roleMappingError;
        $this->assertStringStartsWith(sprintf(LdapRoleMapping::INVALID, ''), $reason);

        $ctrl = $this->controller();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $ctrl->actionTestConnection());
        $this->assertStringContainsString("[ldap] Role mapping:     INVALID\n", $ctrl->captured);
        $this->assertStringContainsString($reason, $ctrl->errors);

        $ctrl = $this->controller();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $ctrl->actionTestUser('jdoe'));
        $this->assertSame("[ldap] Lookup failed: {$reason}\n", $ctrl->errors);
    }

    // ── GR-F03, GR-F07, GR-F10: what test-connection and test-user say ──────

    public function testTestConnectionNamesTheMappingTheGroupBaseAndItsWarnings(): void
    {
        $dn = 'CN=Ops,OU=Groups,DC=test';
        $this->configure(['Admins' => 'admin', $dn => 'operator', 'Viewers' => 'superuser'], ['defaultRole' => 'nobody', 'groupBaseDn' => 'OU=Groups,DC=test']);
        // The directory has a group of every key (critic N2: a key that names
        // none fails the test, testRegressionTestConnectionFailsForKeysThatNameNoGroup).
        foreach (['Admins' => 'CN=Admins,OU=Groups,DC=test', 'Ops' => $dn, 'Viewers' => 'CN=Viewers,OU=Groups,DC=test'] as $name => $groupDn) {
            $this->directory->addGroupMembership('uid=member,dc=test', $name, $groupDn);
        }
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionTestConnection(), 'warnings do not fail it');

        $this->assertStringContainsString("[ldap] Group base DN:    OU=Groups,DC=test\n", $ctrl->captured);
        $this->assertStringContainsString("[ldap] Role mapping:     3 group(s)\n", $ctrl->captured);
        $this->assertStringContainsString("[ldap] Default role:     nobody\n", $ctrl->captured);
        foreach (
            [
                sprintf(LdapRoleMappingCheck::NAME_KEY, 'Admins', 'OU=Groups,DC=test', 'admin'),
                sprintf(LdapRoleMappingCheck::NAME_KEY, 'Viewers', 'OU=Groups,DC=test', 'superuser'),
                sprintf(LdapRoleMappingCheck::UNKNOWN_ROLE, 'Viewers', 'superuser'),
                sprintf(LdapRoleMappingCheck::UNKNOWN_DEFAULT_ROLE, 'nobody'),
            ] as $warning
        ) {
            $this->assertStringContainsString("[ldap] Warning:          {$warning}\n", $ctrl->captured);
        }
        $this->assertStringNotContainsString($dn . '"', $ctrl->captured, 'a DN key is no name key');
    }

    /**
     * regression critic N2: a DN key of a group moved to another OU and a
     * name key with a typo name no group; test-connection said OK, and the
     * next sign-in or ldap/sync revoked their roles. Now it fails and names
     * each key, its role and why.
     */
    public function testRegressionTestConnectionFailsForKeysThatNameNoGroup(): void
    {
        $dn = 'CN=Admins,OU=Groups,DC=test';
        $this->configure([$dn => 'admin', 'Opps' => 'operator', 'Viewers' => 'viewer'], ['groupBaseDn' => 'OU=Groups,DC=test']);
        $this->directory->addGroupMembership('uid=member,dc=test', 'Admins', 'CN=Admins,OU=Moved,OU=Groups,DC=test');
        $this->directory->addGroupMembership('uid=member,dc=test', 'Ops', 'CN=Ops,OU=Groups,DC=test');
        $this->directory->addGroupMembership('uid=member,dc=test', 'Viewers', 'CN=Viewers,OU=Groups,DC=test');
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $ctrl->actionTestConnection());

        $this->assertStringContainsString("[ldap] Service bind:     OK
", $ctrl->captured);
        $this->assertStringContainsString("[ldap] Role mapping:     3 group(s), 2 NOT FOUND
", $ctrl->captured);
        $error = LdapMappedGroups::errorOf([
            ['key' => $dn, 'role' => 'admin', 'reason' => LdapMappedGroups::NO_SUCH_DN],
            ['key' => 'Opps', 'role' => 'operator', 'reason' => sprintf(LdapMappedGroups::NO_SUCH_NAME, 'OU=Groups,DC=test', 'cn')],
        ]);
        $this->assertSame("[ldap] Error:             {$error}\n", $ctrl->errors);
    }

    /**
     * regression GR-F03, GR-F10: test-user names the DN of every group, and
     * a mapped role that does not exist as such.
     */
    public function testRegressionTestUserNamesGroupDnsAndRolesThatDoNotExist(): void
    {
        $this->configure(['Admins' => 'admin', 'Ops' => 'superuser']);
        $this->directory->addUser('jdoe', 'uid=jdoe,dc=test', 'pw', ['uid' => 'jdoe']);
        $this->directory->addGroupMembership('uid=jdoe,dc=test', 'Admins', 'cn=Admins,ou=finance,dc=test');
        $this->directory->addGroupMembership('uid=jdoe,dc=test', 'Ops');
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionTestUser('jdoe'));

        $this->assertStringContainsString("[ldap]   group DN:   cn=Admins,ou=finance,dc=test\n", $ctrl->captured);
        $this->assertStringContainsString("[ldap]   group DN:   cn=Ops,dc=test\n", $ctrl->captured);
        $this->assertStringContainsString('[ldap] Mapped roles: admin, ' . sprintf(LdapConsoleLines::TEST_USER_UNKNOWN_ROLE, 'superuser') . "\n", $ctrl->captured);
    }

    public function testTestUserSaysTheDirectoryManagesNoRolesWithoutAMapping(): void
    {
        $this->configure('', ['defaultRole' => 'viewer']);
        $this->directory->addUser('jdoe', 'uid=jdoe,dc=test', 'pw', ['uid' => 'jdoe']);
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionTestUser('jdoe'));

        $this->assertStringContainsString('[ldap] Mapped roles: ' . sprintf(LdapConsoleLines::TEST_USER_ROLES_NOT_MANAGED, 'viewer') . "\n", $ctrl->captured);
    }

    /**
     * GR-F04: without a mapping, ldap/sync keeps the roles of an account.
     */
    public function testWithoutAMappingTheSyncKeepsTheRoles(): void
    {
        $this->configure('');
        $user = $this->ldapUser('gr04-sync-', ['Admins'], 'operator');

        $ctrl = $this->controller();
        $ctrl->actionSync();

        $this->assertSame(['operator'], $this->rolesOf($user));
    }

    // ── GR-F14 ─────────────────────────────────────────────────────────────

    /**
     * Regression (AD re-test): ldap/sync changed roles without a word; only
     * --dry-run named them. It lists what it changed now.
     */
    public function testRegressionTheSyncListsTheRolesItChanged(): void
    {
        $lost = $this->ldapUser('gr14-real-lost-', [], 'operator');
        $same = $this->ldapUser('gr14-real-same-', ['Ops'], 'operator');
        $ctrl = $this->controller();

        $ctrl->actionSync();

        $this->assertStringContainsString(
            sprintf(LdapController::SYNC_CHANGED, $lost->username, sprintf(LdapConsoleLines::SYNC_PREVIEW_ROLES, '(none)', 'operator')),
            $ctrl->captured
        );
        $this->assertStringNotContainsString((string)$same->username, $ctrl->captured, 'an unchanged user is not listed');
        $this->assertSame([], $this->rolesOf($lost));
    }

    /**
     * regression GR-F14: --dry-run says what it would change, a role it
     * would revoke included, and counts a user it would not change as
     * unchanged; it writes nothing.
     */
    public function testRegressionADryRunNamesTheRolesItWouldRevokeAndCountsUnchangedUsers(): void
    {
        $lost = $this->ldapUser('gr14-lost-', [], 'operator');
        $same = $this->ldapUser('gr14-same-', ['Ops'], 'operator');
        $since = (int)AuditLog::find()->max('id');
        $ctrl = $this->controller(true);

        $ctrl->actionSync();

        $this->assertStringContainsString(
            sprintf(LdapController::SYNC_PREVIEW, $lost->username, $lost->ldap_dn, '(none)', ': ' . sprintf(LdapConsoleLines::SYNC_PREVIEW_ROLES, '(none)', 'operator')),
            $ctrl->captured
        );
        $this->assertStringContainsString(
            sprintf(LdapController::SYNC_PREVIEW, $same->username, $same->ldap_dn, 'operator', ': ' . LdapConsoleLines::SYNC_PREVIEW_UNCHANGED),
            $ctrl->captured
        );
        $this->assertMatchesRegularExpression('/\[ldap\] Done\. updated=1 unchanged=1 disabled=\d+ re-enabled=0 errors=0\n/', $ctrl->captured);
        $this->assertSame(['operator'], $this->rolesOf($lost), 'a dry run revokes nothing');
        $this->assertSame($since, (int)AuditLog::find()->max('id'));
    }

    public function testRegressionASyncCountsOnlyTheUsersItChanged(): void
    {
        $this->ldapUser('gr14-same-', ['Ops'], 'operator');
        $changed = $this->ldapUser('gr14-changed-', ['Admins'], 'operator');
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionSync());

        $this->assertMatchesRegularExpression('/\[ldap\] Done\. updated=1 unchanged=1 disabled=\d+ re-enabled=0 errors=0\n/', $ctrl->captured);
        $this->assertSame(['admin'], $this->rolesOf($changed));
    }
}
