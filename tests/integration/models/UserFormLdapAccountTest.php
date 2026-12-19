<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\User;
use app\models\UserForm;
use app\services\RoleGrantPolicy;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapGuid;
use app\services\ldap\LdapManagedRoles;
use app\services\ldap\LdapService;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * The Edit User form (New User and Edit) of LDAP accounts, as the AD
 * campaign's surface area found it:
 *
 * - regression SURF-05: New User required a password for an LDAP account
 *   ("Password cannot be blank.": load() built the rules while auth_source
 *   was still local) and dropped a typed one without a word;
 * - regression SURF-06: an LDAP UID another account has failed the save
 *   with the unique index's IntegrityException (a server error);
 * - regression SURF-07: a role set for an LDAP account whose roles the
 *   directory manages was saved, and the next sign-in replaced it;
 * - regression SURF-13: the form's changes of a username, email, DN or UID
 *   were not recorded as {from, to}.
 */
final class UserFormLdapAccountTest extends DbTestCase
{
    use RestoresComponents;

    private const GUID = '84be745b-3356-43eb-925d-f7968b9ec0f6';

    private const STORED = '5b74be845633eb43925df7968b9ec0f6';

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        $this->ldap(true, '');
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
     */
    private function ldap(bool $enabled, array|string $mapping): void
    {
        $params = ['enabled' => $enabled, 'host' => 'fake', 'baseDn' => 'dc=test', 'roleMapping' => $mapping, 'attrUid' => 'objectGUID'];
        \Yii::$app->params['ldap'] = $params;
        $service = new LdapService();
        $service->client = new FakeLdapClient(LdapConfig::fromArray($params));
        $this->swapComponent('ldapService', $service);
    }

    private function grants(): RoleGrantPolicy
    {
        /** @var \yii\rbac\ManagerInterface $auth */
        $auth = \Yii::$app->authManager;
        return new RoleGrantPolicy($auth, new User(['is_superadmin' => true]));
    }

    /**
     * The New User form, loaded as a POST of the browser sends it.
     *
     * @param array<string, string> $fields
     */
    private function newUserForm(array $fields): UserForm
    {
        $form = new UserForm($this->grants());
        $this->assertTrue($form->load(['UserForm' => $fields + [
            'email' => ($fields['username'] ?? 'x') . '@example.test',
            'role' => 'viewer',
            'status' => (string)User::STATUS_ACTIVE,
        ]]));
        return $form;
    }

    public function testRegressionANewLdapAccountIsCreatedWithoutAPassword(): void
    {
        $form = $this->newUserForm(['username' => 'sf05-nopw', 'auth_source' => 'ldap', 'password' => '']);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $user = User::findOne(['username' => 'sf05-nopw']);
        $this->assertNotNull($user);
        $this->assertSame(User::AUTH_SOURCE_LDAP, $user->auth_source);
        $this->assertSame(User::LDAP_PASSWORD_SENTINEL, $user->password_hash);
    }

    public function testRegressionAPasswordForANewLdapAccountIsRefusedNotDropped(): void
    {
        $form = $this->newUserForm(['username' => 'sf05-pw', 'auth_source' => 'ldap', 'password' => 'typed-password']);

        $this->assertFalse($form->save());
        $this->assertSame([UserForm::LDAP_PASSWORD_REFUSED], $form->getErrors('password'));
        $this->assertNull(User::findOne(['username' => 'sf05-pw']), 'nothing was created');
    }

    public function testANewLocalAccountStillNeedsAPassword(): void
    {
        $form = $this->newUserForm(['username' => 'sf05-local', 'auth_source' => 'local', 'password' => '']);

        $this->assertFalse($form->save());
        $this->assertSame(['Password cannot be blank.'], $form->getErrors('password'));
    }

    public function testTheRequiredRuleOfThePasswordFollowsTheSourceInTheBrowserToo(): void
    {
        $form = new UserForm($this->grants());
        $required = null;
        foreach ($form->getActiveValidators('password') as $validator) {
            if ($validator instanceof \yii\validators\RequiredValidator) {
                $required = $validator;
            }
        }
        $this->assertNotNull($required, 'a new user has the rule');
        $this->assertStringContainsString("'ldap'", (string)$required->whenClient, 'the browser skips it for an LDAP account');
    }

    public function testRegressionAnLdapUidAnotherAccountHasIsAFormErrorNotAServerError(): void
    {
        $holder = $this->createUser('sf06-holder');
        $holder->markAsLdapManaged();
        $holder->ldap_uid = self::STORED;
        $holder->save(false);

        // The string form of the holder's GUID is the same UID.
        $form = $this->newUserForm(['username' => 'sf06-dup', 'auth_source' => 'ldap', 'ldap_uid' => self::GUID]);

        $this->assertFalse($form->save());
        $this->assertSame([User::LDAP_UID_TAKEN], $form->getErrors('ldap_uid'));
        $this->assertNull(User::findOne(['username' => 'sf06-dup']));
    }

    public function testAnLdapUidThatIsNoGuidIsRefusedWhileTheUidAttributeIsObjectGuid(): void
    {
        $form = $this->newUserForm(['username' => 'sf06-typo', 'auth_source' => 'ldap', 'ldap_uid' => '84be745b-3356-43eb-925d-f7968b9ec0f']);

        $this->assertFalse($form->save());
        $this->assertSame([LdapGuid::NOT_A_GUID], $form->getErrors('ldap_uid'));
    }

    public function testANewLdapAccountStoresTheGuidInTheDirectorysForm(): void
    {
        $form = $this->newUserForm(['username' => 'sf06-guid', 'auth_source' => 'ldap', 'ldap_uid' => '{' . strtoupper(self::GUID) . '}']);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $this->assertSame(self::STORED, User::findOne(['username' => 'sf06-guid'])?->ldap_uid);
    }

    public function testTheUidOfALocalAccountIsNotChecked(): void
    {
        $form = $this->newUserForm(['username' => 'sf06-local', 'auth_source' => 'local', 'password' => 'local-password', 'ldap_uid' => 'not-a-guid']);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $this->assertNull(User::findOne(['username' => 'sf06-local'])?->ldap_uid);
    }

    private function boundLdapAccount(string $name, ?string $role): User
    {
        $user = $this->createUser($name);
        $user->markAsLdapManaged();
        $user->ldap_uid = str_pad(bin2hex($name), 32, '0');
        $user->save(false);
        $user->refresh();
        if ($role !== null) {
            $auth = \Yii::$app->authManager;
            $this->assertNotNull($auth);
            $roleItem = $auth->getRole($role);
            $this->assertNotNull($roleItem);
            $auth->assign($roleItem, (int)$user->id);
        }
        return $user;
    }

    /**
     * @return list<string>
     */
    private function rolesOf(User $user): array
    {
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);
        $names = array_keys($auth->getAssignments((int)$user->id));
        sort($names);
        return array_map('strval', $names);
    }

    public function testRegressionAnotherRoleOfAnAccountWhoseRolesTheDirectoryManagesIsRefused(): void
    {
        $this->ldap(true, ['Ops' => 'operator']);
        $user = $this->boundLdapAccount('sf07-managed', 'operator');
        $form = UserForm::fromUser($user, $this->grants());
        $this->assertTrue($form->rolesFromDirectory());

        $form->load(['UserForm' => ['role' => 'viewer']]);

        $this->assertFalse($form->save());
        $this->assertSame([LdapManagedRoles::REFUSED], $form->getErrors('role'));
        $this->assertSame(['operator'], $this->rolesOf($user), 'the role stays');
    }

    public function testSavingTheFormOfAnAccountWithoutARoleWhoseRolesTheDirectoryManagesAssignsNone(): void
    {
        $this->ldap(true, ['Ops' => 'operator']);
        $user = $this->boundLdapAccount('sf07-none', null);
        $form = UserForm::fromUser($user, $this->grants());
        $this->assertSame('viewer', $form->role, 'the form shows viewer for a user without a role');

        // The disabled Role field is not posted: only the status changes.
        $form->load(['UserForm' => ['status' => (string)User::STATUS_INACTIVE]]);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $this->assertSame([], $this->rolesOf($user), 'no viewer was assigned (up to 2.18.0 a rename assigned it)');
        $this->assertSame(User::STATUS_INACTIVE, (int)User::findOne($user->id)?->status);
    }

    public function testWithoutAMappingTheRoleOfAnLdapAccountIsSetHere(): void
    {
        $this->ldap(true, '');
        $user = $this->boundLdapAccount('sf07-local-roles', 'viewer');
        $form = UserForm::fromUser($user, $this->grants());
        $this->assertFalse($form->rolesFromDirectory());

        $form->load(['UserForm' => ['role' => 'operator']]);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $this->assertSame(['operator'], $this->rolesOf($user));
    }

    public function testRegressionARenameIsRecordedAsFromTo(): void
    {
        $user = $this->createUser('sf13-before');
        $user->refresh();
        $before = ['username' => (string)$user->username, 'email' => (string)$user->email];
        $form = UserForm::fromUser($user, $this->grants());

        $form->load(['UserForm' => ['username' => 'sf13-after', 'email' => 'sf13-after@example.test']]);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $this->assertSame(['identity' => [
            'username' => ['from' => $before['username'], 'to' => 'sf13-after'],
            'email' => ['from' => $before['email'], 'to' => 'sf13-after@example.test'],
        ]], $form->identityChanges());
    }

    public function testASaveThatChangesNoIdentityRecordsNone(): void
    {
        $user = $this->createUser('sf13-same');
        $user->refresh();
        $form = UserForm::fromUser($user, $this->grants());

        $form->load(['UserForm' => ['status' => (string)User::STATUS_ACTIVE]]);

        $this->assertTrue($form->save(), (string)json_encode($form->errors));
        $this->assertSame([], $form->identityChanges());
    }
}
