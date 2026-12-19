<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\User;
use app\models\UserForm;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * Regression (GR-F04 of the AD campaign): the Edit User form of an LDAP
 * account offered the Role field without a word, and the next sign-in took
 * the role an admin set there away, also without any mapping. The form
 * says who manages the roles of an LDAP account: the directory while
 * LDAP_ROLE_MAPPING maps a group, Ansilume otherwise.
 */
final class UserFormLdapRoleHintTest extends DbTestCase
{
    use RestoresComponents;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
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
        $params = ['enabled' => $enabled, 'host' => 'fake', 'baseDn' => 'dc=test', 'roleMapping' => $mapping];
        \Yii::$app->params['ldap'] = $params;
        $service = new LdapService();
        $service->client = new FakeLdapClient(LdapConfig::fromArray($params));
        $this->swapComponent('ldapService', $service);
    }

    private function ldapAccount(): User
    {
        $user = $this->createUser('hint-ldap');
        $user->markAsLdapManaged();
        $user->ldap_uid = 'uuid-hint-ldap';
        $user->save(false);
        $user->refresh();
        return $user;
    }

    public function testRegressionTheFormSaysTheDirectoryManagesTheRolesWhileTheMappingMapsAGroup(): void
    {
        $this->ldap(true, ['Admins' => 'admin']);

        $this->assertSame(UserForm::DIRECTORY_ROLES_HINT, UserForm::fromUser($this->ldapAccount())->roleHint());
        $local = $this->createUser('hint-local');
        $local->refresh();
        $this->assertNull(UserForm::fromUser($local)->roleHint(), 'a local account');
    }

    public function testRegressionWithoutAMappingTheFormSaysAnsilumeManagesTheRoles(): void
    {
        $this->ldap(true, '');
        $this->assertSame(UserForm::LOCAL_ROLES_HINT, UserForm::fromUser($this->ldapAccount())->roleHint());
    }

    public function testWithLdapDisabledTheFormSaysAnsilumeManagesTheRoles(): void
    {
        $this->ldap(false, ['Admins' => 'admin']);
        $this->assertSame(UserForm::LOCAL_ROLES_HINT, UserForm::fromUser($this->ldapAccount())->roleHint());
    }

    public function testAnInvalidMappingManagesNoRoles(): void
    {
        $this->ldap(true, '{"Admins":"admin",}');
        $this->assertSame(UserForm::LOCAL_ROLES_HINT, UserForm::fromUser($this->ldapAccount())->roleHint());
    }

    public function testTheHintComesBeforeTheHintOfSeveralRoles(): void
    {
        $this->ldap(true, ['Admins' => 'admin']);
        $user = $this->ldapAccount();
        $auth = \Yii::$app->authManager;
        foreach (['operator', 'viewer'] as $name) {
            $role = $auth->getRole($name) ?? $auth->createRole($name);
            if ($auth->getRole($name) === null) {
                $auth->add($role);
            }
            $auth->assign($role, $user->id);
        }

        $this->assertSame(
            UserForm::DIRECTORY_ROLES_HINT . ' ' . sprintf(UserForm::SEVERAL_ROLES_HINT, 'operator, viewer'),
            UserForm::fromUser($user)->roleHint()
        );
    }

    public function testWithoutTheLdapServiceTheFormSaysAnsilumeManagesTheRoles(): void
    {
        $this->swapComponent('ldapService', new \stdClass());
        $this->assertSame(UserForm::LOCAL_ROLES_HINT, UserForm::fromUser($this->ldapAccount())->roleHint());
    }
}
