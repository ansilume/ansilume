<?php

declare(strict_types=1);

use yii\db\Command;
use yii\db\Connection;
use yii\db\Migration;
use yii\di\Instance;

/**
 * Every table of Ansilume's database, and the database's default, in
 * utf8mb4 with the collation utf8mb4_unicode_ci.
 *
 * Nine migrations created their tables without table options, of which
 * twelve remain (approval_*, job_artifact, job_host_summary, job_task,
 * job_template_credential, notification_template, workflow_*), and Yii
 * creates the migration table so too: such a table takes the default of
 * its database, which the server decided when it created the database.
 * With the my.cnf of the development stack and the deploy role that is
 * utf8mb4_unicode_ci, as the 26 tables with options have it; on a MariaDB
 * 10.11 without it, as docker-compose.prebuilt.yml ran it up to 2.17.2,
 * utf8mb4_general_ci, on a MariaDB 12.3 without it utf8mb4_uca1400_ai_ci,
 * and on MySQL 8 utf8mb4_0900_ai_ci. A comparison of a string column of
 * those tables with one of the others fails there with "Illegal mix of
 * collations", and a MariaDB update keeps the collations its tables have.
 * This converts the database's default and every base table of it that
 * has another collation, of its own or of a string column, whatever
 * created it; a table that has utf8mb4_unicode_ci throughout is not
 * touched. New tables name the collation (app\components\TableOptions,
 * MigrationTableOptionsTest).
 *
 * The columns of BINARY_COLUMNS hold case-sensitive identifiers and get
 * utf8mb4_bin, which compares them byte by byte: job_host_summary.host,
 * the Ansible host name of a job's host summary. Under utf8mb4_unicode_ci
 * (and utf8mb4_general_ci before) the lookup of JobCompletionService and
 * the unique key uq_job_host_summary took 'Web01' for 'web01', 'café' for
 * 'cafe' and 'straße' for 'strasse', so two hosts became one row with the
 * counts of both. It runs on every installation, whatever collation the
 * table had. Such a table is altered with its default and a MODIFY of each
 * binary column in one statement, never with CONVERT TO: CONVERT TO sets
 * every string column, a MODIFY of the same statement included, to
 * utf8mb4_unicode_ci on MariaDB 10.11 and 12.3 and on MySQL 8.4 (tried on
 * 2026-12-11), so the rows of 'strasse' and 'straße' would collide. A
 * table of BINARY_COLUMNS therefore holds no other string column
 * (SchemaCollationTest).
 *
 * Before it converts anything it checks every unique key with a string
 * column of the tables it converts: the collations count different strings
 * as equal ('ß' and 'ss' are equal under utf8mb4_unicode_ci, not under
 * utf8mb4_general_ci), and a key whose rows would collide would stop the
 * conversion halfway with a duplicate entry. It then fails with the table,
 * the key and a query that finds those rows with their primary keys, and
 * converts nothing. A key whose only changing columns go to utf8mb4_bin is
 * not checked: rows that are equal byte by byte were equal under every
 * collation before, so its unique key never held them.
 *
 * up()/down(), not safeUp(): DDL commits implicitly, so a transaction would
 * not undo a half-applied run. A run that stopped is retried at the next
 * container start and converts only what is left. Converting copies the
 * table: a large job_task or job_host_summary takes a while, so each table
 * is announced before and timed after it.
 */
class m000098_000000_unify_collation extends Migration
{
    public const CHARSET = 'utf8mb4';

    public const COLLATION = 'utf8mb4_unicode_ci';

    /** The clause of ALTER DATABASE; it names the collation, never the character set alone. */
    public const DATABASE_DEFAULT = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

    /** The clause of ALTER TABLE: the table's default and every string column. */
    public const CONVERT = 'CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

    public const DATABASE_CHANGED = '    > Database %s: default %s changed to utf8mb4_unicode_ci.';

    public const CONVERTING = '    > Converting table %s (%s) to utf8mb4_unicode_ci ...';

    /** The clause of ALTER TABLE for a table of BINARY_COLUMNS, before its MODIFY clauses. */
    public const TABLE_DEFAULT = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

    /** The collation of the columns that compare exactly. */
    public const BINARY_COLLATION = 'utf8mb4_bin';

    /**
     * The columns that hold case-sensitive identifiers, by table, each with
     * its full definition in utf8mb4_bin (as m000026 created it, NOT NULL).
     * Their tables hold no other string column. TableOptions::BINARY_COLUMNS
     * gives the reasons.
     */
    public const BINARY_COLUMNS = [
        '{{%job_host_summary}}' => ['host' => 'VARCHAR(255) COLLATE utf8mb4_bin NOT NULL'],
    ];

    public const CONVERTING_BINARY = '    > Converting table %s (%s): column %s to utf8mb4_bin (compared exactly), the rest to utf8mb4_unicode_ci ...';

    public const CONVERTED = '    > Converted table %s in %.1f s.';

    public const NOTHING_TO_CONVERT = '    > Every table is utf8mb4_unicode_ci already.';

    public const COLLISION = '    > Table %s cannot be converted to utf8mb4_unicode_ci: %d value(s) of its unique key %s belong to more than one row under that collation, so the conversion would fail with a duplicate entry. Find them, with the primary keys of their rows, with: %s; change or remove those rows, then run the migrations again. No table was converted.';

    public function up(): bool
    {
        $tables = $this->tablesToConvert();
        foreach (array_keys($tables) as $table) {
            if (!$this->convertsWithoutCollision((string)$table)) {
                return false;
            }
        }
        $this->convertDatabaseDefault();
        if ($tables === []) {
            echo self::NOTHING_TO_CONVERT . "\n";
        }
        foreach ($tables as $table => $collations) {
            $this->convert((string)$table, $collations);
        }

        return true;
    }

    public function down(): bool
    {
        // Nothing to restore: the collations before were those the server
        // happened to choose, and a release before this one runs on
        // utf8mb4_unicode_ci tables, as the development stack and the
        // deploy role always had them.
        return true;
    }

    /**
     * The base tables of the connection's database with another collation
     * than they should have, their own or one of a string column's, each
     * with those collations, in the order of their names: utf8mb4_unicode_ci
     * for the table and its string columns, utf8mb4_bin for the columns of
     * BINARY_COLUMNS.
     *
     * @return array<string, list<string>>
     */
    public function tablesToConvert(): array
    {
        $rows = $this->command(
            'SELECT t.TABLE_NAME AS table_name, NULL AS column_name, t.TABLE_COLLATION AS collation_name'
            . ' FROM information_schema.TABLES t'
            . ' WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = :type1'
            . ' UNION ALL'
            . ' SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLLATION_NAME'
            . ' FROM information_schema.COLUMNS c'
            . ' JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME'
            . ' WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = :type2 AND c.COLLATION_NAME IS NOT NULL'
            . ' ORDER BY 1, 3',
            [':type1' => 'BASE TABLE', ':type2' => 'BASE TABLE']
        )->queryAll();
        $binary = $this->binaryColumns();
        $tables = [];
        foreach ($rows as $row) {
            $table = (string)$row['table_name'];
            $collation = (string)$row['collation_name'];
            $target = isset($binary[$table][(string)$row['column_name']]) ? self::BINARY_COLLATION : self::COLLATION;
            if ($collation !== $target && !in_array($collation, $tables[$table] ?? [], true)) {
                $tables[$table][] = $collation;
            }
        }

        return $tables;
    }

    /**
     * The query that lists the values of a unique key that stand for more
     * than one row under the collations the conversion gives its columns
     * (utf8mb4_bin for a part with `binary`), with the primary keys of those
     * rows; NULLs are left out, as a unique key takes any number of them.
     *
     * @param list<array{column: string, length: int|null, string: bool, binary?: bool}> $parts
     * @param list<array{column: string, string: bool}> $primaryKey the parts of the table's primary key; none leaves the column out
     */
    public function collisionQuery(string $table, array $parts, array $primaryKey = []): string
    {
        $values = [];
        $conditions = [];
        foreach ($parts as $part) {
            $column = $this->quoteName($part['column']);
            $value = $part['length'] === null ? $column : 'LEFT(' . $column . ', ' . $part['length'] . ')';
            $collation = ($part['binary'] ?? false) ? self::BINARY_COLLATION : self::COLLATION;
            $values[] = $part['string'] ? 'CONVERT(' . $value . ' USING utf8mb4) COLLATE ' . $collation : $value;
            $conditions[] = $column . ' IS NOT NULL';
        }
        $grouped = implode(', ', $values);

        return 'SELECT ' . $grouped . ', COUNT(*) AS rows_with_this_value' . $this->primaryKeysColumn($primaryKey)
            . ' FROM ' . $this->quoteName($table)
            . ' WHERE ' . implode(' AND ', $conditions)
            . ' GROUP BY ' . $grouped
            . ' HAVING COUNT(*) > 1';
    }

    /**
     * The column of collisionQuery() that lists the primary keys of the rows
     * of a value, so that an operator can change or remove one of them:
     * `GROUP_CONCAT(`id` ORDER BY `id` SEPARATOR ', ') AS primary_keys`, the
     * parts of a primary key of several columns joined with '/'.
     *
     * @param list<array{column: string, string: bool}> $primaryKey
     */
    private function primaryKeysColumn(array $primaryKey): string
    {
        if ($primaryKey === []) {
            return '';
        }
        $parts = array_map(
            fn (array $part): string => $part['string']
                ? 'CONVERT(' . $this->quoteName($part['column']) . ' USING utf8mb4) COLLATE ' . self::BINARY_COLLATION
                : $this->quoteName($part['column']),
            $primaryKey
        );
        $key = count($parts) === 1 ? $parts[0] : "CONCAT_WS('/', " . implode(', ', $parts) . ')';

        return ', GROUP_CONCAT(' . $key . ' ORDER BY ' . $key . " SEPARATOR ', ') AS primary_keys";
    }

    /**
     * Whether $table has no unique key whose rows would collide under
     * utf8mb4_unicode_ci; prints COLLISION for the first one that has.
     */
    private function convertsWithoutCollision(string $table): bool
    {
        $keys = $this->uniqueKeys($table);
        $primaryKey = array_map(
            static fn (array $part): array => ['column' => $part['column'], 'string' => $part['string']],
            $keys['parts']['PRIMARY'] ?? []
        );
        foreach ($keys['changing'] as $key) {
            $query = $this->collisionQuery($table, $keys['parts'][$key], $primaryKey);
            $count = (int)$this->command('SELECT COUNT(*) FROM (' . $query . ') collisions')->queryScalar();
            if ($count > 0) {
                echo sprintf(self::COLLISION, $table, $count, $key, $query) . "\n";

                return false;
            }
        }

        return true;
    }

    /**
     * The unique keys of $table, each with its parts in their order, and
     * the names of those that can collide: a key with a string column that
     * changes to utf8mb4_unicode_ci. A key with a part that is no column
     * (MySQL's functional key parts) is never checked: its values cannot be
     * grouped by the columns.
     *
     * @return array{parts: array<array-key, list<array{column: string, length: int|null, string: bool, binary: bool}>>, changing: list<array-key>}
     */
    private function uniqueKeys(string $table): array
    {
        $rows = $this->command(
            'SELECT s.INDEX_NAME AS key_name, s.COLUMN_NAME AS column_name, s.SUB_PART AS sub_part, c.COLLATION_NAME AS collation_name'
            . ' FROM information_schema.STATISTICS s'
            . ' LEFT JOIN information_schema.COLUMNS c'
            . ' ON c.TABLE_SCHEMA = s.TABLE_SCHEMA AND c.TABLE_NAME = s.TABLE_NAME AND c.COLUMN_NAME = s.COLUMN_NAME'
            . ' WHERE s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = :table AND s.NON_UNIQUE = 0'
            . ' ORDER BY s.INDEX_NAME, s.SEQ_IN_INDEX',
            [':table' => $table]
        )->queryAll();
        $binary = $this->binaryColumns()[$table] ?? [];
        $parts = [];
        $changes = [];
        $complete = [];
        foreach ($rows as $row) {
            $key = (string)$row['key_name'];
            $column = (string)$row['column_name'];
            $collation = $row['collation_name'] === null ? null : (string)$row['collation_name'];
            $complete[$key] = ($complete[$key] ?? true) && $row['column_name'] !== null;
            $parts[$key][] = [
                'column' => $column,
                'length' => $row['sub_part'] === null ? null : (int)$row['sub_part'],
                'string' => $collation !== null,
                'binary' => isset($binary[$column]),
            ];
            $changes[$key] = ($changes[$key] ?? false) || ($collation !== null && !isset($binary[$column]) && $collation !== self::COLLATION);
        }

        return [
            'parts' => $parts,
            'changing' => array_keys(array_filter($changes, static fn (bool $changing, int|string $key): bool => $changing && $complete[$key], ARRAY_FILTER_USE_BOTH)),
        ];
    }

    /**
     * BINARY_COLUMNS by the names of their tables in this database.
     *
     * @return array<string, array<string, string>>
     */
    private function binaryColumns(): array
    {
        $schema = Instance::ensure($this->db, Connection::class)->getSchema();
        $columns = [];
        foreach (self::BINARY_COLUMNS as $table => $definitions) {
            $columns[$schema->getRawTableName($table)] = $definitions;
        }

        return $columns;
    }

    private function convertDatabaseDefault(): void
    {
        $row = $this->command(
            'SELECT SCHEMA_NAME AS name, DEFAULT_COLLATION_NAME AS collation_name'
            . ' FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
        )->queryOne();
        if ($row === false || (string)$row['collation_name'] === self::COLLATION) {
            return;
        }
        $this->command('ALTER DATABASE ' . $this->quoteName((string)$row['name']) . ' ' . self::DATABASE_DEFAULT)->execute();
        echo sprintf(self::DATABASE_CHANGED, (string)$row['name'], (string)$row['collation_name']) . "\n";
    }

    /**
     * @param list<string> $collations
     */
    private function convert(string $table, array $collations): void
    {
        $binary = $this->binaryColumns()[$table] ?? [];
        echo ($binary === []
            ? sprintf(self::CONVERTING, $table, implode(', ', $collations))
            : sprintf(self::CONVERTING_BINARY, $table, implode(', ', $collations), implode(', ', array_keys($binary)))) . "\n";
        $started = microtime(true);
        $this->command('ALTER TABLE ' . $this->quoteName($table) . ' ' . $this->alterClause($binary))->execute();
        echo sprintf(self::CONVERTED, $table, microtime(true) - $started) . "\n";
    }

    /**
     * CONVERT TO for a table without binary columns; for one with them its
     * default and a MODIFY of each, as CONVERT TO would override the MODIFY.
     *
     * @param array<string, string> $binary column => definition
     */
    private function alterClause(array $binary): string
    {
        if ($binary === []) {
            return self::CONVERT;
        }
        $clause = self::TABLE_DEFAULT;
        foreach ($binary as $column => $definition) {
            $clause .= ', MODIFY ' . $this->quoteName($column) . ' ' . $definition;
        }

        return $clause;
    }

    /**
     * @param array<string, string> $params
     */
    private function command(string $sql, array $params = []): Command
    {
        return Instance::ensure($this->db, Connection::class)->createCommand($sql, $params);
    }

    /**
     * A database, table or column name as one quoted identifier: unlike
     * quoteTableName() and quoteColumnName(), which split a name at its
     * dots, and quoteSimpleTableName(), which leaves a name with a backtick
     * unquoted, a dot and a backtick stay part of the name.
     */
    private function quoteName(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
