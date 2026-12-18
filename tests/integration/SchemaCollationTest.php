<?php

declare(strict_types=1);

namespace app\tests\integration;

use app\components\TableOptions;

/**
 * Every table and string column of the test database, and the database's
 * default, are utf8mb4 with utf8mb4_unicode_ci (TableOptions::COLLATION),
 * after every migration ran; the columns of TableOptions::BINARY_COLUMNS,
 * which hold case-sensitive identifiers, are utf8mb4_bin.
 *
 * Nine migrations created their tables without table options (twelve of
 * them remain), so their collation was the server's default:
 * utf8mb4_general_ci on a MariaDB 10.11 and utf8mb4_uca1400_ai_ci on a 12.3
 * without the my.cnf of the development stack, and a comparison of their
 * strings with those of the other tables failed with "Illegal mix of
 * collations" (m000098_000000_unify_collation converts them).
 *
 * What this test sees depends on the server it runs on, and the development
 * stack and the CI run the my.cnf of docker/mysql: the test database is
 * created with utf8mb4_unicode_ci, so a table without options passes here,
 * and the server's character-set-collations maps utf8mb4 to
 * utf8mb4_unicode_ci, so `CHARACTER SET utf8mb4` without COLLATE, of a
 * table or a column, passes here too, where a MariaDB 12.3 without that
 * option gives utf8mb4_uca1400_ai_ci. This test catches a migration that
 * names another collation or another character set, and one that changes
 * the database's default. Only the text scan of MigrationTableOptionsTest
 * keeps the other two out of new migrations, and only for what it reads in
 * the code of a migration: keep both.
 */
class SchemaCollationTest extends DbTestCase
{
    public function testTheDatabaseDefaultIsUtf8mb4UnicodeCi(): void
    {
        $row = \Yii::$app->db->createCommand(
            'SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation_name'
            . ' FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
        )->queryOne();
        $this->assertSame(
            ['charset' => TableOptions::CHARSET, 'collation_name' => TableOptions::COLLATION],
            $row,
            'a table created without options takes the database default'
        );
    }

    public function testEveryTableIsUtf8mb4UnicodeCi(): void
    {
        $tables = \Yii::$app->db->createCommand(
            'SELECT CONCAT(TABLE_NAME, \': \', TABLE_COLLATION) FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = :type AND TABLE_COLLATION <> :collation'
            . ' ORDER BY TABLE_NAME',
            [':type' => 'BASE TABLE', ':collation' => TableOptions::COLLATION]
        )->queryColumn();
        $this->assertSame([], $tables, 'tables with another collation than ' . TableOptions::COLLATION);
        $this->assertGreaterThan(
            30,
            (int)\Yii::$app->db->createCommand('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->queryScalar(),
            'the test database holds the migrated schema'
        );
    }

    public function testEveryStringColumnIsUtf8mb4UnicodeCiButTheBinaryOnes(): void
    {
        $columns = [];
        foreach ($this->stringColumns() as $column => $collation) {
            $expected = isset(TableOptions::BINARY_COLUMNS[$column]) ? TableOptions::BINARY_COLLATION : TableOptions::COLLATION;
            if ($collation !== $expected) {
                $columns[] = $column . ': ' . $collation . ' (expected ' . $expected . ')';
            }
        }
        $this->assertSame([], $columns, 'string columns with another collation than ' . TableOptions::COLLATION . ', or than ' . TableOptions::BINARY_COLLATION . ' for TableOptions::BINARY_COLUMNS');
    }

    /**
     * Regression (E2E rehearsal of the MariaDB 12.3 move): Ansible host
     * names are case-sensitive, and job_host_summary.host under
     * utf8mb4_unicode_ci merged the host summaries of Web01 and web01, or
     * straße and strasse, into one row. Every column of
     * TableOptions::BINARY_COLUMNS exists, and its table holds no other
     * string column: m000098_000000_unify_collation alters such a table
     * with a MODIFY of its binary columns instead of CONVERT TO, which
     * converts only those.
     */
    public function testTheBinaryColumnsExistAndAreTheOnlyStringColumnsOfTheirTables(): void
    {
        $columns = $this->stringColumns();
        $this->assertSame(['job_host_summary.host'], array_keys(TableOptions::BINARY_COLUMNS));
        foreach (array_keys(TableOptions::BINARY_COLUMNS) as $column) {
            $this->assertArrayHasKey($column, $columns, "{$column} is a string column of the schema");
            $table = strstr($column, '.', true);
            $others = array_filter(
                array_keys($columns),
                static fn (string $name): bool => str_starts_with($name, $table . '.') && !isset(TableOptions::BINARY_COLUMNS[$name])
            );
            $this->assertSame([], array_values($others), "{$table} holds no other string column");
        }
    }

    /**
     * The test database keeps Web01 and web01, café and cafe, and straße and
     * strasse apart in the unique key of a job's host summary.
     */
    public function testTheUniqueKeyOfTheHostSummariesComparesHostsExactly(): void
    {
        $user = $this->createUser();
        $template = $this->createJobTemplate(
            $this->createProject($user->id)->id,
            $this->createInventory($user->id)->id,
            $this->createRunnerGroup($user->id)->id,
            $user->id
        );
        $job = $this->createJob($template->id, $user->id);
        $rows = [];
        foreach (['Web01', 'web01', 'café', 'cafe', 'straße', 'strasse'] as $host) {
            $rows[] = [$job->id, $host, time()];
        }
        \Yii::$app->db->createCommand()->batchInsert('{{%job_host_summary}}', ['job_id', 'host', 'created_at'], $rows)->execute();

        $this->assertSame(
            ['Web01', 'cafe', 'café', 'strasse', 'straße', 'web01'],
            \Yii::$app->db->createCommand('SELECT host FROM {{%job_host_summary}} WHERE job_id = :job ORDER BY host', [':job' => $job->id])->queryColumn(),
            'six rows, in the order of their bytes'
        );
    }

    /**
     * Every string column of the test database, `table.column` => collation.
     *
     * @return array<string, string>
     */
    private function stringColumns(): array
    {
        $rows = \Yii::$app->db->createCommand(
            'SELECT CONCAT(TABLE_NAME, \'.\', COLUMN_NAME) AS name, COLLATION_NAME AS collation_name FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND COLLATION_NAME IS NOT NULL'
            . ' ORDER BY TABLE_NAME, ORDINAL_POSITION'
        )->queryAll();

        return array_column($rows, 'collation_name', 'name');
    }
}
