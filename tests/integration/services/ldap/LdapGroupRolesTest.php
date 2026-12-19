<?php

declare(strict_types=1);

namespace app\tests\integration\services\ldap;

use app\models\AuditLog;
use app\models\LoginForm;
use app\models\User;
use app\services\LoginRateLimiter;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapRoleAssignments;
use app\services\ldap\LdapRoleMapping;
use app\services\ldap\LdapService;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * Directory sign-ins and the roles they give, against a fake directory: the
 * groups findings of the AD campaign. Each test is a regression of one.
 *
 * - GR-F01: a mapped role spelled otherwise than stored (`Viewer`,
 *   `operator `) was assigned although the user held it: a duplicate key,
 *   HTTP 500 for every web sign-in of the user.
 * - GR-F02: a group search that failed at the sign-in revoked every mapped
 *   role of the user, who was signed in.
 * - GR-F04: without a mapping, every sign-in revoked every role, also those
 *   an admin had granted.
 * - GR-F06: an LDAP_ROLE_MAPPING that did not parse became an empty one and
 *   revoked every mapped role.
 * - GR-F10: a mapped role that does not exist was skipped without a word,
 *   and the audit entry listed it among the user's roles.
 */
final class LdapGroupRolesTest extends DbTestCase
{
    use RestoresComponents;

    /** The password the directory holds for its users; a test value. */
    private const PASSWORD = 'directory-pass-4711';

    private const MAPPING = ['Admins' => 'admin', 'Ops' => 'operator', 'Viewers' => 'viewer'];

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
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 0, 'maxFailuresPerIp' => 0]));
        $this->configure(self::MAPPING);
        \Yii::$app->cache->flush();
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
     * LDAP with $mapping (a map, or the raw JSON of LDAP_ROLE_MAPPING) and
     * $defaultRole, a new fake directory.
     *
     * @param array<string, string>|string $mapping
     */
    private function configure(array|string $mapping, string $defaultRole = ''): void
    {
        $params = [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
            'autoProvision' => true,
            'roleMapping' => $mapping,
            'defaultRole' => $defaultRole,
        ];
        \Yii::$app->params['ldap'] = $params;
        $this->directory = new FakeLdapClient(LdapConfig::fromArray($params));
        $service = new LdapService();
        $service->client = $this->directory;
        $this->swapComponent('ldapService', $service);
    }

    /**
     * A person in the directory, a member of $groups.
     *
     * @param list<string> $groups
     */
    private function person(string $username, array $groups): void
    {
        $dn = 'uid=' . $username . ',dc=test';
        $this->directory->addUser($username, $dn, self::PASSWORD, ['uid' => $username, 'entryUUID' => 'uuid-' . $username, 'mail' => $username . '@example.com']);
        foreach ($groups as $group) {
            $this->directory->addGroupMembership($dn, $group);
        }
    }

    private function signIn(string $username): LoginForm
    {
        $form = new LoginForm();
        $form->username = $username;
        $form->password = self::PASSWORD;
        $form->validate();
        return $form;
    }

    private function account(string $username): User
    {
        $user = User::find()->where(['username' => $username])->one();
        $this->assertInstanceOf(User::class, $user, "no account {$username}");
        return $user;
    }

    /**
     * @return list<string>
     */
    private function rolesOf(string $username): array
    {
        return (new LdapRoleAssignments(\Yii::$app->authManager))->current((int)$this->account($username)->id);
    }

    private function grant(string $username, string $role): void
    {
        $auth = \Yii::$app->authManager;
        $auth->assign($auth->getRole($role), $this->account($username)->id);
    }

    private function since(): int
    {
        return (int)AuditLog::find()->max('id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(string $action, int $since): array
    {
        $entries = [];
        foreach (AuditLog::find()->where(['action' => $action])->andWhere(['>', 'id', $since])->orderBy(['id' => SORT_ASC])->all() as $entry) {
            $entries[] = (array)json_decode((string)$entry->metadata, true);
        }
        return $entries;
    }

    // ── GR-F01 ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function otherSpellings(): array
    {
        return [
            'capital first letter' => [['Viewers' => 'Viewer'], ''],
            'trailing blank' => [['Viewers' => 'viewer '], ''],
            'all capitals' => [['Viewers' => 'VIEWER'], ''],
            'the default role capitalised' => [[], 'Viewer'],
            'the default role with a mapping' => [['Admins' => 'admin'], 'Viewer'],
        ];
    }

    /**
     * regression GR-F01: a role spelled otherwise than stored is the stored
     * role: a sign-in validated twice (as the web form did up to 2.18.0), and
     * every later one, keeps the one assignment instead of failing with a
     * duplicate key.
     *
     * @param array<string, string> $mapping
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherSpellings')]
    public function testRegressionARoleSpelledOtherwiseThanStoredSignsInAgainAndAgain(array $mapping, string $defaultRole): void
    {
        $this->configure($mapping === [] ? '' : $mapping, $defaultRole);
        $this->person('gr01-user', ['Viewers']);
        $since = $this->since();

        foreach ([1, 2, 3] as $attempt) {
            $form = $this->signIn('gr01-user');
            $this->assertSame([], $form->getErrors(), "sign-in {$attempt}");
            $this->assertTrue($form->validate(), "the second validation of sign-in {$attempt}");
        }

        $this->assertSame(['viewer'], $this->rolesOf('gr01-user'));
        $provisioned = $this->entries(AuditLog::ACTION_LDAP_USER_PROVISIONED, $since);
        $this->assertSame(['viewer'], $provisioned[0]['roles'] ?? null, 'the stored name, not the configured spelling');
        $this->assertSame(
            [['added' => ['viewer'], 'removed' => [], 'final' => ['viewer'], 'via' => 'sign-in']],
            $this->entries(AuditLog::ACTION_LDAP_ROLES_CHANGED, $since),
            'the first sign-in assigned viewer, the later ones changed nothing'
        );
    }

    public function testRegressionAMappedRoleIsAddedByItsStoredName(): void
    {
        $this->person('gr01-new', []);
        $this->signIn('gr01-new');
        $user = $this->account('gr01-new');
        $since = $this->since();

        $change = (new LdapUserProvisioner())->reconcileRoles((int)$user->id, ['Admin ', 'OPERATOR', 'admin']);

        $this->assertSame(['admin', 'operator'], $change['added']);
        $this->assertSame(['admin', 'operator'], $change['final']);
        $this->assertSame(['admin', 'operator'], $this->rolesOf('gr01-new'));
        $this->assertSame($since, $this->since(), 'reconcileRoles() itself audits nothing');
    }

    // ── GR-F02 ─────────────────────────────────────────────────────────────

    /**
     * regression GR-F02: a sign-in whose group search fails is refused, the
     * roles stay as they are, and ldap.login.failed says why. Up to 2.18.0
     * the admin was signed in without admin.
     */
    public function testRegressionASignInWhoseGroupSearchFailsIsRefusedAndKeepsTheRoles(): void
    {
        $this->person('gr02-admin', ['Admins']);
        $this->assertSame([], $this->signIn('gr02-admin')->getErrors());
        $this->assertSame(['admin'], $this->rolesOf('gr02-admin'));
        $this->directory->failGroupSearch();
        $since = $this->since();

        $form = $this->signIn('gr02-admin');

        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'));
        $this->assertSame(['admin'], $this->rolesOf('gr02-admin'));
        $this->assertSame([], $this->entries(AuditLog::ACTION_LDAP_USER_SYNCED, $since));
        $this->assertSame([], $this->entries(AuditLog::ACTION_LDAP_ROLES_CHANGED, $since));
        $failed = $this->entries(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since);
        $this->assertSame(FakeLdapClient::GROUP_SEARCH_FAILURE, $failed[0]['reason'] ?? null);
    }

    public function testRegressionAFirstSignInWhoseGroupSearchFailsMakesNoAccount(): void
    {
        $this->configure(self::MAPPING, 'viewer');
        $this->person('gr02-new', ['Admins']);
        $this->directory->failGroupSearch();

        $this->assertFalse($this->signIn('gr02-new')->validate());
        $this->assertNull(User::find()->where(['username' => 'gr02-new'])->one(), 'no account with the default role instead of admin');
    }

    // ── GR-F04 ─────────────────────────────────────────────────────────────

    /**
     * regression GR-F04: without a mapping and a default role, a sign-in
     * keeps the roles an admin granted (the docs said so: "no permissions
     * until granted manually"); up to 2.18.0 it revoked them all.
     */
    public function testRegressionWithoutAMappingASignInKeepsTheRolesAnAdminGranted(): void
    {
        $this->configure('');
        $this->person('gr04-user', ['Admins']);
        $this->signIn('gr04-user');
        $this->assertSame([], $this->rolesOf('gr04-user'), 'a new account gets no role');
        $this->grant('gr04-user', 'operator');
        $since = $this->since();

        $this->assertSame([], $this->signIn('gr04-user')->getErrors());

        $this->assertSame(['operator'], $this->rolesOf('gr04-user'));
        $this->assertSame([], $this->entries(AuditLog::ACTION_LDAP_ROLES_CHANGED, $since));
    }

    public function testWithOnlyADefaultRoleANewAccountGetsItAndKeepsWhatAnAdminChanges(): void
    {
        $this->configure('', 'viewer');
        $this->person('gr04-default', []);
        $this->signIn('gr04-default');
        $this->assertSame(['viewer'], $this->rolesOf('gr04-default'));
        $auth = \Yii::$app->authManager;
        $auth->revokeAll((int)$this->account('gr04-default')->id);
        $this->grant('gr04-default', 'admin');

        $this->signIn('gr04-default');

        $this->assertSame(['admin'], $this->rolesOf('gr04-default'));
    }

    /**
     * With a mapping the directory decides every role of an LDAP user, as
     * documented: a role an admin set is replaced at the next sign-in, and
     * the Edit User form says so (UserForm::DIRECTORY_ROLES_HINT).
     */
    public function testWithAMappingTheDirectoryReplacesARoleAnAdminSet(): void
    {
        $this->person('gr04-mapped', ['Admins']);
        $this->signIn('gr04-mapped');
        \Yii::$app->authManager->revokeAll((int)$this->account('gr04-mapped')->id);
        $this->grant('gr04-mapped', 'viewer');

        $this->signIn('gr04-mapped');

        $this->assertSame(['admin'], $this->rolesOf('gr04-mapped'));
    }

    // ── GR-F06 ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string}>
     */
    public static function brokenMappings(): array
    {
        return [
            'trailing comma' => ['{"Admins":"admin",}'],
            'cut at an unquoted #' => ['{"Team'],
            'a pair whose group Compose emptied' => ['{"":"admin"}'],
            'two roles for one group' => ['{"admins":"viewer","Admins":"admin"}'],
        ];
    }

    /**
     * regression GR-F06: an LDAP_ROLE_MAPPING that does not parse refuses
     * every LDAP sign-in with its reason and keeps every role; up to 2.18.0
     * it became an empty mapping and the sign-in revoked admin.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenMappings')]
    public function testRegressionABrokenMappingRefusesTheSignInAndKeepsTheRoles(string $raw): void
    {
        $this->person('gr06-admin', ['Admins']);
        $this->signIn('gr06-admin');
        $this->assertSame(['admin'], $this->rolesOf('gr06-admin'));
        $this->configure($raw);
        $this->person('gr06-admin', ['Admins']);
        $since = $this->since();

        $form = $this->signIn('gr06-admin');

        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'));
        $this->assertSame(['admin'], $this->rolesOf('gr06-admin'));
        $failed = $this->entries(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since);
        $this->assertStringStartsWith(sprintf(LdapRoleMapping::INVALID, ''), (string)($failed[0]['reason'] ?? ''));
        $this->assertSame([], $this->entries(AuditLog::ACTION_LDAP_ROLES_CHANGED, $since));
    }

    // ── GR-F10 ─────────────────────────────────────────────────────────────

    /**
     * regression GR-F10: a mapped role that does not exist is skipped,
     * logged and audited as `unknown_roles`; `final` names the roles the
     * user holds, not the configured names.
     */
    public function testRegressionAMappedRoleThatDoesNotExistIsAuditedAsUnknown(): void
    {
        $this->person('gr10-user', ['Ops']);
        $this->signIn('gr10-user');
        $this->assertSame(['operator'], $this->rolesOf('gr10-user'));
        $this->configure(['Ops' => 'superuser']);
        $this->person('gr10-user', ['Ops']);
        $since = $this->since();
        $logger = \Yii::getLogger();
        $logger->flush();

        $this->assertSame([], $this->signIn('gr10-user')->getErrors());

        $this->assertSame([], $this->rolesOf('gr10-user'));
        $changed = $this->entries(AuditLog::ACTION_LDAP_ROLES_CHANGED, $since);
        $this->assertSame(['added' => [], 'removed' => ['operator'], 'final' => [], 'unknown_roles' => ['superuser'], 'via' => 'sign-in'], $changed[0] ?? null);
        $messages = array_map(static fn (array $m): string => is_string($m[0]) ? $m[0] : '', $logger->messages);
        $this->assertContains(sprintf(LdapRoleAssignments::UNKNOWN_ROLE_SKIPPED, 'superuser'), $messages);
    }

    public function testANewAccountsProvisionedEntryNamesTheRolesItGot(): void
    {
        $this->configure(['Ops' => 'operator', 'Admins' => 'superuser']);
        $this->person('gr10-new', ['Ops', 'Admins']);
        $since = $this->since();

        $this->signIn('gr10-new');

        $provisioned = $this->entries(AuditLog::ACTION_LDAP_USER_PROVISIONED, $since);
        $this->assertSame(['operator'], $provisioned[0]['roles'] ?? null);
        $this->assertSame(['superuser'], $provisioned[0]['unknown_roles'] ?? null);
    }
}
