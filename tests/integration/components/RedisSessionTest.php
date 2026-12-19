<?php

declare(strict_types=1);

namespace app\tests\integration\components;

use app\components\RedisSession;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Yii;

/**
 * Two requests of one session that overlap, against the Redis of the tests:
 * request A reads the session, request B writes it meanwhile, A ends.
 *
 * Regression: yii\redis\Session wrote back at the end of every request the
 * session it had read, changed or not. The debug toolbar of the page a form
 * was on ended after the form's POST and wrote the session back without the
 * POST's flash: in the E2E run of eb3a48d the save of a user showed no
 * `User "…" updated.` (tests/e2e/tests/users/assigned-role.spec.ts). Each
 * test runs in a process of its own, as PHP has one session per process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RedisSessionTest extends TestCase
{
    /** The session as request A reads it: no flash. */
    private const READ_BY_A = 'a|s:1:"0";__flash|a:0:{}';

    /** The session after request B, the POST of a form, set its flash. */
    private const WRITTEN_BY_B = 'a|s:1:"0";__flash|a:1:{s:5:"saved";i:-1;}saved|s:7:"updated";';

    private RedisSession $session;

    private string $id;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('session.cache_limiter', '');
        $this->session = new RedisSession([
            'redis' => Yii::$app->get('redis'),
            'keyPrefix' => 'ansilume-test:session:',
            'useCookies' => false,
            'timeout' => 3600,
        ]);
        $this->id = 'redissessiontest' . bin2hex(random_bytes(8));
        $this->key = $this->keyOf($this->id);
        $this->redis('SET', $this->key, self::READ_BY_A, 'EX', '600');
        session_id($this->id);
    }

    protected function tearDown(): void
    {
        if ($this->session->getIsActive()) {
            $this->session->close();
        }
        $this->redis('DEL', $this->key);
        parent::tearDown();
    }

    public function testRegressionARequestThatChangedNothingKeepsWhatAnotherWrote(): void
    {
        $this->session->open();
        $this->assertSame('0', $this->session->get('a'), 'request A read the session');

        $this->redis('SET', $this->key, self::WRITTEN_BY_B, 'EX', '600');
        $this->session->close();

        $this->assertSame(self::WRITTEN_BY_B, $this->redis('GET', $this->key), 'the flash of request B is still there');
    }

    /** A request that changed nothing refreshes the session's expiry, as a write did. */
    public function testARequestThatChangedNothingRefreshesTheExpiry(): void
    {
        $this->session->open();
        $this->session->close();

        $this->assertGreaterThan(600, (int)$this->redis('TTL', $this->key));
        $this->assertSame(self::READ_BY_A, $this->redis('GET', $this->key));
    }

    public function testARequestThatChangedTheSessionWritesIt(): void
    {
        $this->session->open();
        $this->session->set('a', '1');
        $this->session->close();

        $this->assertSame('a|s:1:"1";__flash|a:0:{}', $this->redis('GET', $this->key));
        $this->assertGreaterThan(600, (int)$this->redis('TTL', $this->key));
    }

    /** A session that a sign-out destroyed meanwhile is not brought back by a request that read it before. */
    public function testASessionDestroyedMeanwhileStaysGone(): void
    {
        $this->session->open();
        $this->redis('DEL', $this->key);
        $this->session->close();

        $this->assertSame(0, (int)$this->redis('EXISTS', $this->key));
    }

    /**
     * Regression: request A showed a flash, which its next request, the
     * page's debug toolbar request, removes: a change. It wrote back the
     * session it had read, without the flash that the form's POST, request
     * B, set meanwhile (assigned-role.spec.ts in the CI run of eb3a48d).
     */
    public function testRegressionARequestThatRemovedAFlashKeepsTheFlashAnotherSet(): void
    {
        $this->redis('SET', $this->key, 'a|s:1:"0";__flash|a:1:{s:7:"created";i:1;}created|s:7:"created";', 'EX', '600');
        $this->session->open();
        $this->assertFalse($this->session->hasFlash('created'), 'request A removed the flash it showed');

        $this->redis('SET', $this->key, 'a|s:1:"0";__flash|a:2:{s:7:"created";i:1;s:7:"updated";i:-1;}created|s:7:"created";updated|s:7:"updated";', 'EX', '600');
        $this->session->close();

        $this->assertSame('a|s:1:"0";__flash|a:1:{s:7:"updated";i:-1;}updated|s:7:"updated";', $this->redis('GET', $this->key));
    }

    /** A request that changed the session keeps the changes of another request to other keys. */
    public function testTwoRequestsThatChangeOtherKeysKeepBoth(): void
    {
        $this->session->open();
        $this->session->set('mine', 'A');

        $this->redis('SET', $this->key, 'a|s:1:"0";__flash|a:0:{}theirs|s:1:"B";', 'EX', '600');
        $this->session->close();

        $this->assertSame('a|s:1:"0";__flash|a:0:{}theirs|s:1:"B";mine|s:1:"A";', $this->redis('GET', $this->key));
    }

    /** A sign-out destroyed the session meanwhile: a request that changed it stores only its own change, not the sign-in. */
    public function testASessionDestroyedMeanwhileKeepsOnlyTheChangeOfTheRequest(): void
    {
        $this->redis('SET', $this->key, '__id|i:1;__flash|a:0:{}', 'EX', '600');
        $this->session->open();
        $this->session->set('filter', 'failed');

        $this->redis('DEL', $this->key);
        $this->session->close();

        $this->assertSame('filter|s:6:"failed";', $this->redis('GET', $this->key));
    }

    /** A sign-in regenerates the session ID: the new session is the request's own, nothing is merged. */
    public function testARegeneratedSessionIsWrittenAsTheRequestLeftIt(): void
    {
        $this->session->open();
        $this->session->set('__id', 1);
        $this->session->regenerateID(true);
        $newKey = $this->keyOf((string)session_id());

        $this->redis('SET', $newKey, 'theirs|s:1:"B";', 'EX', '600');
        $this->session->close();

        $this->assertSame('a|s:1:"0";__flash|a:0:{}__id|i:1;', $this->redis('GET', $newKey));
        $this->assertSame(0, (int)$this->redis('EXISTS', $this->key), 'the old session is gone');
        $this->redis('DEL', $newKey);
    }

    /** A stored session that does not decode is destroyed, as PHP does at a request's start, without an error. */
    public function testAStoredSessionThatDoesNotDecodeIsDestroyed(): void
    {
        $this->session->open();
        $this->session->set('a', '1');

        $this->redis('SET', $this->key, 'not a session', 'EX', '600');
        $this->session->close();

        $this->assertFalse($this->session->getIsActive());
        $this->assertSame(0, (int)$this->redis('EXISTS', $this->key));
    }

    /**
     * With strict mode PHP asks the handler whether a session ID is stored
     * (yii\web\SessionHandler::validateId() of SessionTimestampHandler, Yii
     * 2.0.56 and later): an unknown ID is replaced,
     * a stored one kept.
     */
    public function testStrictModeReplacesAnUnknownSessionIdAndKeepsAStoredOne(): void
    {
        $this->session->setUseStrictMode(true);
        $this->session->open();
        $this->assertSame($this->id, session_id(), 'a stored session keeps its ID');
        $this->session->close();

        $unknown = 'redissessionunknown' . bin2hex(random_bytes(8));
        session_id($unknown);
        $this->session->open();
        $replacedBy = (string)session_id();
        $this->session->set('a', '2');
        $this->session->close();

        $this->assertNotSame($unknown, $replacedBy);
        $this->assertSame(0, (int)$this->redis('EXISTS', $this->keyOf($unknown)), 'nothing is stored under the unknown ID');
        $this->assertSame('__flash|a:0:{}a|s:1:"2";', $this->redis('GET', $this->keyOf($replacedBy)));
        $this->redis('DEL', $this->keyOf($replacedBy));
    }

    /** A handler that is configured stays: RedisSession sets its own only where none is. */
    public function testAConfiguredHandlerIsKept(): void
    {
        $handler = new \app\components\SessionTimestampHandler($this->session);
        $this->session->handler = $handler;
        $this->session->open();
        $this->session->close();

        $this->assertSame($handler, $this->session->handler);
    }

    public function testTheWebApplicationKeepsItsSessionsInARedisSession(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/web.php';

        $this->assertSame(RedisSession::class, $config['components']['session']['class'] ?? null);
    }

    private function keyOf(string $id): string
    {
        return (string)(new \ReflectionMethod($this->session, 'calculateKey'))->invoke($this->session, $id);
    }

    private function redis(string $command, string ...$args): mixed
    {
        return Yii::$app->get('redis')->executeCommand($command, $args);
    }
}
