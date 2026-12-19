<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\controllers\api\v1\UsersController;
use app\models\ApiToken;
use app\models\User;
use app\tests\integration\controllers\WebControllerTestCase;
use app\services\ldap\LdapService;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;

/**
 * regression (AD campaign ID-25): an objectGUID entered in its string form
 * (as Get-ADUser shows it) was stored as typed, while a sign-in stores the
 * hexadecimal of the bytes the directory sends: the account matched no
 * entry. While LDAP_ATTR_UID is objectGUID, POST and PUT store it in the
 * directory's form; "" clears it, so the next sign-in binds the account.
 */
final class UsersLdapGuidTest extends WebControllerTestCase
{
    use RestoresComponents;
    use TeamScopeFixtures;

    private const GUID = '84be745b-3356-43eb-925d-f7968b9ec0f6';

    private const STORED = '5b74be845633eb43925df7968b9ec0f6';

    private UsersController $ctrl;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        \Yii::$app->params['ldap'] = ['attrUid' => 'objectGUID'];
        $this->swapComponent('ldapService', new LdapService());
        $this->ctrl = new UsersController('api/v1/users', \Yii::$app);
        $admin = $this->createUserWithRole('guid_api_admin', 'admin');
        $admin->is_superadmin = true;
        $admin->save(false);
        ['raw' => $raw] = ApiToken::generate((int)$admin->id, 'guid-api');
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $raw);
        /** @var \yii\web\User<\yii\web\IdentityInterface> $userComponent */
        $userComponent = \Yii::$app->user;
        $userComponent->loginByAccessToken($raw);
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
     * @param array<string, mixed> $body
     */
    private function setBody(array $body): void
    {
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->setBodyParams($body);
    }

    private function ldapUser(): User
    {
        $user = $this->createUser('guid_api_user');
        $user->markAsLdapManaged();
        $user->ldap_uid = 'ffffffffffffffffffffffffffffffff';
        $user->save(false);
        return $user;
    }

    private function storedUid(int $id): ?string
    {
        $user = User::findOne($id);
        $this->assertNotNull($user);
        return $user->ldap_uid;
    }

    public function testRegressionAPutStoresAGuidOfTheStringFormAsTheDirectorySendsIt(): void
    {
        $user = $this->ldapUser();

        foreach ([self::GUID, '{' . strtoupper(self::GUID) . '}'] as $entered) {
            $this->setBody(['ldap_uid' => $entered]);
            $this->ctrl->actionUpdate((int)$user->id);
            $this->assertSame(self::STORED, $this->storedUid((int)$user->id), $entered);
        }
    }

    public function testRegressionAPostStoresAGuidOfTheStringFormAsTheDirectorySendsIt(): void
    {
        $this->setBody(['username' => 'guid_api_new', 'email' => 'guid_api_new@example.test', 'auth_source' => 'ldap', 'ldap_uid' => self::GUID]);

        $result = $this->ctrl->actionCreate();

        $this->assertIsArray($result['data'] ?? null, (string)json_encode($result));
        $this->assertSame(self::STORED, $result['data']['ldap_uid']);
    }

    public function testAnEmptyUidUnbindsTheAccountForItsNextSignIn(): void
    {
        $user = $this->ldapUser();
        $this->setBody(['ldap_uid' => '']);

        $this->ctrl->actionUpdate((int)$user->id);

        $this->assertNull($this->storedUid((int)$user->id));
    }

    public function testAUidOfATextAttributeIsStoredAsEntered(): void
    {
        \Yii::$app->params['ldap'] = ['attrUid' => 'entryUUID'];
        $this->swapComponent('ldapService', new LdapService());
        $user = $this->ldapUser();
        $this->setBody(['ldap_uid' => self::GUID]);

        $this->ctrl->actionUpdate((int)$user->id);

        $this->assertSame(self::GUID, $this->storedUid((int)$user->id));
    }
}
