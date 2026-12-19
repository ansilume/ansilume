<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\services\LoginRateLimiter;
use PHPUnit\Framework\TestCase;
use yii\redis\Connection;

/**
 * regression (AD campaign ID-18): nothing throttled password sign-ins, so
 * one client locked an Active Directory account out within a second and
 * could guess passwords at about 1000 a minute. The limiter counts the
 * attempts of a username and the failures of an IP address, in Redis (with
 * INCR, before the check, so parallel requests cannot pass the limit
 * together) and in any other cache.
 */
final class LoginRateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        \Yii::$app->cache->flush();
    }

    private function limiter(?FakeRedisConnection $redis, int $perUsername, int $perIp): LoginRateLimiter
    {
        $limiter = new class (['maxFailuresPerUsername' => $perUsername, 'maxFailuresPerIp' => $perIp]) extends LoginRateLimiter {
            public ?FakeRedisConnection $fake = null;

            protected function getRedisConnection(): ?Connection
            {
                return $this->fake;
            }
        };
        $limiter->fake = $redis;
        return $limiter;
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function backends(): array
    {
        return ['Redis' => [true], 'another cache' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testAUsernameIsThrottledAfterItsAttemptsWhateverItsCaseAndBlanks(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 3, 0);

        $this->assertTrue($limiter->attempt('jdoe', '10.0.0.1'));
        $this->assertTrue($limiter->attempt('JDoe', '10.0.0.2'));
        $this->assertTrue($limiter->attempt(' jdoe ', '10.0.0.3'));
        $this->assertFalse($limiter->attempt('jdoe', '10.0.0.4'), 'The fourth attempt of the username in the window.');
        $this->assertTrue($limiter->attempt('vviewer', '10.0.0.4'), 'Another username is not throttled.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testASuccessStartsTheWindowOfItsUsernameAgain(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 2, 0);
        $this->assertTrue($limiter->attempt('jdoe', null));
        $this->assertTrue($limiter->attempt('jdoe', null));
        $limiter->succeeded('jdoe', null);

        $this->assertTrue($limiter->attempt('jdoe', null));
        $this->assertTrue($limiter->attempt('jdoe', null));
        $this->assertFalse($limiter->attempt('jdoe', null));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testAnAddressIsThrottledAfterItsFailuresOnly(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 0, 2);
        $this->assertTrue($limiter->attempt('user-a', '192.0.2.7'));
        $limiter->succeeded('user-a', '192.0.2.7');
        $this->assertTrue($limiter->attempt('user-b', '192.0.2.7'));
        $this->assertTrue($limiter->attempt('user-c', '192.0.2.7'));

        $this->assertFalse($limiter->attempt('user-d', '192.0.2.7'), 'Spraying one password over many usernames is throttled.');
        $this->assertTrue($limiter->attempt('user-d', '198.51.100.1'), 'Another address is not.');
    }

    public function testZeroTurnsALimitOff(): void
    {
        $redis = new FakeRedisConnection();
        $limiter = $this->limiter($redis, 0, 0);

        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($limiter->attempt('jdoe', '192.0.2.7'));
        }
        $this->assertSame([], $redis->commands, 'Nothing is counted.');
    }

    public function testEveryAttemptStartsTheWindowAgainAndASlotOfAnEndedWindowIsNoCounter(): void
    {
        $redis = new FakeRedisConnection();
        $limiter = $this->limiter($redis, 5, 5);
        $limiter->windowSeconds = 900;

        $limiter->attempt('jdoe', '192.0.2.7');
        $limiter->attempt('jdoe', '192.0.2.7');
        $expires = array_values(array_filter($redis->commands, static fn (array $c): bool => $c[0] === 'EXPIRE'));
        $this->assertCount(4, $expires, 'One EXPIRE per counter and attempt.');
        $this->assertSame(900, $expires[0][1][1]);

        $redis->executeCommand('DEL', [$expires[1][1][0]]);
        $limiter->succeeded('jdoe', '192.0.2.7');
        $this->assertNull($redis->executeCommand('GET', [$expires[1][1][0]]), 'No counter of -1 is left behind.');
    }

    /**
     * regression (AD campaign N1b): the window ran from the first attempt,
     * so one attempt, four just before the window ended and five right after
     * it reached the directory: ten bad passwords locked an account whose
     * lockout threshold was 10, with LOGIN_MAX_FAILURES=5 and a window as
     * long as AD's reset time. The window now slides from the last attempt,
     * as AD's lockout counter does.
     */
    public function testRegressionTheWindowSlidesFromTheLastAttempt(): void
    {
        $redis = new FakeRedisConnection();
        $limiter = $this->limiter($redis, 5, 0);
        $limiter->windowSeconds = 60;

        $this->assertTrue($limiter->attempt('jdoe', null));
        $redis->tick(56);
        for ($i = 2; $i <= 5; $i++) {
            $this->assertTrue($limiter->attempt('jdoe', null), "Attempt {$i}.");
        }
        $redis->tick(4);

        $this->assertFalse($limiter->attempt('jdoe', null), 'The window of the first attempt ended, the one of the last did not.');
        $redis->tick(60);
        $this->assertTrue($limiter->attempt('jdoe', null), 'A whole window after the last attempt the username may sign in again.');
    }

    /**
     * regression (AD campaign N1a): with a user filter that takes the
     * sAMAccountName and the user principal name, `jdoe` and
     * `jdoe@corp.example.com` had a budget each, and together locked the
     * directory account out. The account's counter is the same whatever
     * name was typed.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testRegressionEveryNameOfADirectoryAccountCountsAgainstOneLimit(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 3, 0);
        $guid = '7d6f3c1e-0b5a-4f7e-9a51-2b8f0c3d4e5f';

        foreach (['jdoe', 'jdoe', 'jdoe@corp.example.com'] as $typed) {
            $this->assertTrue($limiter->attempt($typed, null), $typed);
            $this->assertTrue($limiter->attemptAccount($guid), $typed);
        }
        $this->assertTrue($limiter->attempt('JDOE@corp.example.com', null), 'The username of the user principal name has slots left.');

        $this->assertFalse($limiter->attemptAccount(strtoupper(' ' . $guid)), 'The account has none, whatever its case and blanks.');
        $this->assertTrue($limiter->attemptAccount('another-guid'), 'Another account is not throttled.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testASuccessStartsTheWindowOfItsDirectoryAccountAgain(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 2, 0);
        $this->assertTrue($limiter->attemptAccount('guid-1'));
        $this->assertTrue($limiter->attemptAccount('guid-1'));
        $limiter->succeeded('jdoe@corp.example.com', null, 'guid-1');

        $this->assertTrue($limiter->attemptAccount('guid-1'));
        $this->assertTrue($limiter->attemptAccount('guid-1'));
        $this->assertFalse($limiter->attemptAccount('guid-1'));
    }

    public function testAnAccountIsNotCountedWithoutALimitOrAKey(): void
    {
        $redis = new FakeRedisConnection();
        $this->assertTrue($this->limiter($redis, 0, 5)->attemptAccount('guid-1'));
        $this->assertTrue($this->limiter($redis, 5, 5)->attemptAccount('  '));
        $this->limiter($redis, 5, 5)->succeeded('jdoe', null, ' ');
        $this->assertSame(
            [['DEL', [$redis->commands[0][1][0]]], ['DEL', [$redis->commands[1][1][0]]]],
            $redis->commands,
            'Only the counters of the username (of every address and of this one) are touched.',
        );
        $this->assertStringStartsWith($redis->commands[0][1][0] . '_', $redis->commands[1][1][0]);
    }

    /**
     * regression (AD campaign N3): nothing cleared a throttle but waiting or
     * a command in Redis; login/unthrottle clears counters with these.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testCountersAreClearedByUsernameAccountAndAddress(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 1, 1);
        $limiter->attempt('jdoe', '192.0.2.7');
        $limiter->attemptAccount('guid-1');
        $this->assertFalse($limiter->attempt('jdoe', '192.0.2.7'));
        $this->assertFalse($limiter->attemptAccount('guid-1'));

        $this->assertTrue($limiter->clearUsername(' JDoe '));
        $this->assertTrue($limiter->clearIp('192.0.2.7'));
        $this->assertTrue($limiter->clearAccount('GUID-1'));
        $this->assertFalse($limiter->clearUsername('jdoe'), 'There is no counter any more.');
        $this->assertFalse($limiter->clearIp('192.0.2.7'));
        $this->assertFalse($limiter->clearAccount('guid-1'));

        $this->assertTrue($limiter->attempt('jdoe', '192.0.2.7'));
        $this->assertTrue($limiter->attemptAccount('guid-1'));
    }

    public function testClearAllRemovesEveryCounterOfTheThrottleOnlyInRedis(): void
    {
        $redis = new FakeRedisConnection();
        $redis->executeCommand('SET', ['session_abc', 1]);
        $limiter = $this->limiter($redis, 1, 1);
        $limiter->attempt('jdoe', '192.0.2.7');
        $limiter->attempt('admin', '192.0.2.8');
        $limiter->attemptAccount('guid-1');

        $this->assertSame(5, $limiter->clearAll());
        $this->assertTrue($limiter->attempt('jdoe', '192.0.2.7'));
        $this->assertTrue($limiter->attemptAccount('guid-1'));
        $this->assertSame('1', $redis->executeCommand('GET', ['session_abc']), 'Other keys stay.');

        $this->assertNull($this->limiter(null, 1, 1)->clearAll(), 'Another cache cannot list its keys.');
    }

    public function testTheSettingsOfTheEnvironment(): void
    {
        putenv('LOGIN_TEST_SETTING');
        $this->assertSame(5, LoginRateLimiter::setting('LOGIN_TEST_SETTING', 5), 'Unset.');
        foreach (['' => 5, '0' => 0, ' 12 ' => 12, 'ten' => 5, '-3' => 5, '1.5' => 5] as $value => $expected) {
            putenv('LOGIN_TEST_SETTING=' . $value);
            $this->assertSame($expected, LoginRateLimiter::setting('LOGIN_TEST_SETTING', 5), "'{$value}'");
        }
        putenv('LOGIN_TEST_SETTING');
    }

    /**
     * regression (review of the AD campaign): the name of a local account
     * counts per client address, so that the attempts of one address leave
     * the others' sign-ins alone; a success and login/unthrottle clear it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backends')]
    public function testRegressionTheNameOfALocalAccountCountsPerAddress(bool $redis): void
    {
        $limiter = $this->limiter($redis ? new FakeRedisConnection() : null, 2, 0);
        $this->assertTrue($limiter->attempt('admin', '192.0.2.7', true));
        $this->assertTrue($limiter->attempt('Admin ', '192.0.2.7', true));
        $this->assertFalse($limiter->attempt('admin', '192.0.2.7', true), 'The third attempt from the address.');

        $this->assertTrue($limiter->attempt('admin', '198.51.100.1', true), 'Another address is not throttled.');
        $this->assertTrue($limiter->attempt('admin', '198.51.100.1', false), 'Nor the name\'s own counter.');

        $limiter->succeeded('admin', '192.0.2.7');
        $this->assertTrue($limiter->attempt('admin', '192.0.2.7', true), 'A success starts the window of its address again.');
    }

    public function testUnthrottlingANameClearsItsCountersOfEveryAddressInRedis(): void
    {
        $limiter = $this->limiter(new FakeRedisConnection(), 1, 0);
        $limiter->attempt('admin', '192.0.2.7', true);
        $limiter->attempt('admin', '192.0.2.8', true);
        $limiter->attempt('jdoe', '192.0.2.7', true);
        $this->assertFalse($limiter->attempt('admin', '192.0.2.7', true));

        $this->assertTrue($limiter->clearUsername('ADMIN'));
        $this->assertTrue($limiter->attempt('admin', '192.0.2.7', true));
        $this->assertTrue($limiter->attempt('admin', '192.0.2.8', true));
        $this->assertFalse($limiter->attempt('jdoe', '192.0.2.7', true), 'Another name keeps its counter.');
        $this->assertSame(3, $limiter->clearAll());
    }
}
