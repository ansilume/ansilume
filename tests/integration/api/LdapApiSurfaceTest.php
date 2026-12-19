<?php

declare(strict_types=1);

namespace app\tests\integration\api;

use app\components\SubmittedText;
use app\controllers\api\v1\LdapController;
use app\models\AuditLog;
use app\services\LoginRateLimiter;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSyncStatus;
use app\services\ldap\PhpLdapClient;
use app\tests\integration\RestoresComponents;
use app\tests\integration\controllers\WebControllerTestCase;

/**
 * POST /api/v1/admin/ldap/test as the AD campaign's surface area found it:
 *
 * - regression SURF-11: a username or password that was no text (a JSON
 *   list) answered 500: its (string) cast warned, which the error handler
 *   turned into an exception. It answers 422 before the directory is asked;
 * - regression SURF-12: ldap.test.performed recorded neither whether the
 *   user's bind was sent nor what it gave, nor why a test failed, although a
 *   test with a password counts toward the AD lockout;
 * - regression SURF-04: the answer listed only the mapped roles, never the
 *   default role every signed-in user holds.
 */
final class LdapApiSurfaceTest extends WebControllerTestCase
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

    private function directory(): FakeLdapClient
    {
        $params = ['enabled' => true, 'host' => 'fake', 'baseDn' => 'dc=test', 'attrUsername' => 'uid', 'attrEmail' => 'mail', 'attrUid' => 'entryUUID'];
        \Yii::$app->params['ldap'] = $params;
        $service = new LdapService();
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $service->client = $client;
        $this->swapComponent('ldapService', $service);
        $client->addUser('jdoe', 'uid=jdoe,dc=test', 'right-pw', ['uid' => 'jdoe', 'mail' => 'jdoe@example.com', 'entryUUID' => 'guid-jdoe']);
        $admin = $this->createUser('surf-ldap-admin');
        $admin->is_superadmin = true;
        $admin->save(false);
        $this->loginAs($admin);
        return $client;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function test(array $body): array
    {
        $this->setPost($body);
        $answer = (new LdapController('admin/ldap', \Yii::$app))->actionTest();
        $this->assertIsArray($answer);
        return $answer;
    }

    private function lastAuditId(): int
    {
        return (int)AuditLog::find()->max('id');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function auditSince(int $since): ?array
    {
        $entry = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_TEST_PERFORMED])->andWhere(['>', 'id', $since])->orderBy(['id' => SORT_DESC])->one();
        if ($entry === null) {
            return null;
        }
        $context = json_decode((string)$entry->metadata, true);
        $this->assertIsArray($context);
        return $context;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function notText(): array
    {
        return [
            'a list as username' => [['username' => ['jdoe']], 'username'],
            'an object as username' => [['username' => ['a' => 'b']], 'username'],
            'a list as password' => [['username' => 'jdoe', 'password' => ['right-pw']], 'password'],
            'a boolean as password' => [['username' => 'jdoe', 'password' => true], 'password'],
            'a float as username' => [['username' => 1.5], 'username'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notText')]
    public function testRegressionAValueThatIsNoTextAnswers422BeforeTheDirectoryIsAsked(array $body, string $field): void
    {
        $client = $this->directory();
        $since = $this->lastAuditId();

        $answer = $this->test($body);

        $this->assertSame(['error' => ['message' => sprintf(SubmittedText::NOT_TEXT, $field)]], $answer);
        $this->assertSame(422, \Yii::$app->response->statusCode);
        $this->assertSame(0, $client->userBinds, 'no bind was sent');
        $this->assertNull($this->auditSince($since), 'nothing was tested, so nothing is audited');
    }

    public function testAWholeNumberAsUsernameIsTakenAsItsDigits(): void
    {
        $this->directory();
        $answer = $this->test(['username' => 12345]);
        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertFalse($answer['data']['user']['found']);
    }

    public function testRegressionTheAuditSaysTheUsersBindWasAccepted(): void
    {
        $this->directory();
        $since = $this->lastAuditId();

        $answer = $this->test(['username' => 'jdoe', 'password' => 'right-pw']);

        $this->assertTrue($answer['data']['user']['found']);
        $this->assertSame(
            ['username' => 'jdoe', 'password_provided' => true, 'service_bind' => true, 'user_found' => true, 'user_bind' => LdapService::USER_BIND_ACCEPTED, 'error' => null],
            $this->auditSince($since)
        );
    }

    public function testRegressionTheAuditSaysTheUsersBindWasRefusedAndWhy(): void
    {
        $this->directory();
        $since = $this->lastAuditId();

        $answer = $this->test(['username' => 'jdoe', 'password' => 'wrong-pw']);

        $reason = sprintf(LdapService::USER_BIND_FAILED, LdapService::INVALID_CREDENTIALS);
        $this->assertSame(['found' => false, 'error' => $reason], $answer['data']['user']);
        $audit = $this->auditSince($since);
        $this->assertSame(LdapService::USER_BIND_REFUSED, $audit['user_bind'] ?? null);
        $this->assertSame($reason, $audit['error'] ?? null);
        $this->assertStringNotContainsString('wrong-pw', (string)json_encode($audit));
    }

    /**
     * regression (review of the AD campaign): a test with a password bound
     * as the user without the sign-in throttle, so an admin token sent
     * wrong passwords to any directory account without a limit and locked
     * it out in Active Directory. The test counts against the throttle of
     * the directory account and sends no bind while it is throttled.
     */
    public function testRegressionAPasswordTestCountsAgainstTheThrottleOfTheAccount(): void
    {
        \Yii::$app->cache->flush();
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 3, 'maxFailuresPerIp' => 0]));
        $client = $this->directory();
        for ($i = 1; $i <= 3; $i++) {
            $this->assertFalse($this->test(['username' => 'jdoe', 'password' => 'wrong-' . $i])['data']['user']['found']);
        }
        $this->assertSame(3, $client->userBinds);
        $since = $this->lastAuditId();

        $answer = $this->test(['username' => 'jdoe', 'password' => 'right-pw']);

        $this->assertSame(['found' => false, 'error' => LdapService::ACCOUNT_THROTTLED], $answer['data']['user']);
        $this->assertSame(3, $client->userBinds, 'no bind was sent while the account is throttled');
        $this->assertSame(LdapService::ACCOUNT_THROTTLED, $this->auditSince($since)['error'] ?? null);
        $this->assertFalse((new LoginRateLimiter(['maxFailuresPerUsername' => 3]))->attemptAccount('guid-jdoe'), 'a sign-in of the account is throttled too');
    }

    public function testAPasswordTestThatPassesStartsTheWindowOfTheAccountAgain(): void
    {
        \Yii::$app->cache->flush();
        $limiter = new LoginRateLimiter(['maxFailuresPerUsername' => 2, 'maxFailuresPerIp' => 0]);
        $this->swapComponent('loginRateLimiter', $limiter);
        $this->directory();
        $this->test(['username' => 'jdoe', 'password' => 'wrong-pw']);
        $this->assertTrue($this->test(['username' => 'jdoe', 'password' => 'right-pw'])['data']['user']['found']);

        $this->assertTrue($limiter->attemptAccount('guid-jdoe'));
        $this->assertTrue($limiter->attemptAccount('guid-jdoe'));
    }

    /**
     * regression (review of the AD campaign): whether ldap/sync, on which
     * offboarding depends, still ran was known to /metrics and bin/diagnose
     * only; the LDAP diagnostic of the API says it too.
     */
    public function testRegressionTheDiagnosticSaysWhenLdapSyncLastSucceeded(): void
    {
        $this->directory();
        \Yii::$app->db->createCommand()->delete(LdapSyncStatus::TABLE)->execute();
        $this->assertSame(
            ['last_run_at' => null, 'last_exit_code' => null, 'last_success_at' => null, 'level' => 'warn', 'text' => LdapSyncStatus::NEVER_SUCCEEDED],
            $this->test([])['data']['sync'],
        );

        $now = time();
        (new LdapSyncStatus(\Yii::$app->db))->record(0, $now - 3600);
        (new LdapSyncStatus(\Yii::$app->db))->record(1, $now - 60);
        $sync = $this->test([])['data']['sync'];
        $this->assertSame([$now - 60, 1, $now - 3600, 'warn'], [$sync['last_run_at'], $sync['last_exit_code'], $sync['last_success_at'], $sync['level']]);
        $this->assertSame(LdapSyncStatus::assess(['last_run_at' => $now - 60, 'last_exit_code' => 1, 'last_success_at' => $now - 3600], time())['text'], $sync['text']);
    }

    public function testWithoutLdapTheDiagnosticHasNoSync(): void
    {
        $this->directory();
        \Yii::$app->params['ldap'] = ['enabled' => false];
        $this->swapComponent('ldapService', new LdapService());
        $this->assertNull($this->test([])['data']['sync']);
    }

    public function testTheAuditSaysABindThatGotNoVerdict(): void
    {
        $client = $this->directory();
        $client->refuseBind('jdoe', sprintf(PhpLdapClient::USER_BIND_NO_VERDICT, "Can't contact LDAP server"));
        $since = $this->lastAuditId();

        $this->test(['username' => 'jdoe', 'password' => 'right-pw']);

        $this->assertSame(LdapService::USER_BIND_NO_VERDICT, $this->auditSince($since)['user_bind'] ?? 'missing');
    }

    public function testALookupWithoutPasswordSendsNoBindAndSaysSo(): void
    {
        $this->directory();
        $since = $this->lastAuditId();

        $this->test(['username' => 'ghost']);

        $audit = $this->auditSince($since);
        $this->assertIsArray($audit);
        $this->assertArrayHasKey('user_bind', $audit);
        $this->assertNull($audit['user_bind']);
        $this->assertSame(LdapService::USER_NOT_FOUND, $audit['error'] ?? null);
        $this->assertFalse($audit['user_found']);
    }

    public function testRegressionAFoundUserNamesTheRolesEverySignedInUserHolds(): void
    {
        $this->directory();
        $auth = \Yii::$app->authManager;
        $this->assertInstanceOf(\yii\rbac\BaseManager::class, $auth);
        $kept = $auth->getDefaultRoles();
        $auth->setDefaultRoles(['viewer']);
        try {
            $answer = $this->test(['username' => 'jdoe']);
        } finally {
            $auth->setDefaultRoles($kept);
        }

        $this->assertTrue($answer['data']['user']['found']);
        $this->assertSame([], $answer['data']['user']['mapped_roles']);
        $this->assertSame(['viewer'], $answer['data']['user']['default_roles']);
    }

    /**
     * LdapService::getLastUserBind() for each way authenticate() ends.
     */
    public function testTheLastUserBindOfEachAuthenticate(): void
    {
        $client = $this->directory();
        /** @var LdapService $service */
        $service = \Yii::$app->get('ldapService');

        $this->assertNull($service->getLastUserBind(), 'none sent yet');
        $service->authenticate('jdoe', 'right-pw');
        $this->assertSame(LdapService::USER_BIND_ACCEPTED, $service->getLastUserBind());
        $service->authenticate('jdoe', 'wrong-pw');
        $this->assertSame(LdapService::USER_BIND_REFUSED, $service->getLastUserBind());
        $service->authenticate('ghost', 'any-pw');
        $this->assertNull($service->getLastUserBind(), 'no entry, no bind');
        $client->refuseBind('jdoe', PhpLdapClient::NUL_BYTE_REFUSED);
        $service->authenticate('jdoe', 'right-pw');
        $this->assertNull($service->getLastUserBind(), 'the client refused to send it');
    }
}
