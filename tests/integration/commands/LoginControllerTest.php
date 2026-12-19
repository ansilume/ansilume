<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\LoginController;
use app\models\AuditLog;
use app\models\User;
use app\services\LoginRateLimiter;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\unit\services\FakeRedisConnection;
use yii\console\ExitCode;
use yii\redis\Connection;

/**
 * regression (AD campaign N3): nothing but waiting, or a command in Redis,
 * cleared a throttle of the sign-in, while whoever knows a username can keep
 * it throttled and, behind a proxy that is not trusted, anyone the sign-ins
 * of every user. login/unthrottle clears the counters of a username (as
 * typed, of its account and of its directory account), of an address or
 * all of them, and audits it.
 */
final class LoginControllerTest extends DbTestCase
{
    use RestoresComponents;

    private const PASSWORD = 'directory-pass-4711';

    private FakeRedisConnection $redis;

    private LoginRateLimiter $limiter;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        $this->redis = new FakeRedisConnection();
        $this->limiter = new class (['maxFailuresPerUsername' => 1, 'maxFailuresPerIp' => 1]) extends LoginRateLimiter {
            public ?FakeRedisConnection $fake = null;

            protected function getRedisConnection(): ?Connection
            {
                return $this->fake;
            }
        };
        $this->limiter->fake = $this->redis;
        $this->swapComponent('loginRateLimiter', $this->limiter);
        $this->withDirectory(false);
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

    private function withDirectory(bool $enabled): FakeLdapClient
    {
        $config = ['enabled' => $enabled, 'host' => 'fake', 'baseDn' => 'dc=test', 'attrUsername' => 'uid', 'attrUid' => 'entryUUID'];
        \Yii::$app->params['ldap'] = $config;
        $directory = new FakeLdapClient(LdapConfig::fromArray($config));
        $service = new LdapService();
        $service->client = $directory;
        $this->swapComponent('ldapService', $service);
        return $directory;
    }

    /**
     * @return LoginController&object{captured: string, errors: string}
     */
    private function controller(): LoginController
    {
        return new class ('login', \Yii::$app) extends LoginController {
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
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAudit(int $since): array
    {
        $entry = AuditLog::find()->where(['action' => AuditLog::ACTION_USER_LOGIN_UNTHROTTLED])->andWhere(['>', 'id', $since])->orderBy(['id' => SORT_DESC])->one();
        $this->assertInstanceOf(AuditLog::class, $entry, 'No user.login.unthrottled entry.');
        return [
            'object_type' => $entry->object_type,
            'object_id' => $entry->object_id !== null ? (int)$entry->object_id : null,
            'user_id' => $entry->user_id,
            'metadata' => json_decode((string)$entry->metadata, true),
        ];
    }

    private function since(): int
    {
        return (int)AuditLog::find()->max('id');
    }

    private function ldapAccount(string $username, string $uid): User
    {
        $user = new User();
        $user->username = $username;
        $user->email = $username . '@example.test';
        $user->setPassword(self::PASSWORD);
        $user->status = User::STATUS_ACTIVE;
        $user->auth_source = User::AUTH_SOURCE_LDAP;
        $user->ldap_uid = $uid;
        $user->ldap_dn = 'uid=' . $username . ',dc=test';
        $user->save(false);
        return $user;
    }

    public function testExactlyOneTargetIsNamed(): void
    {
        $none = $this->controller();
        $this->assertSame(ExitCode::USAGE, $none->actionUnthrottle());
        $this->assertSame(LoginController::UNTHROTTLE_USAGE . "\n", $none->errors);

        $two = $this->controller();
        $two->ip = '192.0.2.7';
        $this->assertSame(ExitCode::USAGE, $two->actionUnthrottle('jdoe'));

        $three = $this->controller();
        $three->ip = '192.0.2.7';
        $three->all = true;
        $this->assertSame(ExitCode::USAGE, $three->actionUnthrottle());
        $this->assertSame([], $this->redis->commands, 'Nothing is cleared.');
        $this->assertSame(['ip', 'all'], array_slice($three->options('unthrottle'), -2));
        $this->assertNotContains('ip', $three->options('help'));
    }

    public function testAUsernameItsAccountAndItsDirectoryAccountAreCleared(): void
    {
        $user = $this->ldapAccount('unthrottle-jdoe-' . uniqid(), 'uuid-unthrottle-1');
        $this->limiter->attempt((string)$user->username, null);
        $this->limiter->attemptAccount('uuid-unthrottle-1');
        $this->assertFalse($this->limiter->attempt((string)$user->username, null));
        $since = $this->since();
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionUnthrottle(' ' . strtoupper((string)$user->username) . ' '));

        $this->assertSame(
            sprintf(LoginController::USERNAME_LINE, strtoupper((string)$user->username), LoginController::CLEARED) . "\n"
            . sprintf(LoginController::ACCOUNT_LINE, 'uuid-unthrottle-1', LoginController::CLEARED) . "\n"
            . sprintf(LoginController::ACCOUNT_LINE, (string)$user->ldap_dn, LoginController::NO_COUNTER) . "\n"
            . LoginController::OTHER_NAMES . "\n",
            $ctrl->captured,
            'The typed name and the account name are one counter.',
        );
        $this->assertTrue($this->limiter->attempt((string)$user->username, null));
        $this->assertTrue($this->limiter->attemptAccount('uuid-unthrottle-1'));
        $this->assertSame(
            ['object_type' => 'user', 'object_id' => (int)$user->id, 'user_id' => null, 'metadata' => ['username' => strtoupper((string)$user->username), 'cleared' => 2]],
            $this->lastAudit($since),
        );
    }

    public function testTheDirectoryAccountOfAUserWithoutAnAccountIsFoundInTheDirectory(): void
    {
        $directory = $this->withDirectory(true);
        $directory->addUser('unthrottle-new', 'uid=unthrottle-new,dc=test', self::PASSWORD, ['uid' => 'unthrottle-new', 'entryUUID' => 'uuid-unthrottle-new']);
        $this->limiter->attemptAccount('uuid-unthrottle-new');
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionUnthrottle('unthrottle-new'));

        $this->assertStringContainsString(sprintf(LoginController::USERNAME_LINE, 'unthrottle-new', LoginController::NO_COUNTER), $ctrl->captured);
        $this->assertStringContainsString(sprintf(LoginController::ACCOUNT_LINE, 'uuid-unthrottle-new', LoginController::CLEARED), $ctrl->captured);
        $this->assertSame('', $ctrl->errors);
        $this->assertTrue($this->limiter->attemptAccount('uuid-unthrottle-new'));
    }

    public function testADirectoryThatCannotBeAskedIsNamedAndTheRestIsCleared(): void
    {
        $directory = $this->withDirectory(true);
        $directory->failServiceBind();
        $this->limiter->attempt('unthrottle-down', null);
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionUnthrottle('unthrottle-down'));

        $this->assertStringContainsString(sprintf(LoginController::USERNAME_LINE, 'unthrottle-down', LoginController::CLEARED), $ctrl->captured);
        $this->assertSame(sprintf(LoginController::DIRECTORY_NOT_ASKED, 'unthrottle-down', FakeLdapClient::SERVICE_BIND_FAILURE) . "\n", $ctrl->errors);
    }

    public function testAMissingDirectoryUserNamesNoProblem(): void
    {
        $this->withDirectory(true);
        $ctrl = $this->controller();

        $this->assertSame(ExitCode::OK, $ctrl->actionUnthrottle('unthrottle-nobody'));

        $this->assertSame('', $ctrl->errors);
        $this->assertStringContainsString(sprintf(LoginController::USERNAME_LINE, 'unthrottle-nobody', LoginController::NO_COUNTER), $ctrl->captured);
    }

    public function testAnAddressIsClearedInTheFormTheRequestGivesIt(): void
    {
        $this->limiter->attempt('anyone', '2001:db8::1');
        $this->assertFalse($this->limiter->attempt('anyone', '2001:db8::1'));
        $since = $this->since();
        $ctrl = $this->controller();
        $ctrl->ip = ' 2001:DB8:0:0::1 ';

        $this->assertSame(ExitCode::OK, $ctrl->actionUnthrottle());

        $this->assertSame(sprintf(LoginController::ADDRESS_LINE, '2001:db8::1', LoginController::CLEARED) . "\n", $ctrl->captured);
        $this->assertSame(['ip' => '2001:db8::1', 'cleared' => 1], $this->lastAudit($since)['metadata']);
        $this->assertTrue($this->limiter->attempt('someone', '2001:db8::1'));
    }

    public function testAnAddressThatIsNoneIsRefused(): void
    {
        $since = $this->since();
        $ctrl = $this->controller();
        $ctrl->ip = '192.0.2.300';

        $this->assertSame(ExitCode::DATAERR, $ctrl->actionUnthrottle());

        $this->assertSame(sprintf(LoginController::INVALID_IP, '192.0.2.300') . "\n", $ctrl->errors);
        $this->assertFalse(AuditLog::find()->where(['action' => AuditLog::ACTION_USER_LOGIN_UNTHROTTLED])->andWhere(['>', 'id', $since])->exists());
    }

    public function testAllCountersAreClearedInRedisOnly(): void
    {
        $this->limiter->attempt('jdoe', '192.0.2.7');
        $this->limiter->attemptAccount('uuid-1');
        $since = $this->since();
        $ctrl = $this->controller();
        $ctrl->all = true;

        $this->assertSame(ExitCode::OK, $ctrl->actionUnthrottle());

        $this->assertSame(sprintf(LoginController::ALL_CLEARED, 3) . "\n", $ctrl->captured);
        $this->assertSame(['all' => true, 'cleared' => 3], $this->lastAudit($since)['metadata']);

        $this->limiter->fake = null;
        $other = $this->controller();
        $other->all = true;
        $this->assertSame(ExitCode::CONFIG, $other->actionUnthrottle());
        $this->assertSame(LoginController::ALL_NEEDS_REDIS . "\n", $other->errors);
    }
}
