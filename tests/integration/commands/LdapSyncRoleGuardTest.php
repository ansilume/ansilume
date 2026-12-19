<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\LdapController;
use app\models\AuditLog;
use app\models\User;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapProvisioningAudit;
use app\services\ldap\LdapRoleAssignments;
use app\services\ldap\LdapRoleRemovalGuard;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSyncPlan;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;
use yii\console\ExitCode;

/**
 * ldap/sync and the guard against mass role removal (critic N2 of the AD
 * campaign): a group filter that matches nothing, a key of LDAP_ROLE_MAPPING
 * with a typo, and a mapped group moved to another OU or renamed (its DN key
 * then names no group) made the sync revoke the role from every LDAP user
 * who held it, every LDAP admin lost admin, and the run exited with 0.
 *
 * Every other LDAP account of the test database is made inactive in the
 * test's transaction, so that the counts are this test's.
 */
final class LdapSyncRoleGuardTest extends DbTestCase
{
    use RestoresComponents;

    private const ADMINS = 'cn=Admins,ou=groups,dc=test';
    private const OPS = 'cn=Ops,ou=groups,dc=test';
    private const MOVED_ADMINS = 'cn=Admins,ou=moved,ou=groups,dc=test';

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
        User::updateAll(['status' => User::STATUS_INACTIVE], ['auth_source' => User::AUTH_SOURCE_LDAP]);
        $this->swapComponent('ldapUserProvisioner', new LdapUserProvisioner());
        $this->configure([]);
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
     * @param array<string, mixed> $extra
     */
    private function configure(array $extra): void
    {
        $params = $extra + [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
            'autoProvision' => true,
            'roleMapping' => [self::ADMINS => 'admin', self::OPS => 'operator'],
        ];
        \Yii::$app->params['ldap'] = $params;
        $this->directory = new FakeLdapClient(LdapConfig::fromArray($params));
        $service = new LdapService();
        $service->client = $this->directory;
        $this->swapComponent('ldapService', $service);
    }

    /**
     * An active LDAP account and its entry, a member of the groups of the
     * DNs $groups, holding $role.
     *
     * @param list<string> $groups
     */
    private function ldapUser(string $prefix, array $groups, string $role): User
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
        $this->directory->addUser((string)$user->username, (string)$user->ldap_dn, 'pw', [
            'uid' => (string)$user->username,
            'entryUUID' => (string)$user->ldap_uid,
            'mail' => (string)$user->email,
        ]);
        foreach ($groups as $dn) {
            $this->directory->addGroupMembership((string)$user->ldap_dn, (string)preg_replace('/^cn=([^,]+),.*$/', '$1', $dn), $dn);
        }
        $auth = \Yii::$app->authManager;
        $auth->assign($auth->getRole($role), $user->id);
        return $user;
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
     * @return list<string>
     */
    private function rolesOf(User $user): array
    {
        return (new LdapRoleAssignments(\Yii::$app->authManager))->current((int)$user->id);
    }

    /**
     * Three admins and two operators whose groups the directory has under
     * other DNs than the mapping's: the admin group was moved to another OU.
     *
     * @return array{admins: list<User>, operators: list<User>}
     */
    private function adminGroupMoved(): array
    {
        $admins = [];
        for ($i = 0; $i < 3; $i++) {
            $admins[] = $this->ldapUser('rg-admin-', [self::MOVED_ADMINS], 'admin');
        }
        $operators = [$this->ldapUser('rg-ops-', [self::OPS], 'operator'), $this->ldapUser('rg-ops-', [self::OPS], 'operator')];
        return ['admins' => $admins, 'operators' => $operators];
    }

    private function since(): int
    {
        return (int)AuditLog::find()->max('id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function refusalsSince(int $since): array
    {
        $entries = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_SYNC_REFUSED])->andWhere(['>', 'id', $since])->orderBy(['id' => SORT_ASC])->all();
        return array_map(static fn (AuditLog $entry): array => (array)json_decode((string)$entry->metadata, true), $entries);
    }

    /**
     * regression N2: the mapped admin group was moved to another OU; the
     * sync revoked admin from every LDAP admin and exited with 0. Now it
     * stops before it changes anyone, exits with 1, says why and audits it.
     */
    public function testRegressionASyncThatWouldRevokeARoleFromEveryHolderChangesNothing(): void
    {
        $users = $this->adminGroupMoved();
        $since = $this->since();

        [$exit, $out, $err] = $this->sync();

        $refusal = LdapRoleRemovalGuard::refusalOf(['admin' => ['holders' => 3, 'revoked' => 3]], LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT);
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertSame($refusal, $err);
        $this->assertStringContainsString('the role "admin" from 3 of 3 LDAP account(s), more than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT (50%)', $err);
        $this->assertStringNotContainsString('updated:', $out);
        foreach ($users['admins'] as $admin) {
            $this->assertSame(['admin'], $this->rolesOf($admin), 'nobody loses a role');
        }
        $this->assertSame([[
            'looked_up' => (int)User::find()->where(['auth_source' => User::AUTH_SOURCE_LDAP])->count(),
            'roles' => ['admin' => ['holders' => 3, 'revoked' => 3]],
            'max_role_removal_percent' => 50,
            'reason' => trim((string)$refusal),
        ]], $this->refusalsSince($since));
    }

    /**
     * regression N2: a group filter that finds no group (groupOfNames where
     * the directory has group) looks like every user left every group.
     */
    public function testRegressionAGroupFilterThatFindsNoGroupStopsTheSync(): void
    {
        $this->configure(['groupFilter' => '(&(objectClass=groupOfNames)(member=%s))']);
        $admins = [$this->ldapUser('rg-admin-', [], 'admin'), $this->ldapUser('rg-admin-', [], 'admin')];
        $operators = [$this->ldapUser('rg-ops-', [], 'operator'), $this->ldapUser('rg-ops-', [], 'operator')];

        [$exit, , $err] = $this->sync();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(
            'revoke the role "admin" from 2 of 2 LDAP account(s), the role "operator" from 2 of 2 LDAP account(s), more than',
            $err
        );
        $this->assertSame(['admin'], $this->rolesOf($admins[1]));
        $this->assertSame(['operator'], $this->rolesOf($operators[0]));
    }

    public function testADryRunShowsWhatItWouldRevokeAndThatTheRunWouldStop(): void
    {
        $users = $this->adminGroupMoved();
        $since = $this->since();

        [$exit, $out, $err] = $this->sync(true);

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString($users['admins'][0]->username . ': present', $out);
        $this->assertStringContainsString('roles +(none) -admin', $out);
        $this->assertStringContainsString('the role "admin" from 3 of 3', $err);
        $this->assertSame(['admin'], $this->rolesOf($users['admins'][0]));
        $this->assertSame([], $this->refusalsSince($since), 'a dry run audits nothing');
    }

    public function testForceRevokesTheRoles(): void
    {
        $users = $this->adminGroupMoved();

        [$exit, $out, $err] = $this->sync(false, true);

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        foreach ($users['admins'] as $admin) {
            $this->assertSame([], $this->rolesOf($admin));
        }
        $this->assertSame(['operator'], $this->rolesOf($users['operators'][0]));
    }

    /**
     * Two of four admins leaving the admin group is half of them, which the
     * default limit allows.
     */
    public function testUpToTheLimitTheRolesAreRevoked(): void
    {
        $leaving = [$this->ldapUser('rg-admin-', [], 'admin'), $this->ldapUser('rg-admin-', [], 'admin')];
        $this->ldapUser('rg-admin-', [self::ADMINS], 'admin');
        $this->ldapUser('rg-admin-', [self::ADMINS], 'admin');

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        $this->assertSame([], $this->rolesOf($leaving[0]));
        $this->assertSame([], $this->rolesOf($leaving[1]));
    }

    /**
     * One account losing a role never stops the run (GUARD_MIN), even when
     * it is the only holder: the usual leaver.
     */
    public function testOneAccountLosingItsRoleIsNoMassRemoval(): void
    {
        $leaving = $this->ldapUser('rg-admin-', [], 'admin');

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
        $this->assertSame([], $this->rolesOf($leaving));
    }

    public function testTheLimitIsASetting(): void
    {
        $this->configure(['syncMaxRoleRemovalPercent' => '100']);
        $users = $this->adminGroupMoved();

        [$exit] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit);
        $this->assertSame([], $this->rolesOf($users['admins'][2]));
    }

    public function testALimitOfZeroStopsAtTheGuardsMinimum(): void
    {
        $this->configure(['syncMaxRoleRemovalPercent' => '0']);
        $operators = [$this->ldapUser('rg-ops-', [], 'operator'), $this->ldapUser('rg-ops-', [], 'operator')];
        for ($i = 0; $i < 8; $i++) {
            $this->ldapUser('rg-ops-', [self::OPS], 'operator');
        }

        [$exit, , $err] = $this->sync();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString('the role "operator" from 2 of 10 LDAP account(s), more than LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT (0%)', $err);
        $this->assertSame(['operator'], $this->rolesOf($operators[0]));
    }

    /**
     * Without a mapping the directory manages no role, and the guard counts
     * none.
     */
    public function testWithoutAMappingTheGuardCountsNoRole(): void
    {
        $this->configure(['roleMapping' => '']);
        $this->ldapUser('rg-admin-', [], 'admin');
        $this->ldapUser('rg-admin-', [], 'admin');

        [$exit, $out, $err] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit, $out . $err);
    }

    /**
     * Both guards stop the run: each says why and is audited.
     */
    public function testBothGuardsSayWhy(): void
    {
        $users = $this->adminGroupMoved();
        $gone = [$this->ldapUser('rg-gone-', [self::OPS], 'operator'), $this->ldapUser('rg-gone-', [self::OPS], 'operator')];
        foreach ($gone as $user) {
            $this->directory->removeUser((string)$user->username);
        }
        $since = $this->since();

        [$exit, , $err] = $this->sync();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $exit);
        $this->assertStringContainsString(sprintf(LdapSyncPlan::GUARD_REFUSED, 2, 7, 20), $err);
        $this->assertStringContainsString('the role "admin" from 3 of 3', $err);
        $refusals = $this->refusalsSince($since);
        $this->assertCount(2, $refusals);
        $this->assertSame(20, $refusals[0]['max_missing_percent'] ?? null);
        $this->assertSame(50, $refusals[1]['max_role_removal_percent'] ?? null);
        $this->assertSame(User::STATUS_ACTIVE, (int)User::findOne($gone[0]->id)?->status);
        $this->assertSame(['admin'], $this->rolesOf($users['admins'][0]));
    }

    /**
     * Item 3 of N2: a sync that revokes the roles of a user in no mapped
     * group records why in ldap.user.roles_changed.
     */
    public function testRegressionTheRolesChangedEntryOfAUserInNoMappedGroupSaysSo(): void
    {
        $leaving = $this->ldapUser('rg-admin-', [self::MOVED_ADMINS], 'admin');
        $since = $this->since();

        [$exit] = $this->sync();

        $this->assertSame(ExitCode::OK, $exit);
        $entry = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_ROLES_CHANGED, 'object_id' => $leaving->id])
            ->andWhere(['>', 'id', $since])->one();
        $this->assertInstanceOf(AuditLog::class, $entry);
        $metadata = (array)json_decode((string)$entry->metadata, true);
        $this->assertSame(['admin'], $metadata['removed'] ?? null);
        $this->assertSame(LdapProvisioningAudit::NO_MAPPED_GROUP, $metadata['no_mapped_group'] ?? null);
        $this->assertSame(1, $metadata['groups_found'] ?? null);
        $this->assertSame(['Admins'], $metadata['groups'] ?? null);
        $this->assertSame('sync', $metadata['via'] ?? null);
    }
}
