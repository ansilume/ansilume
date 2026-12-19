<?php

declare(strict_types=1);

namespace app\tests\integration\migrations;

use app\tests\integration\DbTestCase;
use yii\db\Connection;

/**
 * m000099_000000_add_user_totp_last_used_step: user.totp_last_used_step,
 * BIGINT UNSIGNED NULL, after recovery_codes: the time step of the last TOTP
 * code the account accepted, so that a code signs in once (RFC 6238 section
 * 5.2, TotpService::acceptCode()); null while no code was accepted since
 * TOTP was enabled, which is every account the migration finds.
 *
 * DDL commits implicitly: the column is added only when it is missing, and
 * removed only when it is there, so a retry succeeds. up and down run for
 * real against an empty scratch database, ansilume_migrate_test, which
 * bin/tests-phpunit.sh creates and lets the database user manage (without
 * that grant those tests are skipped).
 */
class AddUserTotpLastUsedStepMigrationTest extends DbTestCase
{
    private const SCRATCH_DB = 'ansilume_migrate_test';

    /** The columns of the user table around recovery_codes before the migration. */
    private const BEFORE = ['id', 'totp_enabled', 'recovery_codes', 'auth_source'];

    /** The columns after it: the new one right after recovery_codes. */
    private const AFTER = ['id', 'totp_enabled', 'recovery_codes', 'totp_last_used_step', 'auth_source'];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/migrations/m000099_000000_add_user_totp_last_used_step.php';
    }

    public function testTheUserTableHasTheColumn(): void
    {
        $this->assertSame('{{%user}}', \m000099_000000_add_user_totp_last_used_step::TABLE);
        $this->assertSame('totp_last_used_step', \m000099_000000_add_user_totp_last_used_step::COLUMN);
        $schema = \Yii::$app->db->getTableSchema('{{%user}}', true);
        $this->assertNotNull($schema);
        $column = $schema->getColumn('totp_last_used_step');
        $this->assertNotNull($column, 'user.totp_last_used_step exists');
        $this->assertSame('bigint', $column->type);
        $this->assertTrue($column->unsigned);
        $this->assertTrue($column->allowNull, 'null: no code accepted since TOTP was enabled');
        $this->assertNull($column->defaultValue);
        $names = $schema->columnNames;
        $at = array_search('recovery_codes', $names, true);
        $this->assertIsInt($at);
        $this->assertSame('totp_last_used_step', $names[$at + 1] ?? null, 'right after recovery_codes');
    }

    public function testUpAddsTheColumnAndARetryChangesNothing(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createUserTableBeforeTheMigration($db);
            $db->createCommand()->insert('{{%user}}', ['totp_enabled' => 1, 'recovery_codes' => '[]'])->execute();
            $migration = $this->migration($db);

            $this->quietly(static fn () => $migration->up());
            $this->assertSame(self::AFTER, $this->columnNames($db));
            $this->assertNull($db->createCommand('SELECT totp_last_used_step FROM {{%user}}')->queryScalar(), 'an account of before: no step');
            // The step of a code in the year 2286 and later still fits.
            $db->createCommand()->update('{{%user}}', ['totp_last_used_step' => 333333334])->execute();

            $this->quietly(static fn () => $migration->up());
            $this->assertSame(self::AFTER, $this->columnNames($db), 'no duplicate column');
            $this->assertSame('333333334', (string)$db->createCommand('SELECT totp_last_used_step FROM {{%user}}')->queryScalar(), 'what is stored stays');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    public function testDownRemovesTheColumnAndCanRunTwice(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createUserTableBeforeTheMigration($db);
            $migration = $this->migration($db);
            $this->quietly(static fn () => $migration->up());

            $this->quietly(static fn () => $migration->down());
            $this->assertSame(self::BEFORE, $this->columnNames($db));

            $this->quietly(static fn () => $migration->down());
            $this->assertSame(self::BEFORE, $this->columnNames($db));

            $this->quietly(static fn () => $migration->up());
            $this->assertSame(self::AFTER, $this->columnNames($db), 'forward again');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    private function migration(Connection $db): \m000099_000000_add_user_totp_last_used_step
    {
        return new \m000099_000000_add_user_totp_last_used_step(['db' => $db, 'compact' => true]);
    }

    private function createUserTableBeforeTheMigration(Connection $db): void
    {
        $db->createCommand()->createTable('{{%user}}', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            'totp_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'recovery_codes' => 'TEXT NULL',
            'auth_source' => "VARCHAR(16) NOT NULL DEFAULT 'local'",
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
    }

    /**
     * @return list<string>
     */
    private function columnNames(Connection $db): array
    {
        $schema = $db->getTableSchema('{{%user}}', true);
        $this->assertNotNull($schema, 'the user table exists');

        return $schema->columnNames;
    }

    private function quietly(callable $call): void
    {
        ob_start();
        try {
            $call();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * A connection to a freshly created, empty scratch database; skips the
     * test when the database user may not create it.
     */
    private function scratchDatabase(): Connection
    {
        $server = $this->serverConnection();
        try {
            $server->createCommand('DROP DATABASE IF EXISTS ' . self::SCRATCH_DB)->execute();
            $server->createCommand('CREATE DATABASE ' . self::SCRATCH_DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')->execute();
        } catch (\yii\db\Exception $e) {
            $this->markTestSkipped('The database user may not create ' . self::SCRATCH_DB . ' (bin/tests-phpunit.sh grants it): ' . $e->getMessage());
        } finally {
            $server->close();
        }
        $main = \Yii::$app->db;

        return new Connection([
            'dsn' => $this->serverDsn() . ';dbname=' . self::SCRATCH_DB,
            'username' => $main->username,
            'password' => $main->password,
            'charset' => 'utf8mb4',
        ]);
    }

    private function dropScratchDatabase(): void
    {
        $server = $this->serverConnection();
        try {
            $server->createCommand('DROP DATABASE IF EXISTS ' . self::SCRATCH_DB)->execute();
        } finally {
            $server->close();
        }
    }

    /**
     * A connection of its own, outside the test transaction: DDL commits
     * implicitly.
     */
    private function serverConnection(): Connection
    {
        $main = \Yii::$app->db;

        return new Connection([
            'dsn' => $this->serverDsn(),
            'username' => $main->username,
            'password' => $main->password,
            'charset' => 'utf8mb4',
        ]);
    }

    private function serverDsn(): string
    {
        return (string)preg_replace('/;?dbname=[^;]*/', '', \Yii::$app->db->dsn);
    }
}
