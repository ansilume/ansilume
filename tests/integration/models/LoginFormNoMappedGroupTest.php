<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\AuditLog;
use app\models\LoginForm;
use app\models\User;
use app\services\LoginRateLimiter;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapProvisioningAudit;
use app\services\ldap\LdapRoleAssignments;
use app\services\ldap\LdapService;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * Item 3 of critic N2 of the AD campaign: a sign-in whose group search
 * finds no group of LDAP_ROLE_MAPPING for a user who holds mapped roles
 * signs in, and the roles follow the directory (they are revoked), as
 * designed; ldap.user.roles_changed now says why
 * ({@see LdapProvisioningAudit::NO_MAPPED_GROUP}), where it listed only
 * the roles removed, so that a mapped group moved or renamed in the
 * directory, or a group filter that matches nothing, can be told from a
 * user who left the group.
 */
final class LoginFormNoMappedGroupTest extends DbTestCase
{
    use RestoresComponents;

    /** The password the directory holds for its users; a test value. */
    private const PASSWORD = 'directory-pass-4711';

    private const ADMINS = 'cn=Admins,ou=groups,dc=test';

    private FakeLdapClient $directory;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        $auth = \Yii::$app->authManager;
        foreach (['admin', 'viewer'] as $name) {
            if ($auth->getRole($name) === null) {
                $auth->add($auth->createRole($name));
            }
        }
        $config = [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
            'autoProvision' => true,
            'roleMapping' => [self::ADMINS => 'admin'],
        ];
        \Yii::$app->params['ldap'] = $config;
        $this->directory = new FakeLdapClient(LdapConfig::fromArray($config));
        $service = new LdapService();
        $service->client = $this->directory;
        $this->swapComponent('ldapService', $service);
        $this->swapComponent('ldapUserProvisioner', new LdapUserProvisioner());
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 0, 'maxFailuresPerIp' => 0]));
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
     * An admin who signed in before, in the directory as a member of the
     * group $groupDn.
     */
    private function admin(string $groupDn): User
    {
        $username = 'nmg-' . substr(md5(uniqid('', true)), 0, 10);
        $dn = 'uid=' . $username . ',dc=test';
        $this->directory->addUser($username, $dn, self::PASSWORD, ['uid' => $username, 'entryUUID' => 'uuid-' . $username, 'mail' => $username . '@example.com']);
        $this->directory->addGroupMembership($dn, 'Admins', $groupDn);
        $user = new User();
        $user->username = $username;
        $user->email = $username . '@example.com';
        $user->markAsLdapManaged();
        $user->ldap_uid = 'uuid-' . $username;
        $user->ldap_dn = $dn;
        $user->generateAuthKey();
        $user->status = User::STATUS_ACTIVE;
        $user->save(false);
        $auth = \Yii::$app->authManager;
        $auth->assign($auth->getRole('admin'), $user->id);
        return $user;
    }

    /**
     * @return array<string, mixed>|null the metadata of the user's last ldap.user.roles_changed entry
     */
    private function rolesChanged(User $user): ?array
    {
        $entry = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_ROLES_CHANGED, 'object_id' => $user->id])
            ->orderBy(['id' => SORT_DESC])->one();
        return $entry instanceof AuditLog ? (array)json_decode((string)$entry->metadata, true) : null;
    }

    private function signIn(User $user): bool
    {
        $form = new LoginForm();
        $form->username = (string)$user->username;
        $form->password = self::PASSWORD;
        return $form->validate();
    }

    /**
     * regression N2: the admin group was moved to another OU, so the DN key
     * names no group. The sign-in works and revokes admin (the roles follow
     * the directory), and the entry says that no mapped group was found.
     */
    public function testRegressionASignInWithoutAMappedGroupIsAuditedAsSuch(): void
    {
        $user = $this->admin('cn=Admins,ou=moved,ou=groups,dc=test');

        $this->assertTrue($this->signIn($user), 'the sign-in works as designed');

        $this->assertSame([], (new LdapRoleAssignments(\Yii::$app->authManager))->current((int)$user->id));
        $metadata = $this->rolesChanged($user);
        $this->assertNotNull($metadata);
        $this->assertSame(['admin'], $metadata['removed'] ?? null);
        $this->assertSame(LdapProvisioningAudit::NO_MAPPED_GROUP, $metadata['no_mapped_group'] ?? null);
        $this->assertSame(['Admins'], $metadata['groups'] ?? null);
        $this->assertSame('sign-in', $metadata['via'] ?? null);
    }

    public function testASignInThroughAMappedGroupChangesNoRoleAndSaysNothing(): void
    {
        $user = $this->admin(self::ADMINS);

        $this->assertTrue($this->signIn($user));

        $this->assertSame(['admin'], (new LdapRoleAssignments(\Yii::$app->authManager))->current((int)$user->id));
        $this->assertNull($this->rolesChanged($user));
    }

    /**
     * A user who gets LDAP_DEFAULT_ROLE instead of a mapped role is in no
     * mapped group either; the entry lists at most GROUPS_LISTED groups and
     * counts them all.
     */
    public function testTheEntryCountsTheGroupsAndListsTheFirstOnes(): void
    {
        $user = $this->admin('cn=Admins,ou=moved,ou=groups,dc=test');
        for ($i = 0; $i < LdapProvisioningAudit::GROUPS_LISTED + 4; $i++) {
            $this->directory->addGroupMembership((string)$user->ldap_dn, 'Team ' . $i);
        }

        $this->assertTrue($this->signIn($user));

        $metadata = (array)$this->rolesChanged($user);
        $this->assertSame(LdapProvisioningAudit::GROUPS_LISTED + 5, $metadata['groups_found'] ?? null);
        $this->assertCount(LdapProvisioningAudit::GROUPS_LISTED, (array)($metadata['groups'] ?? []));
    }
}
