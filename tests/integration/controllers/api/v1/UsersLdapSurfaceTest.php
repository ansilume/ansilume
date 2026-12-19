<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\components\SubmittedText;
use app\controllers\api\v1\UsersController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\User;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapGuid;
use app\services\ldap\LdapManagedRoles;
use app\services\ldap\LdapService;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use app\tests\integration\controllers\WebControllerTestCase;

/**
 * /api/v1/users as the AD campaign's surface area found it:
 *
 * - regression SURF-03: a PUT of ldap_uid rebinds the account to another
 *   directory entry, and user.updated did not record it;
 * - regression SURF-06: an ldap_uid another account has answered 500
 *   (the unique index's IntegrityException); a typo of an objectGUID was
 *   stored and the account matched no entry;
 * - regression SURF-07: a role of an LDAP account whose roles the
 *   directory manages was taken, and the next sign-in replaced it;
 * - regression SURF-11: a list where a text belongs answered 500;
 * - regression SURF-14: the list could not be searched.
 */
final class UsersLdapSurfaceTest extends WebControllerTestCase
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
        $this->ldap('');
        $this->ctrl = new UsersController('api/v1/users', \Yii::$app);
        $admin = $this->createUserWithRole('surf_api_admin', 'admin');
        $admin->is_superadmin = true;
        $admin->save(false);
        ['raw' => $raw] = ApiToken::generate((int)$admin->id, 'surf-api');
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
     * @param array<string, string>|string $mapping
     */
    private function ldap(array|string $mapping): void
    {
        $params = ['enabled' => true, 'host' => 'fake', 'baseDn' => 'dc=test', 'attrUid' => 'objectGUID', 'roleMapping' => $mapping];
        \Yii::$app->params['ldap'] = $params;
        $service = new LdapService();
        $service->client = new FakeLdapClient(LdapConfig::fromArray($params));
        $this->swapComponent('ldapService', $service);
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

    /**
     * @param array<string, mixed> $query
     */
    private function setQuery(array $query): void
    {
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->setQueryParams($query);
    }

    private function ldapAccount(string $name, string $uid): User
    {
        $user = $this->createUser($name);
        $user->markAsLdapManaged();
        $user->ldap_uid = $uid;
        $user->save(false);
        $user->refresh();
        return $user;
    }

    /**
     * @param mixed $answer
     */
    private function assertRefused(string $message, $answer): void
    {
        $this->assertSame(['error' => ['message' => $message]], $answer);
        $this->assertSame(422, \Yii::$app->response->statusCode);
    }

    private function updateEntry(int $userId): ?array
    {
        $entry = AuditLog::find()->where(['action' => AuditLog::ACTION_USER_UPDATED, 'object_id' => $userId])->orderBy(['id' => SORT_DESC])->one();
        if ($entry === null) {
            return null;
        }
        $context = json_decode((string)$entry->metadata, true);
        return is_array($context) ? $context : null;
    }

    /**
     * regression (review of the AD campaign): POST and PUT stored a username
     * with blanks around it, which the sign-in, trimming the typed name, no
     * longer found.
     */
    public function testRegressionAUsernameIsStoredWithoutBlanksAround(): void
    {
        $this->setBody(['username' => ' blanks-api ', 'email' => 'blanks-api@example.test', 'password' => 'long-enough', 'auth_source' => 'local']);
        $this->ctrl->actionCreate();
        $this->assertSame(201, \Yii::$app->response->statusCode);
        $created = User::findOne(['email' => 'blanks-api@example.test']);
        $this->assertNotNull($created);
        $this->assertSame('blanks-api', User::find()->select('username')->where(['id' => $created->id])->scalar());

        $this->setBody(['username' => "\tblanks-api-2 "]);
        $this->ctrl->actionUpdate((int)$created->id);
        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertSame('blanks-api-2', User::find()->select('username')->where(['id' => $created->id])->scalar());
    }

    // ── SURF-11 ────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string}>
     */
    public static function textFields(): array
    {
        return ['username' => ['username'], 'email' => ['email'], 'password' => ['password'], 'auth_source' => ['auth_source'], 'ldap_dn' => ['ldap_dn'], 'ldap_uid' => ['ldap_uid']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('textFields')]
    public function testRegressionAListWhereTextBelongsAnswers422(string $field): void
    {
        $body = ['username' => 'surf11-new', 'email' => 'surf11-new@example.test', 'password' => 'long-enough', 'auth_source' => 'local'];
        $this->setBody([$field => ['x']] + $body);
        $this->assertRefused(sprintf(SubmittedText::NOT_TEXT, $field), $this->ctrl->actionCreate());
        $this->assertNull(User::findOne(['email' => 'surf11-new@example.test']), 'nothing was created');

        $target = $this->ldapAccount('surf11-target', self::STORED);
        $this->setBody([$field => ['x']]);
        $this->assertRefused(sprintf(SubmittedText::NOT_TEXT, $field), $this->ctrl->actionUpdate((int)$target->id));
        $this->assertNull($this->updateEntry((int)$target->id), 'nothing was written');
    }

    // ── SURF-03 / SURF-06 ──────────────────────────────────────────────────

    public function testRegressionAnLdapUidAnotherAccountHasAnswers422NotAServerError(): void
    {
        $this->ldapAccount('surf06-holder', self::STORED);
        $other = $this->ldapAccount('surf06-other', 'ffffffffffffffffffffffffffffffff');

        $this->setBody(['ldap_uid' => self::GUID]);
        $this->assertRefused(User::LDAP_UID_TAKEN, $this->ctrl->actionUpdate((int)$other->id));
        $this->assertSame('ffffffffffffffffffffffffffffffff', User::findOne($other->id)?->ldap_uid);

        $this->setBody(['username' => 'surf06-new', 'email' => 'surf06-new@example.test', 'auth_source' => 'ldap', 'ldap_uid' => strtoupper(self::STORED)]);
        $this->assertRefused(User::LDAP_UID_TAKEN, $this->ctrl->actionCreate());
        $this->assertNull(User::findOne(['email' => 'surf06-new@example.test']));
    }

    public function testRegressionAnLdapUidThatIsNoObjectGuidAnswers422(): void
    {
        $user = $this->ldapAccount('surf06-typo', self::STORED);

        foreach (['84be745b-3356-43eb-925d-f7968b9ec0f', 'jdoe', str_repeat('g', 32)] as $typo) {
            $this->setBody(['ldap_uid' => $typo]);
            $this->assertRefused(LdapGuid::NOT_A_GUID, $this->ctrl->actionUpdate((int)$user->id));
            $this->assertSame(self::STORED, User::findOne($user->id)?->ldap_uid, $typo);
        }
    }

    public function testRegressionARebindIsRecordedAsFromTo(): void
    {
        $user = $this->ldapAccount('surf03-rebind', self::STORED);

        $this->setBody(['ldap_uid' => 'abcdefabcdefabcdefabcdefabcdefab', 'ldap_dn' => 'CN=other,DC=test']);
        $answer = $this->ctrl->actionUpdate((int)$user->id);

        $this->assertSame(200, \Yii::$app->response->statusCode, (string)json_encode($answer));
        $identity = $this->updateEntry((int)$user->id)['identity'] ?? null;
        $this->assertSame([
            'ldap_dn' => ['from' => null, 'to' => 'CN=other,DC=test'],
            'ldap_uid' => ['from' => self::STORED, 'to' => 'abcdefabcdefabcdefabcdefabcdefab'],
        ], $identity);
    }

    public function testAnUnbindIsRecordedToo(): void
    {
        $user = $this->ldapAccount('surf03-unbind', self::STORED);
        $this->setBody(['ldap_uid' => '']);

        $this->ctrl->actionUpdate((int)$user->id);

        $this->assertSame(['ldap_uid' => ['from' => self::STORED, 'to' => null]], $this->updateEntry((int)$user->id)['identity'] ?? null);
    }

    // ── SURF-07 ────────────────────────────────────────────────────────────

    public function testRegressionAnotherRoleOfAnAccountWhoseRolesTheDirectoryManagesIsRefused(): void
    {
        $this->ldap(['Ops' => 'operator']);
        $user = $this->ldapAccount('surf07-managed', self::STORED);
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);
        $operator = $auth->getRole('operator');
        $this->assertNotNull($operator);
        $auth->assign($operator, (int)$user->id);

        $this->setBody(['role' => 'admin']);
        $this->assertRefused(LdapManagedRoles::REFUSED, $this->ctrl->actionUpdate((int)$user->id));
        $this->assertSame(['operator'], array_keys($auth->getAssignments((int)$user->id)));

        // The role it has, as GET answers it, is taken.
        $this->setBody(['role' => 'operator', 'status' => User::STATUS_ACTIVE]);
        $this->ctrl->actionUpdate((int)$user->id);
        $this->assertSame(200, \Yii::$app->response->statusCode);
    }

    public function testWithoutAMappingTheRoleOfAnLdapAccountIsSetHere(): void
    {
        $user = $this->ldapAccount('surf07-local', self::STORED);
        $this->setBody(['role' => 'operator']);

        $this->ctrl->actionUpdate((int)$user->id);

        $this->assertSame(200, \Yii::$app->response->statusCode);
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);
        $this->assertSame(['operator'], array_keys($auth->getAssignments((int)$user->id)));
    }

    public function testALocalAccountTakesARoleWhileTheDirectoryManagesTheRolesOfLdapAccounts(): void
    {
        $this->ldap(['Ops' => 'operator']);
        $user = $this->createUser('surf07-plain');
        $this->setBody(['role' => 'operator']);

        $this->ctrl->actionUpdate((int)$user->id);

        $this->assertSame(200, \Yii::$app->response->statusCode);
    }

    // ── SURF-14 ────────────────────────────────────────────────────────────

    /**
     * @return list<string>
     */
    private function listed(array $query): array
    {
        $this->setQuery($query);
        $answer = $this->ctrl->actionIndex();
        $this->assertIsArray($answer['data'] ?? null, (string)json_encode($answer));
        return array_map(static fn (array $row): string => (string)$row['username'], $answer['data']);
    }

    public function testRegressionTheListFindsAUserPastTheFirstPage(): void
    {
        $needle = $this->createUser('surf14-needle');
        for ($i = 0; $i < 30; $i++) {
            $this->createUser('surf14-filler-' . $i);
        }
        $this->assertNotContains($needle->username, $this->listed([]), 'precondition: not on the first page');

        $this->assertSame([$needle->username], $this->listed(['q' => 'surf14-NEEDLE']));
        $this->assertSame([$needle->username], $this->listed(['q' => '  ' . (string)$needle->email . ' ']), 'by email');
    }

    public function testTheSearchTakesWildcardsAsThemselves(): void
    {
        $this->createUser('surf14-plain');
        $this->assertSame([], $this->listed(['q' => 'surf14%plain']));
        $this->assertSame([], $this->listed(['q' => 'surf14_plain']));
    }

    public function testTheListFiltersBySource(): void
    {
        $ldap = $this->ldapAccount('surf14-ldap', self::STORED);
        $local = $this->createUser('surf14-local');

        $this->assertSame([$ldap->username], $this->listed(['q' => 'surf14-', 'auth_source' => 'ldap']));
        $this->assertSame([$local->username], $this->listed(['q' => 'surf14-', 'auth_source' => 'local']));
        $both = $this->listed(['q' => 'surf14-', 'auth_source' => 'other']);
        sort($both);
        $this->assertSame([$ldap->username, $local->username], $both, 'an unknown source filters nothing');
    }

    public function testAQueryThatIsNoTextFiltersNothing(): void
    {
        $this->createUser('surf14-any');
        $this->assertNotSame([], $this->listed(['q' => ['x'], 'auth_source' => ['ldap']]));
        $this->assertSame(200, \Yii::$app->response->statusCode);
    }
}
