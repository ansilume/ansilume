<?php

declare(strict_types=1);

namespace app\tests\integration\migrations;

use app\components\TableOptions;
use app\tests\integration\DbTestCase;
use yii\db\Connection;

/**
 * m000098_000000_unify_collation: the database's default and every base
 * table with another collation than utf8mb4_unicode_ci, its own or one of a
 * string column's, converted to utf8mb4_unicode_ci, with its rows; a table
 * that has it throughout is left alone; job_host_summary.host gets
 * utf8mb4_bin on every installation. A unique key whose rows would collide
 * under utf8mb4_unicode_ci stops it before it converts anything, with the
 * primary keys of those rows.
 *
 * Regression: a MariaDB without the my.cnf of the development stack, as
 * docker-compose.prebuilt.yml ran it up to 2.17.2, created the twelve
 * tables of migrations without table options, and the migration table, in
 * the server's default (utf8mb4_general_ci on 10.11, utf8mb4_uca1400_ai_ci
 * on 12.3), and a comparison of their strings with those of the other
 * tables failed with "Illegal mix of collations".
 *
 * DDL commits implicitly: the migration runs for real against an empty
 * scratch database, ansilume_migrate_test, created with the default
 * utf8mb4_general_ci, which bin/tests-phpunit.sh lets the database user
 * manage (without that grant these tests are skipped).
 */
class UnifyCollationMigrationTest extends DbTestCase
{
    private const SCRATCH_DB = 'ansilume_migrate_test';

    private const GENERAL = 'utf8mb4_general_ci';

    private const UCA1400 = 'utf8mb4_uca1400_ai_ci';

    /** The rows of the general_ci table, an umlaut and an emoji among them. */
    private const NAMES = ['Deploy', 'Müller', 'release 🚀'];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/migrations/m000098_000000_unify_collation.php';
    }

    public function testTheMigrationConvertsToTheCollationOfTheTableOptions(): void
    {
        $this->assertSame(TableOptions::CHARSET, \m000098_000000_unify_collation::CHARSET);
        $this->assertSame(TableOptions::COLLATION, \m000098_000000_unify_collation::COLLATION);
        $this->assertSame('CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', \m000098_000000_unify_collation::DATABASE_DEFAULT);
        $this->assertSame(TableOptions::BINARY_COLLATION, \m000098_000000_unify_collation::BINARY_COLLATION);
        $binary = [];
        foreach (\m000098_000000_unify_collation::BINARY_COLUMNS as $table => $definitions) {
            foreach ($definitions as $column => $definition) {
                $binary[] = trim($table, '{}%') . '.' . $column;
                $this->assertStringContainsString(' COLLATE ' . TableOptions::BINARY_COLLATION . ' ', $definition, "{$column}: the definition names the collation");
            }
        }
        $this->assertSame(array_keys(TableOptions::BINARY_COLUMNS), $binary, 'the migration converts the columns TableOptions lists');
    }

    /**
     * Regression: the join of a general_ci and a unicode_ci string column
     * failed with "Illegal mix of collations" before the migration.
     */
    public function testUpConvertsEveryTableOfAnotherCollationAndKeepsItsRows(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createMixedTables($db);
            $uca = $this->knowsUca1400($db);
            if ($uca) {
                $db->createCommand('CREATE TABLE uca_table (id INT PRIMARY KEY, name VARCHAR(64)) CHARACTER SET utf8mb4 COLLATE ' . self::UCA1400)->execute();
            }
            $expected = ['mixed_column' => [self::GENERAL], 'plain' => [self::GENERAL], 'plain_child' => [self::GENERAL]];
            if ($uca) {
                $expected['uca_table'] = [self::UCA1400];
            }
            $this->assertSame($expected, $this->migration($db)->tablesToConvert());
            $this->assertIllegalMix($db);

            $output = $this->up($db, true);

            $this->assertSame([], $this->migration($db)->tablesToConvert(), 'every table is utf8mb4_unicode_ci');
            $this->assertSame(TableOptions::COLLATION, $this->databaseDefault($db));
            $this->assertStringContainsString(sprintf(\m000098_000000_unify_collation::DATABASE_CHANGED, self::SCRATCH_DB, self::GENERAL), $output);
            foreach (array_keys($expected) as $table) {
                $this->assertStringContainsString(sprintf(\m000098_000000_unify_collation::CONVERTING, $table, implode(', ', $expected[$table])), $output);
                $this->assertMatchesRegularExpression('/Converted table ' . $table . ' in \d+\.\d s\./', $output);
            }
            $this->assertStringNotContainsString('unicode_table', $output, 'a table that has utf8mb4_unicode_ci throughout is left alone');
            $this->assertSame(
                '1',
                (string)$db->createCommand('SELECT COUNT(*) FROM plain p JOIN unicode_table u ON p.name = u.name')->queryScalar(),
                'the join works: Müller = müller under utf8mb4_unicode_ci'
            );
            $this->assertSame(self::NAMES, $db->createCommand('SELECT name FROM plain ORDER BY id')->queryColumn(), 'the rows stay');
            $this->assertSame('2', (string)$db->createCommand('SELECT plain_id FROM plain_child')->queryScalar(), 'the child row and its foreign key stay');

            $again = $this->up($db, true);
            $this->assertSame(\m000098_000000_unify_collation::NOTHING_TO_CONVERT . "\n", $again, 'a second run changes nothing');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * 'ß' and 'ss' are two values of a unique key under utf8mb4_general_ci
     * and one under utf8mb4_unicode_ci: the migration stops with the table,
     * the key and a query that finds the rows before it converts anything,
     * instead of failing halfway with a duplicate entry.
     */
    public function testACollisionOfAUniqueKeyStopsItBeforeItConvertsAnything(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createMixedTables($db);
            $db->createCommand(
                'CREATE TABLE z_hosts (id INT AUTO_INCREMENT PRIMARY KEY, job_id INT NOT NULL, host VARCHAR(255) NOT NULL,'
                . ' tag VARCHAR(16) NULL, UNIQUE KEY uq_job_host (job_id, host), UNIQUE KEY uq_tag (tag))'
            )->execute();
            $db->createCommand()->batchInsert('z_hosts', ['job_id', 'host', 'tag'], [
                [1, 'ß', null],
                [1, 'ss', null],
                [2, 'ss', 'web'],
            ])->execute();

            $output = $this->up($db, false);

            $query = $this->migration($db)->collisionQuery('z_hosts', [
                ['column' => 'job_id', 'length' => null, 'string' => false],
                ['column' => 'host', 'length' => null, 'string' => true],
            ], [['column' => 'id', 'string' => false]]);
            $this->assertSame(sprintf(\m000098_000000_unify_collation::COLLISION, 'z_hosts', 1, 'uq_job_host', $query) . "\n", $output, 'it stops at the first key that collides');
            $found = $db->createCommand($query)->queryAll();
            $this->assertCount(1, $found, 'the query finds the colliding rows');
            $this->assertSame('2', (string)$found[0]['rows_with_this_value']);
            $this->assertSame('1, 2', (string)$found[0]['primary_keys'], 'and the primary keys of their rows, so that one can be removed');
            $this->assertSame(self::GENERAL, $this->databaseDefault($db), 'nothing was converted');
            $this->assertArrayHasKey('plain', $this->migration($db)->tablesToConvert(), 'nothing was converted');

            $db->createCommand()->delete('z_hosts', ['host' => 'ss', 'job_id' => 1])->execute();
            $this->up($db, true);
            $this->assertSame([], $this->migration($db)->tablesToConvert(), 'once the rows are changed it converts everything');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * Regression (review of the MariaDB 12.3 move): NULLs are no collision.
     * A unique key takes any number of NULLs under every collation, so a
     * table whose only unique string keys hold NULLs more than once, on
     * their own (uq_label) or beside the same other part (uq_scope_tag),
     * converts. The collision case above stops at uq_job_host, the first
     * key by name, and never reached its NULL tags: without the
     * `IS NOT NULL` conditions of collisionQuery() it still passed, and the
     * migration refused such a table and with it the start of the app.
     */
    public function testNullsOfAUniqueKeyAreNoCollision(): void
    {
        $db = $this->scratchDatabase();
        try {
            $db->createCommand(
                'CREATE TABLE tags (id INT AUTO_INCREMENT PRIMARY KEY, scope INT NOT NULL, tag VARCHAR(16) NULL, label VARCHAR(16) NULL,'
                . ' UNIQUE KEY uq_label (label), UNIQUE KEY uq_scope_tag (scope, tag))'
            )->execute();
            $db->createCommand()->batchInsert('tags', ['scope', 'tag', 'label'], [
                [1, null, null],
                [1, null, null],
                [2, null, null],
                [1, 'web', 'a'],
                [2, 'web', 'b'],
            ])->execute();
            $this->assertSame(['tags' => [self::GENERAL]], $this->migration($db)->tablesToConvert());

            $output = $this->up($db, true);

            $this->assertStringNotContainsString('cannot be converted', $output);
            $this->assertStringContainsString(sprintf(\m000098_000000_unify_collation::CONVERTING, 'tags', self::GENERAL), $output);
            $this->assertSame([], $this->migration($db)->tablesToConvert(), 'the table is utf8mb4_unicode_ci');
            $this->assertSame('3', (string)$db->createCommand('SELECT COUNT(*) FROM tags WHERE label IS NULL')->queryScalar(), 'the rows stay');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * A key on the first characters of a column collides on those: under
     * utf8mb4_unicode_ci every character beyond the Basic Multilingual
     * Plane is equal, under utf8mb4_uca1400_ai_ci not.
     */
    public function testACollisionOfAPrefixKeyCountsItsPrefix(): void
    {
        $db = $this->scratchDatabase();
        try {
            if (!$this->knowsUca1400($db)) {
                $this->markTestSkipped('The server has no ' . self::UCA1400 . '.');
            }
            $db->createCommand('CREATE TABLE emoji (id INT PRIMARY KEY, name VARCHAR(64), UNIQUE KEY uq_name (name(2))) CHARACTER SET utf8mb4 COLLATE ' . self::UCA1400)->execute();
            $db->createCommand()->batchInsert('emoji', ['id', 'name'], [[1, '😀ab'], [2, '😁ac']])->execute();

            $output = $this->up($db, false);

            $query = $this->migration($db)->collisionQuery('emoji', [['column' => 'name', 'length' => 2, 'string' => true]], [['column' => 'id', 'string' => false]]);
            $this->assertStringContainsString('LEFT(`name`, 2)', $query);
            $this->assertSame(sprintf(\m000098_000000_unify_collation::COLLISION, 'emoji', 1, 'uq_name', $query) . "\n", $output);
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * Regression (E2E rehearsal of the MariaDB 12.3 move): Ansible host
     * names are case-sensitive, and job_host_summary.host compared them
     * case- and accent-insensitively, so a job's host summaries of
     * 'strasse' and 'straße' (two rows under utf8mb4_general_ci) stopped
     * the conversion, and those of 'Web01' and 'web01' were one row. The
     * column gets utf8mb4_bin with the table's conversion, in one statement
     * without CONVERT TO, so the rows that collide under utf8mb4_unicode_ci
     * convert: the key is not checked, and nothing collides.
     */
    public function testTheHostOfTheHostSummariesGetsTheBinaryCollationWithoutACollisionStop(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createHostSummaries($db, '');
            $db->createCommand()->batchInsert('job_host_summary', ['job_id', 'host'], [[1, 'strasse'], [1, 'straße'], [2, 'Web01']])->execute();
            $this->assertSame(['job_host_summary' => [self::GENERAL]], $this->migration($db)->tablesToConvert());

            $output = $this->up($db, true);

            $this->assertStringNotContainsString('cannot be converted', $output, 'no collision stop');
            $this->assertStringContainsString(sprintf(\m000098_000000_unify_collation::CONVERTING_BINARY, 'job_host_summary', self::GENERAL, 'host'), $output);
            $this->assertSame([], $this->migration($db)->tablesToConvert(), 'the table is converted');
            $this->assertSame(
                ['table' => TableOptions::COLLATION, 'host' => TableOptions::BINARY_COLLATION, 'nullable' => 'NO', 'type' => 'varchar(255)'],
                $this->hostColumn($db),
                'the table utf8mb4_unicode_ci, host utf8mb4_bin and NOT NULL as before'
            );
            $db->createCommand()->batchInsert('job_host_summary', ['job_id', 'host'], [[2, 'web01'], [2, 'café'], [2, 'cafe']])->execute();
            $this->assertSame(
                ['Web01', 'cafe', 'café', 'strasse', 'straße', 'web01'],
                $db->createCommand('SELECT host FROM job_host_summary ORDER BY host')->queryColumn(),
                'every host is a row of its own'
            );
            $this->expectException(\yii\db\IntegrityException::class);
            $db->createCommand()->insert('job_host_summary', ['job_id' => 2, 'host' => 'web01'])->execute();
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * An installation whose job_host_summary is utf8mb4_unicode_ci already,
     * as the development stack and the deploy role had it, gets the binary
     * host too; then nothing is left to convert.
     */
    public function testAHostSummaryTableInUnicodeCiGetsTheBinaryHostToo(): void
    {
        $db = $this->scratchDatabase();
        try {
            $this->createHostSummaries($db, ' ' . TableOptions::UTF8MB4_UNICODE_CI);
            $db->createCommand()->batchInsert('job_host_summary', ['job_id', 'host'], [[1, 'strasse'], [1, 'Web01']])->execute();
            $db->createCommand('ALTER DATABASE ' . self::SCRATCH_DB . ' ' . \m000098_000000_unify_collation::DATABASE_DEFAULT)->execute();
            $this->assertSame(['job_host_summary' => [TableOptions::COLLATION]], $this->migration($db)->tablesToConvert());

            $output = $this->up($db, true);

            $this->assertSame(
                sprintf(\m000098_000000_unify_collation::CONVERTING_BINARY, 'job_host_summary', TableOptions::COLLATION, 'host') . "\n",
                strstr($output, "\n", true) . "\n",
                'only the host column changes'
            );
            $this->assertSame(TableOptions::BINARY_COLLATION, $this->hostColumn($db)['host']);
            $db->createCommand()->batchInsert('job_host_summary', ['job_id', 'host'], [[1, 'straße'], [1, 'web01']])->execute();
            $this->assertSame('4', (string)$db->createCommand('SELECT COUNT(*) FROM job_host_summary')->queryScalar());
            $this->assertSame(\m000098_000000_unify_collation::NOTHING_TO_CONVERT . "\n", $this->up($db, true), 'a second run changes nothing');
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * The primary key of several columns is listed per row, its parts
     * joined with '/', a string part compared by its bytes.
     */
    public function testTheCollisionQueryListsAPrimaryKeyOfSeveralColumns(): void
    {
        $db = $this->scratchDatabase();
        try {
            $db->createCommand('CREATE TABLE pairs (a VARCHAR(16) NOT NULL, b INT NOT NULL, name VARCHAR(16) NULL, PRIMARY KEY (a, b), UNIQUE KEY uq_name (name))')->execute();
            $db->createCommand()->batchInsert('pairs', ['a', 'b', 'name'], [['x', 1, 'ß'], ['y', 2, 'ss'], ['z', 3, 'other']])->execute();

            $output = $this->up($db, false);

            $query = $this->migration($db)->collisionQuery(
                'pairs',
                [['column' => 'name', 'length' => null, 'string' => true]],
                [['column' => 'a', 'string' => true], ['column' => 'b', 'string' => false]]
            );
            $this->assertStringContainsString("GROUP_CONCAT(CONCAT_WS('/', CONVERT(`a` USING utf8mb4) COLLATE utf8mb4_bin, `b`)", $query);
            $this->assertSame(sprintf(\m000098_000000_unify_collation::COLLISION, 'pairs', 1, 'uq_name', $query) . "\n", $output, 'the PRIMARY key does not collide, uq_name does');
            $this->assertSame(['x/1, y/2'], array_column($db->createCommand($query)->queryAll(), 'primary_keys'));
        } finally {
            $db->close();
            $this->dropScratchDatabase();
        }
    }

    /**
     * A part that goes to utf8mb4_bin is grouped by its bytes; a query
     * without a primary key has no column for it.
     */
    public function testTheCollisionQueryGroupsABinaryPartByItsBytes(): void
    {
        $query = $this->migration(\Yii::$app->db)->collisionQuery('t', [
            ['column' => 'job_id', 'length' => null, 'string' => false],
            ['column' => 'host', 'length' => null, 'string' => true, 'binary' => true],
            ['column' => 'name', 'length' => 8, 'string' => true],
        ]);
        $this->assertSame(
            'SELECT `job_id`, CONVERT(`host` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(LEFT(`name`, 8) USING utf8mb4) COLLATE utf8mb4_unicode_ci, COUNT(*) AS rows_with_this_value'
            . ' FROM `t` WHERE `job_id` IS NOT NULL AND `host` IS NOT NULL AND `name` IS NOT NULL'
            . ' GROUP BY `job_id`, CONVERT(`host` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(LEFT(`name`, 8) USING utf8mb4) COLLATE utf8mb4_unicode_ci HAVING COUNT(*) > 1',
            $query
        );
    }

    public function testDownRestoresNothing(): void
    {
        $this->assertTrue((new \m000098_000000_unify_collation(['db' => \Yii::$app->db, 'compact' => true]))->down());
    }

    /**
     * plain: no table options, so the database's utf8mb4_general_ci, with a
     * unique key whose rows do not collide; plain_child: the same, with a
     * foreign key to plain; unicode_table: utf8mb4_unicode_ci throughout;
     * mixed_column: utf8mb4_unicode_ci with one general_ci column.
     */
    private function createMixedTables(Connection $db): void
    {
        $db->createCommand('CREATE TABLE plain (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL, note TEXT NULL, UNIQUE KEY uq_name (name)) ENGINE=InnoDB')->execute();
        $db->createCommand('CREATE TABLE plain_child (id INT AUTO_INCREMENT PRIMARY KEY, plain_id INT NOT NULL, label VARCHAR(32) NULL,'
            . ' CONSTRAINT fk_plain_child FOREIGN KEY (plain_id) REFERENCES plain (id)) ENGINE=InnoDB')->execute();
        $db->createCommand('CREATE TABLE unicode_table (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL) ' . TableOptions::UTF8MB4_UNICODE_CI)->execute();
        $db->createCommand('CREATE TABLE mixed_column (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) COLLATE ' . self::GENERAL . ' NULL) ' . TableOptions::UTF8MB4_UNICODE_CI)->execute();
        foreach (self::NAMES as $name) {
            $db->createCommand()->insert('plain', ['name' => $name, 'note' => $name . ' note'])->execute();
        }
        $db->createCommand()->insert('plain_child', ['plain_id' => 2, 'label' => 'child'])->execute();
        $db->createCommand()->insert('unicode_table', ['name' => 'müller'])->execute();
    }

    /** job_host_summary as m000026 created it, with $options. */
    private function createHostSummaries(Connection $db, string $options): void
    {
        $db->createCommand(
            'CREATE TABLE job_host_summary (id INT AUTO_INCREMENT PRIMARY KEY, job_id INT UNSIGNED NOT NULL, host VARCHAR(255) NOT NULL,'
            . ' ok INT NOT NULL DEFAULT 0, failed INT NOT NULL DEFAULT 0, created_at INT NOT NULL DEFAULT 0,'
            . ' UNIQUE KEY uq_job_host_summary (job_id, host), KEY idx_job_host_summary_host (host))' . $options
        )->execute();
    }

    /**
     * @return array{table: string, host: string, nullable: string, type: string}
     */
    private function hostColumn(Connection $db): array
    {
        $row = $db->createCommand(
            'SELECT t.TABLE_COLLATION AS `table`, c.COLLATION_NAME AS host, c.IS_NULLABLE AS nullable, c.COLUMN_TYPE AS type'
            . ' FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME'
            . ' WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = :table AND c.COLUMN_NAME = :column',
            [':table' => 'job_host_summary', ':column' => 'host']
        )->queryOne();

        return [
            'table' => (string)$row['table'],
            'host' => (string)$row['host'],
            'nullable' => (string)$row['nullable'],
            'type' => (string)$row['type'],
        ];
    }

    private function assertIllegalMix(Connection $db): void
    {
        try {
            $db->createCommand('SELECT COUNT(*) FROM plain p JOIN unicode_table u ON p.name = u.name')->queryScalar();
            $this->fail('A join of a general_ci and a unicode_ci column fails before the migration.');
        } catch (\yii\db\Exception $e) {
            $this->assertStringContainsString('Illegal mix of collations', $e->getMessage());
        }
    }

    private function knowsUca1400(Connection $db): bool
    {
        try {
            $db->createCommand("SELECT _utf8mb4'a' COLLATE " . self::UCA1400)->queryScalar();
        } catch (\yii\db\Exception) {
            return false;
        }

        return true;
    }

    private function databaseDefault(Connection $db): string
    {
        return (string)$db->createCommand('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->queryScalar();
    }

    private function migration(Connection $db): \m000098_000000_unify_collation
    {
        return new \m000098_000000_unify_collation(['db' => $db, 'compact' => true]);
    }

    /** Runs up(), asserts what it returned, and gives what it printed. */
    private function up(Connection $db, bool $expected): string
    {
        ob_start();
        try {
            $this->assertSame($expected, $this->migration($db)->up());
        } finally {
            $output = (string)ob_get_clean();
        }

        return $output;
    }

    /**
     * A connection to a freshly created, empty scratch database whose
     * default is utf8mb4_general_ci; skips the test when the database user
     * may not create it.
     */
    private function scratchDatabase(): Connection
    {
        $server = $this->serverConnection();
        try {
            $server->createCommand('DROP DATABASE IF EXISTS ' . self::SCRATCH_DB)->execute();
            $server->createCommand('CREATE DATABASE ' . self::SCRATCH_DB . ' CHARACTER SET utf8mb4 COLLATE ' . self::GENERAL)->execute();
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
