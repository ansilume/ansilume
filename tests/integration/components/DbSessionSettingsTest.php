<?php

declare(strict_types=1);

namespace app\tests\integration\components;

use app\components\DbErrorSummary;
use app\components\DbSessionSettings;
use PHPUnit\Framework\TestCase;
use yii\base\Event;
use yii\db\Connection;
use yii\db\Exception;

/**
 * The session of a database connection as config/db-test.php (and so
 * config/db.php: DatabaseSessionConfigTest) opens it, on the server of the
 * tests.
 *
 * Regression: MariaDB 11.6.2 and later have innodb_snapshot_isolation ON by
 * default (12.3.4: 1, 10.11.20: 0). There a write in a transaction whose row
 * another process changed after the transaction's first read fails with
 * "Record has changed since last read" (1020) and rolls back the whole
 * transaction: two runners that claimed the same job at once got HTTP 500,
 * where 10.11 gave the second one no job. Every connection of the app turns
 * it off for its session (DbSessionSettings), as the bundled database does
 * for the server (DatabaseServerOptionsTest).
 *
 * The test turns it on for the session first with a plain SET, wherever
 * the server knows the variable (MariaDB 10.11.8 and later), as a server
 * with the default of MariaDB 12.3, or one whose administrator set it ON,
 * has it, so that it holds on a server whose options already turn it off.
 * Regression too: the app's statement ran only on MariaDB 11.6.2 and later,
 * and a 10.11.20 started with --innodb-snapshot-isolation=ON kept it ON.
 */
final class DbSessionSettingsTest extends TestCase
{
    /** What a server with MariaDB's default since 11.6.2, or an administrator's ON, gives a session. */
    private const SNAPSHOT_ISOLATION_ON = 'SET SESSION innodb_snapshot_isolation=ON';

    /** The collation of every table, and of every connection where the server lets SET NAMES choose it. */
    private const COLLATION = 'utf8mb4_unicode_ci';

    private ?Connection $connection = null;

    protected function tearDown(): void
    {
        $this->connection?->close();
        parent::tearDown();
    }

    public function testRegressionTheSessionRunsWithoutSnapshotIsolation(): void
    {
        $connection = $this->connection();
        $before = null;
        // Prepended: it runs before the handlers of the config, as the server's default comes before them.
        $connection->on(Connection::EVENT_AFTER_OPEN, static function (Event $event) use (&$before): void {
            $sender = $event->sender;
            self::assertInstanceOf(Connection::class, $sender);
            $before = self::turnOn($sender);
        }, null, false);
        $connection->open();

        $variable = $connection->createCommand("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->queryOne();
        if ($variable === false) {
            // MySQL and MariaDB 10.11.7 and older: the server answered 1193, and the connection works.
            $this->assertNull($before);
            $this->assertSame('1', (string)$connection->createCommand('SELECT 1')->queryScalar());
            return;
        }
        $this->assertSame('ON', $before, 'the test turned it on before the handler of the config ran');
        $this->assertSame('OFF', $variable['Value'] ?? null, 'Every session runs without snapshot isolation; server ' . $this->version($connection));
    }

    /**
     * SET NAMES utf8mb4, which Yii sends for the charset of the config,
     * takes its collation from character_set_collations where the server
     * has it (MariaDB 12.3: utf8mb4_uca1400_ai_ci by default); the bundled
     * database names the collation of the tables there. MariaDB 10.11 has
     * no such variable and gives utf8mb4_general_ci.
     */
    public function testTheConnectionHasTheCollationOfTheTables(): void
    {
        $connection = $this->connection();
        $connection->open();

        $collation = (string)$connection->createCommand('SELECT @@collation_connection')->queryScalar();
        if ($connection->createCommand("SHOW VARIABLES LIKE 'character_set_collations'")->queryOne() === false) {
            $this->assertStringStartsWith('utf8mb4_', $collation);
            return;
        }
        $this->assertSame(self::COLLATION, $collation, 'server ' . $this->version($connection));
    }

    /**
     * A new connection to the test database, as config/test.php configures it.
     */
    private function connection(): Connection
    {
        /** @var array<string, mixed> $config */
        $config = require dirname(__DIR__, 3) . '/config/db-test.php';
        $this->assertSame(Connection::class, ltrim((string)$config['class'], '\\'));
        unset($config['class']);
        $this->connection = new Connection($config);

        return $this->connection;
    }

    /**
     * Turns snapshot isolation on for the session: its value then, or null
     * where the server does not know the variable (1193).
     */
    private static function turnOn(Connection $connection): ?string
    {
        try {
            $connection->createCommand(self::SNAPSHOT_ISOLATION_ON)->execute();
        } catch (Exception $e) {
            self::assertSame(DbSessionSettings::UNKNOWN_SYSTEM_VARIABLE, DbErrorSummary::of($e)[2], 'only a server without the variable refuses it');
            return null;
        }
        $variable = $connection->createCommand("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->queryOne();

        return is_array($variable) ? (string)($variable['Value'] ?? '') : null;
    }

    private function version(Connection $connection): string
    {
        return (string)$connection->createCommand('SELECT VERSION()')->queryScalar();
    }
}
