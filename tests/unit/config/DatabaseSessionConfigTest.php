<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use app\components\DbErrorSummary;
use app\components\DbSessionSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\base\Event;
use yii\db\Command;
use yii\db\Connection;
use yii\db\Exception;

/**
 * Every database connection of the app, of the web, the console (the
 * workers, the schedule-runner, the migrations) and the tests, turns
 * innodb_snapshot_isolation off for its session as it opens
 * (DbSessionSettings): MariaDB 11.6.2 and later have it ON by default and
 * then fail a write in a transaction whose row another process changed
 * after the transaction's first read, which Ansilume's transactions do not
 * expect. The bundled database turns it off for the server too
 * (DatabaseServerOptionsTest); this covers an external MariaDB.
 * DbSessionSettingsTest (integration) checks the session on the server.
 */
final class DatabaseSessionConfigTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function applicationProvider(): array
    {
        return ['web' => ['web.php'], 'console' => ['console.php'], 'test' => ['test.php']];
    }

    #[DataProvider('applicationProvider')]
    public function testRegressionEveryApplicationTurnsSnapshotIsolationOffAsItsConnectionOpens(string $file): void
    {
        $config = require dirname(__DIR__, 3) . '/config/' . $file;
        $this->assertIsArray($config);
        $db = $config['components']['db'] ?? null;
        $this->assertIsArray($db, "{$file} configures the db component");

        $this->assertSame([DbSessionSettings::class, 'apply'], $db['on afterOpen'] ?? null, "{$file}: the db component runs DbSessionSettings::apply() as its connection opens");
    }

    /**
     * Regression: the statement was an executable comment that only MariaDB
     * 11.6.2 and later ran (the version 110602). MariaDB 10.11.8 and later
     * know the variable too (OFF by default) and an administrator may set it
     * ON for the server: there every session kept it ON. The plain
     * statement runs on every server.
     */
    public function testRegressionTheHandlerTurnsSnapshotIsolationOffOnEveryServer(): void
    {
        $this->assertSame('SET SESSION innodb_snapshot_isolation=OFF', DbSessionSettings::SNAPSHOT_ISOLATION_OFF);

        $executed = new \ArrayObject();
        DbSessionSettings::apply(self::afterOpen(self::connection(null, $executed)));

        $this->assertSame([DbSessionSettings::SNAPSHOT_ISOLATION_OFF], $executed->getArrayCopy());
    }

    /**
     * A server that does not know the variable (MySQL, MariaDB 10.11.7 and
     * older) answers 1193: the connection opens as it is.
     */
    public function testAServerWithoutTheVariableOpensTheConnection(): void
    {
        $executed = new \ArrayObject();
        $unknown = new Exception("SQLSTATE[HY000]: General error: 1193 Unknown system variable 'innodb_snapshot_isolation'", ['HY000', 1193, "Unknown system variable 'innodb_snapshot_isolation'"]);
        $connection = self::connection($unknown, $executed);
        DbSessionSettings::apply(self::afterOpen($connection));

        $this->assertSame([DbSessionSettings::SNAPSHOT_ISOLATION_OFF], $executed->getArrayCopy());
        $this->assertTrue($connection->getIsActive(), 'the connection stays open');
    }

    /**
     * Any other error of the statement goes on, as a failed connection does:
     * a session that might run with snapshot isolation is no session to use.
     *
     * Regression: the handler threw but left the connection open. Yii's
     * open() sets the PDO before it fires EVENT_AFTER_OPEN and catches only
     * a PDOException, so the connection stayed active and the next open()
     * returned at once: whoever caught the error and went on (a caller of
     * NotificationDispatcher::dispatch(), which never throws) ran its later
     * transactions on that session. The handler closes it before it throws.
     *
     * @return array<string, array{0: Exception}>
     */
    public static function otherErrorProvider(): array
    {
        return [
            'another driver error' => [new Exception('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', ['HY000', 2006, 'MySQL server has gone away'])],
            'a wrong value' => [new Exception('SQLSTATE[42000]: 1231 Variable cannot be set', ['42000', 1231, 'Variable cannot be set'])],
            'no driver error code' => [new Exception('no error info')],
        ];
    }

    #[DataProvider('otherErrorProvider')]
    public function testRegressionAnyOtherErrorOfTheStatementGoesOnAndClosesTheConnection(Exception $error): void
    {
        $executed = new \ArrayObject();
        $connection = self::connection($error, $executed);
        $this->assertTrue($connection->getIsActive());

        try {
            DbSessionSettings::apply(self::afterOpen($connection));
            $this->fail('apply() passed on an error that is not 1193');
        } catch (Exception $e) {
            $this->assertSame($error, $e);
        }
        $this->assertSame([DbSessionSettings::SNAPSHOT_ISOLATION_OFF], $executed->getArrayCopy());
        $this->assertFalse($connection->getIsActive(), 'a session whose setting failed is closed, as a failed connection is');
    }

    /**
     * Regression, with Yii's own open(): a real connection (SQLite, which
     * answers the statement with a syntax error, code 1) whose handler
     * fails is not active after open() threw, and the next open() runs the
     * handler again instead of handing out the session it left.
     */
    public function testRegressionAConnectionWhoseSettingFailedOpensAnewOnItsNextUse(): void
    {
        $connection = new Connection(['dsn' => 'sqlite::memory:', 'on afterOpen' => [DbSessionSettings::class, 'apply']]);

        foreach (['the first use', 'the next use'] as $use) {
            try {
                $connection->open();
                $this->fail("{$use}: open() passed on a statement the server refused");
            } catch (Exception $e) {
                $this->assertSame('1', DbErrorSummary::of($e)[2], "{$use}: SQLite's syntax error");
            }
            $this->assertFalse($connection->getIsActive(), "{$use}: the connection is closed");
        }
    }

    /**
     * Attached to something else than a connection, the handler fails
     * loudly instead of leaving a session as the server has it.
     */
    public function testTheHandlerRefusesAnotherSender(): void
    {
        $event = new Event();
        $event->sender = new \stdClass();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf(DbSessionSettings::NOT_A_CONNECTION, 'stdClass'));
        DbSessionSettings::apply($event);
    }

    private static function afterOpen(Connection $connection): Event
    {
        $event = new Event();
        $event->sender = $connection;

        return $event;
    }

    /**
     * An open connection that sends nothing to a server: it records each
     * statement it is asked to execute in $executed and answers it with
     * $error, or with 0 rows.
     *
     * @param \ArrayObject<int, string> $executed
     */
    private static function connection(?Exception $error, \ArrayObject $executed): Connection
    {
        $execute = static function (string $sql) use ($error, $executed): int {
            $executed->append($sql);
            if ($error !== null) {
                throw $error;
            }

            return 0;
        };

        return new class ($execute) extends Connection {
            public function __construct(private readonly \Closure $execute)
            {
                parent::__construct(['dsn' => 'sqlite::memory:']);
                // As Yii's open() has it when it fires EVENT_AFTER_OPEN.
                $this->pdo = new \PDO('sqlite::memory:');
            }

            public function createCommand($sql = null, $params = [])
            {
                return new class ($this, (string)$sql, $this->execute) extends Command {
                    public function __construct(Connection $db, string $statement, private readonly \Closure $run)
                    {
                        parent::__construct(['db' => $db, 'sql' => $statement]);
                    }

                    public function execute()
                    {
                        return ($this->run)($this->getSql());
                    }
                };
            }
        };
    }
}
