<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\services\TotpRateLimiter;
use app\services\TotpService;
use app\tests\unit\services\FakeRedisConnection;
use app\tests\unit\services\TestableTotpService;
use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for TotpService: secret generation, encryption, code verification,
 * recovery codes, and rate limiting.
 */
class TotpServiceTest extends TestCase
{
    private TestableTotpService $service;

    protected function setUp(): void
    {
        $this->service = new TestableTotpService();
        $this->service->rateLimiter = new TotpRateLimiter();
    }

    // ── Secret generation ────────────────────────────────────────────────────

    public function testGenerateSecretReturnsBase32String(): void
    {
        $secret = $this->service->generateSecret();
        $this->assertNotEmpty($secret);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+=*$/', $secret);
    }

    public function testGenerateSecretIsUnique(): void
    {
        $secrets = [];
        for ($i = 0; $i < 10; $i++) {
            $secrets[] = $this->service->generateSecret();
        }
        $this->assertCount(10, array_unique($secrets));
    }

    // ── Provisioning URI ─────────────────────────────────────────────────────

    public function testBuildProvisioningUriContainsSecret(): void
    {
        $secret = $this->service->generateSecret();
        $user   = $this->createUserStub('testuser', 'test@example.com');

        $uri = $this->service->buildProvisioningUri($secret, $user);

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('secret=' . $secret, $uri);
        $this->assertStringContainsString('test%40example.com', $uri);
    }

    // ── QR code generation ───────────────────────────────────────────────────

    public function testGenerateQrDataUriReturnsSvgDataUri(): void
    {
        $secret = $this->service->generateSecret();
        $user   = $this->createUserStub('testuser', 'test@example.com');
        $uri    = $this->service->buildProvisioningUri($secret, $user);

        $dataUri = $this->service->generateQrDataUri($uri);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $dataUri);
    }

    // ── Code verification ────────────────────────────────────────────────────

    public function testMatchedStepIsTheStepOfTheCurrentCode(): void
    {
        $secret = $this->service->generateSecret();
        $this->service->now = 1700000015;
        $code = TOTP::createFromSecret($secret)->at(1700000015);

        $this->assertSame(intdiv(1700000015, 30), $this->service->matchedStep($secret, $code));
    }

    public function testMatchedStepTakesTheRealClockByDefault(): void
    {
        $service = new TotpService();
        $secret = $service->generateSecret();
        $before = intdiv(time(), 30);
        $step = $service->matchedStep($secret, TOTP::createFromSecret($secret)->now());

        $this->assertNotNull($step);
        $this->assertGreaterThanOrEqual($before, $step);
        $this->assertLessThanOrEqual($before + 1, $step);
    }

    public function testMatchedStepRejectsInvalidCode(): void
    {
        $secret = $this->service->generateSecret();
        $this->service->now = 1700000015;
        $wrong = TOTP::createFromSecret($secret)->at(1700000015) === '000000' ? '111111' : '000000';
        $this->assertNull($this->service->matchedStep($secret, $wrong));
    }

    public function testMatchedStepRejectsNonNumeric(): void
    {
        $secret = $this->service->generateSecret();
        $this->assertNull($this->service->matchedStep($secret, 'abcdef'));
    }

    public function testMatchedStepRejectsWrongLength(): void
    {
        $secret = $this->service->generateSecret();
        $this->assertNull($this->service->matchedStep($secret, '12345'));
        $this->assertNull($this->service->matchedStep($secret, '1234567'));
    }

    public function testMatchedStepRejectsAnEmptySecret(): void
    {
        $this->assertNull($this->service->matchedStep('', '123456'));
    }

    /**
     * The tolerance is otphp's leeway in seconds: in the first second of a
     * step the code of the step before still counts, later it does not.
     */
    public function testTheCodeOfTheStepBeforeCountsOnlyWithinTheTolerance(): void
    {
        $secret = $this->service->generateSecret();
        $boundary = 1700000010; // a multiple of 30
        $previous = TOTP::createFromSecret($secret)->at($boundary - 1);

        $this->service->now = $boundary;
        $this->assertSame(intdiv($boundary, 30) - 1, $this->service->matchedStep($secret, $previous));
        $this->service->now = $boundary + 2;
        $this->assertNull($this->service->matchedStep($secret, $previous));
    }

    public function testTheCodeOfTheNextStepCountsInTheLastSecondOfAStep(): void
    {
        $secret = $this->service->generateSecret();
        $boundary = 1700000010;
        $next = TOTP::createFromSecret($secret)->at($boundary);

        $this->service->now = $boundary - 1;
        $this->assertSame(intdiv($boundary, 30), $this->service->matchedStep($secret, $next));
        $this->service->now = $boundary - 2;
        $this->assertNull($this->service->matchedStep($secret, $next));
    }

    public function testAWindowOfZeroTakesOnlyTheCurrentStep(): void
    {
        $secret = $this->service->generateSecret();
        $boundary = 1700000010;
        $this->service->window = 0;
        $this->service->now = $boundary;

        $this->assertNull($this->service->matchedStep($secret, TOTP::createFromSecret($secret)->at($boundary - 1)));
        $this->assertSame(intdiv($boundary, 30), $this->service->matchedStep($secret, TOTP::createFromSecret($secret)->at($boundary)));
    }

    /**
     * A window of a period or more would reach steps otphp refuses: it is
     * held to the period less one second, one step each way.
     */
    public function testAWindowBeyondThePeriodReachesOneStepEachWay(): void
    {
        $secret = $this->service->generateSecret();
        $totp = TOTP::createFromSecret($secret);
        $this->service->window = 120;
        $this->service->now = 1700000025; // 15 s into its step
        $step = intdiv(1700000025, 30);

        $this->assertSame($step - 1, $this->service->matchedStep($secret, $totp->at(1700000025 - 29)));
        $this->assertSame($step + 1, $this->service->matchedStep($secret, $totp->at(1700000025 + 29)));
        $this->assertNull($this->service->matchedStep($secret, $totp->at(1700000025 - 60)));
    }

    public function testNoStepBeforeTheEpochIsChecked(): void
    {
        $secret = $this->service->generateSecret();
        $this->service->now = 0;

        $this->assertSame(0, $this->service->matchedStep($secret, TOTP::createFromSecret($secret)->at(0)));
    }

    // ── Encryption / Decryption ──────────────────────────────────────────────

    public function testEncryptDecryptRoundtrip(): void
    {
        $secret    = $this->service->generateSecret();
        $encrypted = $this->service->encryptSecret($secret);

        $this->assertNotEquals($secret, $encrypted);

        $decrypted = $this->service->decryptSecret($encrypted);
        $this->assertSame($secret, $decrypted);
    }

    public function testEncryptedOutputIsDifferentEachTime(): void
    {
        $secret = $this->service->generateSecret();
        $enc1   = $this->service->encryptSecret($secret);
        $enc2   = $this->service->encryptSecret($secret);

        // Different IV each time
        $this->assertNotEquals($enc1, $enc2);

        // But both decrypt to the same value
        $this->assertSame($secret, $this->service->decryptSecret($enc1));
        $this->assertSame($secret, $this->service->decryptSecret($enc2));
    }

    public function testDecryptFailsWithGarbage(): void
    {
        $this->expectException(\yii\base\Exception::class);
        $this->service->decryptSecret('not-valid-base64-ciphertext!!!');
    }

    public function testDecryptFailsWithTruncatedData(): void
    {
        $this->expectException(\yii\base\Exception::class);
        $this->service->decryptSecret(base64_encode('short'));
    }

    // ── Recovery codes ───────────────────────────────────────────────────────

    public function testGenerateRecoveryCodesProducesCorrectCount(): void
    {
        $result = $this->service->generateRecoveryCodes();

        $this->assertArrayHasKey('raw', $result);
        $this->assertArrayHasKey('hashed', $result);
        $this->assertCount(10, $result['raw']);
        $this->assertCount(10, $result['hashed']);
    }

    public function testRecoveryCodeFormat(): void
    {
        $result = $this->service->generateRecoveryCodes();
        foreach ($result['raw'] as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        }
    }

    public function testRecoveryCodesAreUnique(): void
    {
        $result = $this->service->generateRecoveryCodes();
        $this->assertCount(10, array_unique($result['raw']));
    }

    public function testVerifyRecoveryCodeMatchesCorrectCode(): void
    {
        $result = $this->service->generateRecoveryCodes();
        $index  = $this->service->verifyRecoveryCode($result['raw'][3], $result['hashed']);
        $this->assertSame(3, $index);
    }

    public function testVerifyRecoveryCodeRejectsInvalidCode(): void
    {
        $result = $this->service->generateRecoveryCodes();
        $index  = $this->service->verifyRecoveryCode('XXXX-YYYY', $result['hashed']);
        $this->assertSame(-1, $index);
    }

    public function testVerifyRecoveryCodeNormalizesInput(): void
    {
        $result = $this->service->generateRecoveryCodes();
        // Should work without dash and in lowercase
        $code        = $result['raw'][0];
        $noDash      = str_replace('-', '', $code);
        $lowerNoDash = strtolower($noDash);

        $this->assertGreaterThanOrEqual(0, $this->service->verifyRecoveryCode($noDash, $result['hashed']));
        $this->assertGreaterThanOrEqual(0, $this->service->verifyRecoveryCode($lowerNoDash, $result['hashed']));
    }

    public function testVerifyRecoveryCodeWithWhitespace(): void
    {
        $result = $this->service->generateRecoveryCodes();
        $code   = '  ' . $result['raw'][0] . '  ';
        $this->assertGreaterThanOrEqual(0, $this->service->verifyRecoveryCode($code, $result['hashed']));
    }

    // ── Recovery code hashing ────────────────────────────────────────────────

    public function testHashedCodesAreBcrypt(): void
    {
        $result = $this->service->generateRecoveryCodes();
        foreach ($result['hashed'] as $hash) {
            $this->assertStringStartsWith('$2y$', $hash);
        }
    }

    // ── Rate limiting ────────────────────────────────────────────────────────

    public function testIsLockedOutReturnsFalseInitially(): void
    {
        $this->assertFalse($this->service->rateLimiter->isLockedOut(99999));
    }

    public function testRecordFailedAttemptDecrementsRemaining(): void
    {
        $userId = 88888;
        $remaining = $this->service->rateLimiter->recordFailedAttempt($userId);
        $this->assertSame(4, $remaining);

        // Clean up
        $this->service->rateLimiter->clearRateLimit($userId);
    }

    public function testLockoutAfterMaxAttempts(): void
    {
        $userId = 77777;
        for ($i = 0; $i < 5; $i++) {
            $this->service->rateLimiter->recordFailedAttempt($userId);
        }
        $this->assertTrue($this->service->rateLimiter->isLockedOut($userId));

        // Clean up
        $this->service->rateLimiter->clearRateLimit($userId);
    }

    public function testClearRateLimitResetsLockout(): void
    {
        $userId = 66666;
        for ($i = 0; $i < 5; $i++) {
            $this->service->rateLimiter->recordFailedAttempt($userId);
        }
        $this->assertTrue($this->service->rateLimiter->isLockedOut($userId));

        $this->service->rateLimiter->clearRateLimit($userId);
        $this->assertFalse($this->service->rateLimiter->isLockedOut($userId));
    }

    // ── Regression: nested array rateLimiter config from config/web.php ──────

    /**
     * Regression for `/profile/security` TypeError: Yii2 Component::__set was
     * assigning the nested `['class' => TotpRateLimiter::class]` array straight
     * to a typed `public TotpRateLimiter $rateLimiter` property. The fix moves
     * the property behind a setter that resolves the config via the DI
     * container. This test constructs TotpService with the *exact* shape used
     * in config/web.php and asserts the resulting property is a real instance.
     */
    public function testRateLimiterNestedArrayConfigIsResolvedToInstance(): void
    {
        /** @var TotpService $service */
        $service = \Yii::createObject([
            'class' => TotpService::class,
            'rateLimiter' => [
                'class' => TotpRateLimiter::class,
            ],
        ]);

        $this->assertInstanceOf(TotpRateLimiter::class, $service->rateLimiter);
        // And it must be fully usable — no half-configured stub.
        $this->assertFalse($service->rateLimiter->isLockedOut(987654));
    }

    public function testRateLimiterDefaultsToRealInstanceWhenNotConfigured(): void
    {
        $service = new TotpService();
        $this->assertInstanceOf(TotpRateLimiter::class, $service->rateLimiter);
    }

    public function testRateLimiterAcceptsDirectInstanceAssignment(): void
    {
        $service = new TotpService();
        $limiter = new TotpRateLimiter();
        $service->rateLimiter = $limiter;
        $this->assertSame($limiter, $service->rateLimiter);
    }

    // ── Custom recovery code count ───────────────────────────────────────────

    public function testCustomRecoveryCodeCount(): void
    {
        $service = new TestableTotpService();
        $service->recoveryCodeCount = 5;
        $result = $service->generateRecoveryCodes();
        $this->assertCount(5, $result['raw']);
        $this->assertCount(5, $result['hashed']);
    }

    // ── Rate limiting: additional branch coverage ───────────────────────────

    public function testIsLockedOutReturnsFalseWhenCacheReturnsFalse(): void
    {
        // Fresh user ID with no cache entry — cache->get returns false
        $limiter = new TotpRateLimiter();
        $this->assertFalse($limiter->isLockedOut(11111));
    }

    public function testIsLockedOutReturnsFalseWhenCacheReturnsNonArray(): void
    {
        // Manually set a non-array value in the cache to test the is_array guard
        /** @var \yii\caching\CacheInterface $cache */
        $cache = \Yii::$app->cache;
        $key = 'totp_rate_limit_22222';
        $cache->set($key, 'not-an-array', 300);

        $limiter = new TotpRateLimiter();
        $this->assertFalse($limiter->isLockedOut(22222));

        $cache->delete($key);
    }

    public function testIsLockedOutReturnsFalseWhenAttemptsAreBelowMax(): void
    {
        $limiter = new TotpRateLimiter();
        $userId = 33333;

        // Record 4 attempts (below max of 5)
        for ($i = 0; $i < 4; $i++) {
            $limiter->recordFailedAttempt($userId);
        }

        $this->assertFalse($limiter->isLockedOut($userId));
        $limiter->clearRateLimit($userId);
    }

    public function testRecordFailedAttemptWhenCacheReturnsNonArray(): void
    {
        // Set a non-array value in cache to test the is_array($raw) false branch
        /** @var \yii\caching\CacheInterface $cache */
        $cache = \Yii::$app->cache;
        $userId = 44444;
        $key = 'totp_rate_limit_' . $userId;
        $cache->set($key, 'corrupt-data', 300);

        $limiter = new TotpRateLimiter();
        $remaining = $limiter->recordFailedAttempt($userId);

        // Should treat as fresh: attempts = 0 + 1 = 1, remaining = 5 - 1 = 4
        $this->assertSame(4, $remaining);

        $limiter->clearRateLimit($userId);
    }

    public function testRecordFailedAttemptWhenCacheReturnsFalse(): void
    {
        // Fresh user ID — cache returns false (no existing key)
        $limiter = new TotpRateLimiter();
        $userId = 55555;

        $remaining = $limiter->recordFailedAttempt($userId);
        $this->assertSame(4, $remaining);

        $limiter->clearRateLimit($userId);
    }

    public function testRecordFailedAttemptReturnsZeroWhenMaxReached(): void
    {
        $limiter = new TotpRateLimiter();
        $userId = 60606;
        $remaining = 0;

        for ($i = 0; $i < 5; $i++) {
            $remaining = $limiter->recordFailedAttempt($userId);
        }

        $this->assertSame(0, $remaining);
        $limiter->clearRateLimit($userId);
    }

    public function testRecordFailedAttemptReturnsZeroWhenOverMax(): void
    {
        $limiter = new TotpRateLimiter();
        $userId = 70707;

        for ($i = 0; $i < 6; $i++) {
            $limiter->recordFailedAttempt($userId);
        }

        // 6 attempts > maxAttempts (5), so remaining = max(0, 5 - 6) = 0
        $remaining = $limiter->recordFailedAttempt($userId);
        $this->assertSame(0, $remaining);

        $limiter->clearRateLimit($userId);
    }

    public function testClearRateLimitAfterPartialAttempts(): void
    {
        $limiter = new TotpRateLimiter();
        $userId = 80808;

        $limiter->recordFailedAttempt($userId);
        $limiter->recordFailedAttempt($userId);

        $limiter->clearRateLimit($userId);

        // After clearing, the next attempt should start fresh
        $remaining = $limiter->recordFailedAttempt($userId);
        $this->assertSame(4, $remaining);

        $limiter->clearRateLimit($userId);
    }

    public function testIsLockedOutReturnsFalseWhenDataMissesAttemptsKey(): void
    {
        /** @var \yii\caching\CacheInterface $cache */
        $cache = \Yii::$app->cache;
        $userId = 90909;
        $key = 'totp_rate_limit_' . $userId;
        // Store an array — the current implementation treats anything
        // non-int as 0, so the user is not locked out.
        $cache->set($key, ['other_key' => 'value'], 300);

        $limiter = new TotpRateLimiter();
        $this->assertFalse($limiter->isLockedOut($userId));

        $cache->delete($key);
    }

    // ── Atomic Redis branch (INCR/EXPIRE/GET/DEL) ────────────────────────────

    public function testRedisBranchUsesAtomicIncrementAndExpire(): void
    {
        $limiter = $this->makeRedisLimiter();

        $remaining = $limiter->recordFailedAttempt(12345);
        $this->assertSame(4, $remaining);

        /** @var array<int, array{0: string, 1: array<int, mixed>}> $commands */
        $commands = $limiter->getCommands();
        $this->assertSame('INCR', $commands[0][0]);
        $this->assertSame('totp_rate_limit_12345', $commands[0][1][0]);
        $this->assertSame('EXPIRE', $commands[1][0]);
        $this->assertSame('totp_rate_limit_12345', $commands[1][1][0]);
        $this->assertSame(300, $commands[1][1][1]);
    }

    public function testRedisBranchLocksOutAfterFiveAttempts(): void
    {
        $limiter = $this->makeRedisLimiter();

        for ($i = 0; $i < 5; $i++) {
            $limiter->recordFailedAttempt(23456);
        }

        $this->assertTrue($limiter->isLockedOut(23456));
    }

    public function testRedisBranchReportsNotLockedOutWhenCounterMissing(): void
    {
        $limiter = $this->makeRedisLimiter();

        // GET on a non-existent key returns null in yii\redis\Connection
        $this->assertFalse($limiter->isLockedOut(34567));
    }

    public function testRedisBranchClearsViaDel(): void
    {
        $limiter = $this->makeRedisLimiter();

        $limiter->recordFailedAttempt(45678);
        $limiter->clearRateLimit(45678);

        $this->assertFalse($limiter->isLockedOut(45678));

        $commands = $limiter->getCommands();
        $lastCommand = end($commands);
        $this->assertNotFalse($lastCommand);
        $this->assertSame('GET', $lastCommand[0]); // last is from isLockedOut check
        // The DEL call happened before the GET.
        $commandNames = array_column($commands, 0);
        $this->assertContains('DEL', $commandNames);
    }

    private function makeRedisLimiter(): TotpRateLimiter
    {
        $connection = new FakeRedisConnection();
        return new class ($connection) extends TotpRateLimiter {
            public function __construct(private FakeRedisConnection $connection)
            {
                parent::__construct();
            }

            protected function getRedisConnection(): \yii\redis\Connection
            {
                return $this->connection;
            }

            /**
             * @return array<int, array{0: string, 1: array<int, mixed>}>
             */
            public function getCommands(): array
            {
                return $this->connection->commands;
            }
        };
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function createUserStub(string $username = 'test', string $email = 'test@example.com'): \app\models\User
    {
        $user = new class extends \app\models\User {
            private array $_data = [];

            public function init(): void
            {
            }

            public static function getTableSchema(): ?\yii\db\TableSchema
            {
                return null;
            }

            public function __set($name, $value)
            {
                $this->_data[$name] = $value;
            }

            public function __get($name)
            {
                return $this->_data[$name] ?? null;
            }

            public function __isset($name)
            {
                return isset($this->_data[$name]);
            }
        };

        $user->username = $username;
        $user->email    = $email;
        return $user;
    }
}
