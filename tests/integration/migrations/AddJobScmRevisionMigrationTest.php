<?php

declare(strict_types=1);

namespace app\tests\integration\migrations;

use app\tests\integration\DbTestCase;
use yii\db\Connection;

/**
 * m000097_000000_add_job_scm_revision: job.scm_revision, VARCHAR(64) NULL,
 * after exit_code: the commit a job ran, as its runner reported it with the
 * job's completion (JobRevision); null for a job of a manual project, of a
 * runner of an older release, and for a value of another shape.
 *
 * DDL commits implicitly, so a half-applied run cannot be rolled back: the
 * column is added only when it is missing, and removed only when it is
 * there, so a retry succeeds instead of failing on the duplicate column at
 * every container start. The schema the real migration produced in the test
 * database is checked as it is; up and down run for real against an empty
 * scratch database, ansilume_migrate_test, which bin/tests-phpunit.sh
 * creates and lets the database user manage (without that grant those tests
 * are skipped).
 */
class AddJobScmRevisionMigrationTest extends DbTestCase
{
    private const SCRATCH_DB = 'ansilume_migrate_test';

    /** The columns of the job table around exit_code before the migration. */
    private const BEFORE = ['id', 'finished_at', 'exit_code', 'pid'];

    /** The columns after it: the new one right after exit_code. */
    private const AFTER = ['id', 'finished_at', 'exit_code', 'scm_revision', 'pid'];

    /** A commit as a runner reports it: 64 hex digits, SHA-256, the longest the column takes. */
    private const SHA256 = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/migrations/m000097_000000_add_job_scm_revision.php';
    }

    public function testTheJobTableHasTheColumn(): void
    {
        $this->assertSame('{{%job}}', \m000097_000000_add_job_scm_revision::TABLE);
        $this->assertSame('scm_revision', \m000097_000000_add_job_scm_revision::COLUMN);
        $schema = \Yii::$app->db->getTableSchema('{{%job}}', true);
        $this->assertNotNull($schema);
        $column = $schema->getColumn('scm_revision');
        $this->assertNotNull($column, 'job.scm_revision exists');
        $this->assertSame('string', $column->type);
        $this->assertSame(64, $column->size, '40 (SHA-1) or 64 (SHA-256) hex digits');
        $this->assertTrue($column->allowNull, 'null: no commit reported');
        $this->assertNull($column->defaultValue);
        $names = $schema->columnNames;
        $at = array_search('exit_code', $names, true);
        $this->assertIsInt($at);
        $this->assertSame('scm_revision', $names[$at + 1] ?? null, 'right after exit_code');
    }

    public function testUpAddsTheColumnAndARetryChangesNothing(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createJobTableBeforeTheMigration($db);
            $migration = $this->migration($db);

            $this->quietly(static fn () => $migration->up());
            $this->assertSame(self::AFTER, $this->columnNames($db));
            $db->createCommand()->insert('{{%job}}', ['scm_revision' => self::SHA256])->execute();
            $this->assertSame(self::SHA256, $db->createCommand('SELECT scm_revision FROM {{%job}}')->queryScalar(), 'a SHA-256 commit fits');

            $this->quietly(static fn () => $migration->up());
            $this->assertSame(self::AFTER, $this->columnNames($db), 'no duplicate column');
            $this->assertSame(self::SHA256, $db->createCommand('SELECT scm_revision FROM {{%job}}')->queryScalar(), 'what is stored stays');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    public function testDownRemovesTheColumnAndCanRunTwice(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createJobTableBeforeTheMigration($db);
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

    private function migration(Connection $db): \m000097_000000_add_job_scm_revision
    {
        return new \m000097_000000_add_job_scm_revision(['db' => $db, 'compact' => true]);
    }

    private function createJobTableBeforeTheMigration(Connection $db): void
    {
        $db->createCommand()->createTable('{{%job}}', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            'finished_at' => 'INT UNSIGNED NULL',
            'exit_code' => 'SMALLINT NULL',
            'pid' => 'INT UNSIGNED NULL',
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
    }

    /**
     * @return list<string>
     */
    private function columnNames(Connection $db): array
    {
        $schema = $db->getTableSchema('{{%job}}', true);
        $this->assertNotNull($schema, 'the job table exists');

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
