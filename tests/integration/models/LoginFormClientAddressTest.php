<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\components\TrustedProxies;
use app\models\AuditLog;
use app\models\LoginForm;
use app\models\User;
use app\services\LoginRateLimiter;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * regression (AD campaign N3): behind a reverse proxy, a NAT or Docker's
 * userland proxy every client had the proxy's address, so the wrong
 * passwords of anyone used up the per-IP limit (LOGIN_MAX_FAILURES_PER_IP)
 * of every sign-in, the local break-glass superadmin's too. With the proxy
 * in TRUSTED_PROXIES the throttle counts each client's own address, and a
 * client that is no trusted proxy cannot name another address to escape it.
 */
final class LoginFormClientAddressTest extends DbTestCase
{
    use RestoresComponents;

    /** A test value, not a secret. */
    private const PASSWORD = 'break-glass-pass-4711';

    private const PROXY = '172.18.0.1';

    /** @var array<string, mixed> */
    private array $server = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 0, 'maxFailuresPerIp' => 3]));
        $this->swapComponent('request', new \yii\web\Request([
            'enableCsrfValidation' => false,
            'cookieValidationKey' => 'test-key',
            'trustedHosts' => TrustedProxies::trustedHosts(self::PROXY),
        ]));
        \Yii::$app->cache->flush();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $this->restoreComponents();
        parent::tearDown();
    }

    /**
     * A sign-in from $peer that says it is for $forwardedFor (null: no
     * header), on a request of its own, as each HTTP request is.
     */
    private function signIn(string $username, string $password, string $peer, ?string $forwardedFor): bool
    {
        $_SERVER['REMOTE_ADDR'] = $peer;
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        if ($forwardedFor !== null) {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwardedFor;
        }
        $this->swapComponent('request', new \yii\web\Request([
            'enableCsrfValidation' => false,
            'cookieValidationKey' => 'test-key',
            'trustedHosts' => TrustedProxies::trustedHosts(self::PROXY),
        ]));
        $form = new LoginForm();
        $form->username = $username;
        $form->password = $password;
        return $form->validate();
    }

    private function breakGlass(): User
    {
        $user = new User();
        $user->username = 'break-glass-' . uniqid();
        $user->email = $user->username . '@example.test';
        $user->setPassword(self::PASSWORD);
        $user->status = User::STATUS_ACTIVE;
        $user->is_superadmin = true;
        $user->save(false);
        return $user;
    }

    public function testRegressionTheWrongPasswordsOfOneClientDoNotThrottleTheSuperadminBehindTheSameProxy(): void
    {
        $admin = $this->breakGlass();
        for ($i = 1; $i <= 3; $i++) {
            $this->assertFalse($this->signIn('nobody-' . $i, 'wrong', self::PROXY, '198.51.100.7'));
        }
        $since = (int)AuditLog::find()->max('id');
        $this->assertFalse($this->signIn('nobody-4', 'wrong', self::PROXY, '198.51.100.7'));
        $this->assertTrue(
            AuditLog::find()->where(['action' => AuditLog::ACTION_USER_LOGIN_THROTTLED])->andWhere(['>', 'id', $since])->exists(),
            'The client that guessed is throttled.',
        );

        $this->assertTrue($this->signIn((string)$admin->username, self::PASSWORD, self::PROXY, '203.0.113.9'), 'Another client behind the proxy signs in.');
    }

    public function testAClientThatIsNoTrustedProxyCannotEscapeItsLimitWithAHeader(): void
    {
        $admin = $this->breakGlass();
        for ($i = 1; $i <= 3; $i++) {
            $this->assertFalse($this->signIn('nobody-' . $i, 'wrong', '198.51.100.50', '192.0.2.' . $i));
        }

        $this->assertFalse(
            $this->signIn((string)$admin->username, self::PASSWORD, '198.51.100.50', '192.0.2.99'),
            'The address it connects from is throttled, whatever its X-Forwarded-For says.',
        );
    }

    /**
     * regression (review of the AD campaign): the throttle counted every
     * attempt of a username, whatever its address, and every attempt started
     * the window again, so whoever knew the name of the only superadmin of
     * an installation without LDAP kept it refused, the right password too,
     * with one wrong password per window. The name of a local account counts
     * per client address now; the guessing address stays throttled.
     */
    public function testRegressionWrongPasswordsOfALocalAccountFromOneAddressDoNotLockItOutForOthers(): void
    {
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 3, 'maxFailuresPerIp' => 0]));
        $admin = $this->breakGlass();
        $name = (string)$admin->username;
        for ($i = 1; $i <= 4; $i++) {
            $this->assertFalse($this->signIn($name, 'wrong-' . $i, '198.51.100.7', null));
        }
        $since = (int)AuditLog::find()->max('id');

        $this->assertFalse($this->signIn($name, self::PASSWORD, '198.51.100.7', null), 'The guessing address stays throttled, the right password too.');
        $this->assertTrue(
            AuditLog::find()->where(['action' => AuditLog::ACTION_USER_LOGIN_THROTTLED, 'object_id' => $admin->id])->andWhere(['>', 'id', $since])->exists(),
        );
        $this->assertTrue($this->signIn($name, self::PASSWORD, '203.0.113.9', null), 'The superadmin signs in from their own address.');
        $this->assertTrue($this->signIn(strtoupper($name), self::PASSWORD, '203.0.113.9', null), 'Under any case of the name.');
    }

    /**
     * A name that is no local account (here: none at all) keeps one counter
     * for every address, which protects the lockout of a directory account.
     */
    public function testANameThatIsNoLocalAccountCountsForEveryAddress(): void
    {
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 2, 'maxFailuresPerIp' => 0]));
        $this->assertFalse($this->signIn('nobody-anywhere', 'wrong', '198.51.100.7', null));
        $this->assertFalse($this->signIn('nobody-anywhere', 'wrong', '198.51.100.8', null));
        $since = (int)AuditLog::find()->max('id');

        $this->assertFalse($this->signIn('nobody-anywhere', 'wrong', '203.0.113.9', null));
        $this->assertTrue(
            AuditLog::find()->where(['action' => AuditLog::ACTION_USER_LOGIN_THROTTLED])->andWhere(['>', 'id', $since])->exists(),
            'The third address is throttled by the attempts of the other two.',
        );
    }
}
