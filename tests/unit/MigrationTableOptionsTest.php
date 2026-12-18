<?php

declare(strict_types=1);

namespace app\tests\unit;

use app\components\TableOptions;
use PHPUnit\Framework\TestCase;

/**
 * Every table a migration creates names its collation:
 * `$this->createTable($table, $columns, TableOptions::UTF8MB4_UNICODE_CI)`.
 *
 * Regression: nine migrations created their tables without table options
 * (twelve tables remain of them; m000060 dropped the thirteenth), so they
 * took the default of their database, which the server chose:
 * utf8mb4_unicode_ci with the my.cnf of the development stack and the
 * deploy role, utf8mb4_general_ci on a MariaDB 10.11 and
 * utf8mb4_uca1400_ai_ci on a 12.3 without it, as docker-compose.prebuilt.yml
 * ran them up to 2.17.2; a comparison of their strings with those of the
 * other tables failed with "Illegal mix of collations".
 * m000098_000000_unify_collation converted them; the test database is
 * created with utf8mb4_unicode_ci, so SchemaCollationTest cannot see an
 * option-less table, and this test keeps them out of new migrations: every
 * createTable() call, on an object or as `parent::`, `static::` or
 * `self::`, passes the TableOptions constant, and every text that creates
 * a table (CREATE TABLE in SQL of its own) has COLLATE utf8mb4_unicode_ci
 * or the constant in its table options, after the column list (a copy,
 * CREATE TABLE … LIKE, takes its source's). A table option or SQL text that
 * reaches the call through a variable, a constant or a method of its own is
 * not read: look at those by hand (rawCreateTablesWithoutTheCollation()
 * lists what else the scan of the texts does not read).
 *
 * A text of a migration that names a character set names
 * utf8mb4_unicode_ci too: on MariaDB 11.2 and later `CHARACTER SET utf8mb4`
 * without COLLATE takes the collation of the server's
 * character_set_collations (utf8mb4_uca1400_ai_ci by default), even where
 * collation_server is utf8mb4_unicode_ci. A column that holds a
 * case-sensitive identifier which a lookup or a unique key compares names
 * `COLLATE utf8mb4_bin` without a character set and goes on
 * TableOptions::BINARY_COLUMNS with its reason (SchemaCollationTest).
 */
class MigrationTableOptionsTest extends TestCase
{
    private const CONSTANT = 'TableOptions::UTF8MB4_UNICODE_CI';

    private const QUALIFIED = '\app\components\TableOptions::UTF8MB4_UNICODE_CI';

    private const IMPORT = 'app\components\TableOptions';

    /** CREATE TABLE, CREATE TEMPORARY TABLE, CREATE OR REPLACE TABLE. */
    private const CREATE_TABLE_SQL = 'CREATE\s+(?:OR\s+REPLACE\s+)?(?:TEMPORARY\s+)?TABLE';

    /** A text that creates a table. */
    private const CREATE_TABLE = '/\b' . self::CREATE_TABLE_SQL . '\b/i';

    /** Where a statement of a text ends or the next one starts: a `;` or CREATE TABLE, kept by the split. */
    private const STATEMENT_BOUNDARY = '/(;|\b' . self::CREATE_TABLE_SQL . '\b)/i';

    /** A copy of a table, `CREATE TABLE [IF NOT EXISTS] <name> LIKE <source>` or `… (LIKE <source>)`. */
    private const COPIES_A_TABLE = '/^' . self::CREATE_TABLE_SQL . '\s+(?:IF\s+NOT\s+EXISTS\s+)?[^\s(]*(?:\s+|\s*\(\s*)LIKE\b/i';

    /** The collation as a table option: `COLLATE utf8mb4_unicode_ci` or `COLLATE=utf8mb4_unicode_ci`. */
    private const COLLATE_OPTION = '/\bCOLLATE\s*=?\s*' . TableOptions::COLLATION . '\b/i';

    /**
     * The migrations whose texts may name CREATE TABLE without the collation
     * in its table options (a message, for one), with the reason. Empty: no
     * migration needs it so far.
     *
     * @var array<string, string>
     */
    private const TEXT_ALLOWED = [];

    /** The last migration whose createTable() calls may pass something else; it converts their tables. */
    private const CONVERTED_BY = 'm000098_000000_unify_collation';

    private const WITHOUT_OPTIONS = 'creates its tables without table options, in the default of the database; m000098_000000_unify_collation converts them';

    private const OWN_OPTIONS = 'passes options of its own that name utf8mb4_unicode_ci (a variable or a constant that this scan does not read)';

    /**
     * The migrations up to CONVERTED_BY whose createTable() calls pass
     * something else than the TableOptions constant, with the reason.
     */
    private const ALLOWED = [
        'm000001_000000_create_rbac_tables' => self::OWN_OPTIONS,
        'm000002_000000_create_users_table' => self::OWN_OPTIONS,
        'm000003_000000_create_projects_table' => self::OWN_OPTIONS,
        'm000004_000000_create_inventories_table' => self::OWN_OPTIONS,
        'm000005_000000_create_credentials_table' => self::OWN_OPTIONS,
        'm000006_000000_create_job_templates_table' => self::OWN_OPTIONS,
        'm000007_000000_create_jobs_table' => self::OWN_OPTIONS,
        'm000008_000000_create_job_logs_table' => self::OWN_OPTIONS,
        'm000009_000000_create_audit_logs_table' => self::OWN_OPTIONS,
        'm000012_000000_create_api_tokens_table' => self::OWN_OPTIONS,
        'm000013_000000_create_schedules_table' => self::OWN_OPTIONS,
        'm000014_000000_create_webhooks_table' => self::OWN_OPTIONS,
        'm000016_000000_create_teams_table' => self::OWN_OPTIONS,
        'm000018_000000_create_job_tasks_table' => self::WITHOUT_OPTIONS,
        'm000021_000000_create_runner_groups_table' => self::OWN_OPTIONS,
        'm000022_000000_create_runners_table' => self::OWN_OPTIONS,
        'm000026_000000_add_job_host_summary' => self::WITHOUT_OPTIONS,
        'm000032_000000_create_job_artifact_table' => self::WITHOUT_OPTIONS,
        'm000044_000000_create_notification_template' => self::WITHOUT_OPTIONS,
        'm000045_000000_create_job_template_notification' => self::WITHOUT_OPTIONS,
        'm000050_000000_create_approval_tables' => self::WITHOUT_OPTIONS,
        'm000053_000000_create_workflow_template_tables' => self::WITHOUT_OPTIONS,
        'm000054_000000_create_workflow_job_tables' => self::WITHOUT_OPTIONS,
        'm000068_000000_create_job_template_credential_pivot' => self::WITHOUT_OPTIONS,
        'm000072_000000_add_project_sync_observability' => self::OWN_OPTIONS,
        'm000076_000000_add_vault_scan' => self::OWN_OPTIONS,
        'm000091_000000_notification_delivery_and_options' => self::OWN_OPTIONS,
    ];

    public function testEveryCreateTableOfAMigrationPassesTheTableOptions(): void
    {
        $offenders = [];
        foreach ($this->migrationFiles() as $name => $path) {
            $lines = self::callsWithoutTableOptions((string)file_get_contents($path));
            if ($lines !== [] && !array_key_exists($name, self::ALLOWED)) {
                $offenders[] = $name . '.php:' . implode(',', $lines);
            }
        }
        $this->assertSame(
            [],
            $offenders,
            'createTable() without ' . self::CONSTANT . ' (use ' . self::IMPORT . '): such a table takes the default of the database, which differs between installations'
        );
    }

    public function testTheAllowedMigrationsAreOldAndStillPassSomethingElse(): void
    {
        $files = $this->migrationFiles();
        foreach (array_keys(self::ALLOWED) as $name) {
            $this->assertArrayHasKey($name, $files, "{$name} exists");
            $this->assertLessThanOrEqual(0, strcmp($name, self::CONVERTED_BY), "{$name}: only migrations up to " . self::CONVERTED_BY . ' may pass something else');
            $this->assertNotSame([], self::callsWithoutTableOptions((string)file_get_contents($files[$name])), "{$name} needs no entry");
        }
    }

    public function testEveryCreateTableInTheTextOfAMigrationNamesTheCollation(): void
    {
        $codes = array_map(static fn (string $path): string => (string)file_get_contents($path), $this->migrationFiles());

        $this->assertSame(
            [],
            self::textOffenders($codes, self::TEXT_ALLOWED),
            'CREATE TABLE in the text of a migration without COLLATE ' . TableOptions::COLLATION . ' or ' . self::CONSTANT . ' in its table options, after the column list: such a table takes the default of the database, which differs between installations (a text that is no DDL goes into TEXT_ALLOWED with its reason)'
        );
        $this->assertSame([], self::needlessEntries($codes, self::TEXT_ALLOWED), 'TEXT_ALLOWED names a migration that is gone or needs no entry');
    }

    /**
     * Regression (second review of the MariaDB 12.3 move): the scan of the
     * texts had no list of exceptions, so a text that is no DDL, such as a
     * message, could pass only with a utf8mb4_unicode_ci of its own.
     */
    public function testTheTextScanSkipsTheAllowedMigrationsAndReportsNeedlessEntries(): void
    {
        $codes = [
            'm1' => "<?php\nthrow new \\RuntimeException('CREATE TABLE failed');",
            'm2' => "<?php\n\$this->execute('CREATE TABLE t (a INT) ' . \\app\\components\\TableOptions::UTF8MB4_UNICODE_CI);",
        ];

        $this->assertSame(['m1.php:2'], self::textOffenders($codes, []), 'a message that names CREATE TABLE');
        $this->assertSame([], self::textOffenders($codes, ['m1' => 'a message']), 'an allowed migration');
        $this->assertSame([], self::needlessEntries($codes, ['m1' => 'a message']));
        $this->assertSame(['m2', 'm3'], self::needlessEntries($codes, ['m1' => 'a message', 'm2' => 'names the collation', 'm3' => 'is gone']));
    }

    public function testNoMigrationNamesACharacterSetWithoutTheCollation(): void
    {
        $offenders = [];
        foreach ($this->migrationFiles() as $name => $path) {
            foreach (\PhpToken::tokenize((string)file_get_contents($path)) as $token) {
                if (self::isText($token) && self::namesACharsetWithoutTheCollation($token->text)) {
                    $offenders[] = $name . '.php:' . $token->line . ' ' . $token->text;
                }
            }
        }
        $this->assertSame([], $offenders, 'a character set without COLLATE ' . TableOptions::COLLATION);
    }

    public function testTheOptionsNameTheCollation(): void
    {
        $this->assertSame('CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB', TableOptions::UTF8MB4_UNICODE_CI);
        $this->assertFalse(self::namesACharsetWithoutTheCollation(TableOptions::UTF8MB4_UNICODE_CI));
        $this->assertSame('utf8mb4_bin', TableOptions::BINARY_COLLATION, 'the collation that compares byte by byte');
    }

    public function testTheScanFindsEveryCallWithoutTheConstant(): void
    {
        $columns = "['id' => \$this->primaryKey()->unsigned(), 'name' => \$this->string(64)->notNull()->defaultValue('a,b'), 'meta' => \$this->json()]";
        $imported = "<?php\nuse app\\components\\TableOptions;\n";

        $this->assertSame([4], self::callsWithoutTableOptions($imported . "\n\$this->createTable('{{%a}}', {$columns});"), 'no options');
        $this->assertSame([4], self::callsWithoutTableOptions($imported . "\n\$this->createTable('{{%a}}', {$columns}, 'ENGINE=InnoDB');"), 'other options');
        $this->assertSame([2], self::callsWithoutTableOptions("<?php\n\$this->createTable('a', {$columns}, TableOptions::UTF8MB4_UNICODE_CI);"), 'the constant without its import is another class');
        $this->assertSame([2], self::callsWithoutTableOptions("<?php\n\$db->createCommand()->createTable('a', {$columns})->execute();"), 'a command builds it too');
        $this->assertSame([2], self::callsWithoutTableOptions("<?php\n\$this->createTable('a', {$columns}, TableOptions::UTF8MB4_UNICODE_CI . ' ROW_FORMAT=DYNAMIC');"), 'only the constant itself');

        $this->assertSame([], self::callsWithoutTableOptions($imported . "\$this->createTable('{{%a}}', {$columns}, TableOptions::UTF8MB4_UNICODE_CI);"));
        $this->assertSame([], self::callsWithoutTableOptions($imported . "\$this->createTable(\n    '{{%a}}',\n    {$columns},\n    TableOptions::UTF8MB4_UNICODE_CI,\n);"), 'a trailing comma');
        $this->assertSame([], self::callsWithoutTableOptions("<?php\n\$this->createTable('a', {$columns}, \\app\\components\\TableOptions::UTF8MB4_UNICODE_CI);"), 'the qualified name');
        $this->assertSame([], self::callsWithoutTableOptions("<?php\nclass A { public function createTable(\$t, \$c) {} }"), 'a declaration is no call');
    }

    /**
     * Regression (review of the MariaDB 12.3 move): a static call of the
     * migration's createTable() was no call to the scan, which read only
     * `->createTable(`.
     */
    public function testTheScanFindsAStaticCallWithoutTheConstant(): void
    {
        $imported = "<?php\nuse app\\components\\TableOptions;\n";
        foreach (['parent', 'static', 'self'] as $class) {
            $this->assertSame([3], self::callsWithoutTableOptions($imported . "{$class}::createTable('{{%a}}', ['id' => 'pk']);"), "{$class}:: without options");
            $this->assertSame([3], self::callsWithoutTableOptions($imported . "{$class}::createTable('{{%a}}', ['id' => 'pk'], 'ENGINE=InnoDB');"), "{$class}:: with other options");
            $this->assertSame([], self::callsWithoutTableOptions($imported . "{$class}::createTable('{{%a}}', ['id' => 'pk'], TableOptions::UTF8MB4_UNICODE_CI);"), "{$class}:: with the constant");
        }
    }

    /**
     * Regression (review of the MariaDB 12.3 move): a table that a migration
     * creates with its own SQL passed both guards. It takes the default of
     * the database like a createTable() call without options, and the
     * test database's default is utf8mb4_unicode_ci, so SchemaCollationTest
     * cannot see it.
     */
    public function testTheScanFindsACreateTableInTheTextWithoutTheCollation(): void
    {
        $imported = "<?php\nuse app\\components\\TableOptions;\n";

        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE {{%x}} (id INT PRIMARY KEY, name VARCHAR(64)) ENGINE=InnoDB');"), 'no options');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->db->createCommand(\"CREATE TABLE {\$table} (id INT) DEFAULT CHARSET=utf8mb4\")->execute();"), 'a character set alone, in an interpolated text');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('create temporary table t (a int)');"), 'any case, a temporary table');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE OR REPLACE TABLE t (a INT) COLLATE utf8mb4_general_ci');"), 'another collation');
        $this->assertSame([4], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute(<<<SQL\n    CREATE TABLE t (a INT) ENGINE=InnoDB\n    SQL);"), 'a heredoc');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a INT)');\n\$x = 'utf8mb4_unicode_ci';"), 'the collation of the next statement does not count');
        $this->assertSame([2], self::rawCreateTablesWithoutTheCollation("<?php\n\$this->execute('CREATE TABLE t (a INT) ' . TableOptions::UTF8MB4_UNICODE_CI);"), 'the constant without its import is another class');

        $this->assertSame([], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a INT) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');"));
        $this->assertSame([], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE ' . \$t . ' (a INT) ' . TableOptions::UTF8MB4_UNICODE_CI);"), 'the constant');
        $this->assertSame([], self::rawCreateTablesWithoutTheCollation("<?php\n\$this->execute('CREATE TABLE t (a INT) ' . \\app\\components\\TableOptions::UTF8MB4_UNICODE_CI);"), 'the qualified name');
        $this->assertSame([], self::rawCreateTablesWithoutTheCollation($imported . "// CREATE TABLE t (a INT)\n\$this->createTable('t', [], TableOptions::UTF8MB4_UNICODE_CI);"), 'a comment is no text of the code');
    }

    /**
     * Regression (second review of the MariaDB 12.3 move): the scan took any
     * utf8mb4_unicode_ci up to the next `;` of the code, so a column's
     * COLLATE passed a table whose default (and every other column) takes
     * the default of the database, and so did a list of statements with no
     * `;` between them, through the collation of the last one.
     */
    public function testTheScanReadsTheTableOptionsOfEachStatement(): void
    {
        $imported = "<?php\nuse app\\components\\TableOptions;\n";

        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a VARCHAR(5) COLLATE utf8mb4_unicode_ci, b VARCHAR(5)) ENGINE=InnoDB');"), 'the COLLATE of a column');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a VARCHAR(5) COLLATE=utf8mb4_unicode_ci)');"), 'the COLLATE of a column, written with =');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "foreach (['CREATE TABLE a (x VARCHAR(5))', 'CREATE TABLE b (y INT) COLLATE utf8mb4_unicode_ci'] as \$sql) {\n    \$this->execute(\$sql);\n}"), 'a list of statements');
        $this->assertSame([4, 5], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute(<<<SQL\n    CREATE TABLE a (x INT) ENGINE=InnoDB;\n    CREATE TABLE b (y INT) ENGINE=InnoDB;\n    CREATE TABLE c (z INT) COLLATE utf8mb4_unicode_ci;\n    SQL);"), 'statements of one text, each on its line');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a INT) COMMENT \"utf8mb4_unicode_ci\"');"), 'the name in another option');
        $this->assertSame([3], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a INT COLLATE utf8mb4_unicode_ci');"), 'a column list that does not end');

        $this->assertSame([], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t (a VARCHAR(5) COLLATE utf8mb4_general_ci) DEFAULT COLLATE=utf8mb4_unicode_ci');"), 'the table option, written with =');
        $this->assertSame([], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE t ENGINE=InnoDB COLLATE utf8mb4_unicode_ci AS SELECT a FROM b');"), 'no column list: the options before the SELECT');
        $this->assertSame([], self::rawCreateTablesWithoutTheCollation($imported . "\$this->execute('CREATE TABLE ' . \$t . ' (' . \$columns . ') ' . TableOptions::UTF8MB4_UNICODE_CI);"), 'the column list in a variable, the constant after it');
    }

    /**
     * Regression (second review of the MariaDB 12.3 move): the scan reported
     * a copy of a table, which takes the collation of its source and no
     * table options.
     */
    public function testTheScanSkipsACopyOfATable(): void
    {
        $code = "<?php\n\$this->execute('%s');";

        foreach (['CREATE TABLE t2 LIKE t1', 'create table if not exists `t2` like `t1`', 'CREATE TABLE t2 (LIKE t1)', 'CREATE TEMPORARY TABLE t2 LIKE t1'] as $sql) {
            $this->assertSame([], self::rawCreateTablesWithoutTheCollation(sprintf($code, $sql)), $sql);
        }
        $this->assertSame([2], self::rawCreateTablesWithoutTheCollation(sprintf($code, "CREATE TABLE t (a VARCHAR(5) COMMENT \"like\")")), 'LIKE that does not follow the name');
        // Regression (second verification): a name that ends in "like" is no copy.
        foreach (['CREATE TABLE {{%post_like}} (id INT, name VARCHAR(64)) ENGINE=InnoDB', 'CREATE TABLE dislike (a INT)', 'CREATE TABLE `like` (a INT)', 'CREATE TABLE IF NOT EXISTS user_like (a INT)'] as $sql) {
            $this->assertSame([2], self::rawCreateTablesWithoutTheCollation(sprintf($code, $sql)), $sql);
        }
        $this->assertSame([2], self::rawCreateTablesWithoutTheCollation("<?php\n\$this->execute('CREATE TABLE ' . \$copy . ' LIKE t1; CREATE TABLE t3 (a INT)');"), 'the statement after a copy');
    }

    public function testTheTextScanFindsACharsetWithoutTheCollation(): void
    {
        $this->assertTrue(self::namesACharsetWithoutTheCollation("'VARCHAR(64) CHARACTER SET utf8mb4 NULL'"));
        $this->assertTrue(self::namesACharsetWithoutTheCollation("'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'"));
        $this->assertTrue(self::namesACharsetWithoutTheCollation("'character  set utf8mb4 collate utf8mb4_general_ci'"));
        $this->assertFalse(self::namesACharsetWithoutTheCollation("'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'"));
        $this->assertFalse(self::namesACharsetWithoutTheCollation("'the charset_name of a column'"));
    }

    /**
     * The migrations by name, in their order.
     *
     * @return array<string, string>
     */
    private function migrationFiles(): array
    {
        $files = [];
        foreach (glob(dirname(__DIR__, 2) . '/migrations/m*.php') ?: [] as $path) {
            $files[basename($path, '.php')] = $path;
        }
        ksort($files);
        $this->assertArrayHasKey(self::CONVERTED_BY, $files);

        return $files;
    }

    /**
     * The lines of the createTable() calls in $code whose third argument is
     * not the TableOptions constant.
     *
     * @return list<int>
     */
    private static function callsWithoutTableOptions(string $code): array
    {
        $tokens = self::significantTokens($code);
        $accepted = self::acceptedOptions($tokens);
        $lines = [];
        foreach ($tokens as $i => $token) {
            if (!self::isCreateTableCall($tokens, $i)) {
                continue;
            }
            $arguments = self::arguments($tokens, $i + 1);
            if (!in_array($arguments[2] ?? '', $accepted, true)) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    /**
     * "<migration>.php:<line>" of every CREATE TABLE statement in the texts
     * of $codes (migration => code) without the collation in its table
     * options, but for the migrations of $allowed.
     *
     * @param array<string, string> $codes
     * @param array<string, string> $allowed
     * @return list<string>
     */
    private static function textOffenders(array $codes, array $allowed): array
    {
        $offenders = [];
        foreach ($codes as $name => $code) {
            if (array_key_exists($name, $allowed)) {
                continue;
            }
            foreach (self::rawCreateTablesWithoutTheCollation($code) as $line) {
                $offenders[] = $name . '.php:' . $line;
            }
        }

        return $offenders;
    }

    /**
     * The migrations of $allowed that are not in $codes or whose texts
     * create no table without the collation.
     *
     * @param array<string, string> $codes
     * @param array<string, string> $allowed
     * @return list<string>
     */
    private static function needlessEntries(array $codes, array $allowed): array
    {
        $needless = [];
        foreach (array_keys($allowed) as $name) {
            if (!isset($codes[$name]) || self::rawCreateTablesWithoutTheCollation($codes[$name]) === []) {
                $needless[] = $name;
            }
        }

        return $needless;
    }

    /**
     * The lines of the CREATE TABLE statements in the texts of $code whose
     * table options do not name utf8mb4_unicode_ci (COLLATE, with or without
     * `=`, or the TableOptions constant), but for a copy of a table
     * (`CREATE TABLE <name> LIKE …`), which takes the collation of its
     * source and no table options.
     *
     * The table options are the text after the first parenthesised group of
     * the statement, the column list; a statement without one (CREATE TABLE
     * … SELECT) is read whole. What this scan does not read, to look at by
     * hand: CREATE TABLE split over two texts, a `(` or `)` inside an SQL
     * string or comment of the column list, a `;` inside an SQL string, and
     * table options or SQL that reach the call through a variable, a
     * constant other than TableOptions or a method of its own (each is a
     * blank of the statement). A text that names CREATE TABLE without being
     * DDL, such as a message, is reported: TEXT_ALLOWED takes its migration.
     *
     * @return list<int>
     */
    private static function rawCreateTablesWithoutTheCollation(string $code): array
    {
        $lines = [];
        foreach (self::createTableStatements($code) as ['line' => $line, 'sql' => $sql]) {
            if (preg_match(self::COPIES_A_TABLE, $sql) !== 1 && preg_match(self::COLLATE_OPTION, self::tableOptionsOf($sql)) !== 1) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The CREATE TABLE statements of the texts in $code, each with the line
     * it starts on. A statement starts at CREATE TABLE in a text and ends at
     * the next `;` of the code or of a text, or at the next CREATE TABLE. It
     * holds the texts up to there, the value of the TableOptions constant in
     * its place and a blank for every other token.
     *
     * @return list<array{line: int, sql: string}>
     */
    private static function createTableStatements(string $code): array
    {
        $tokens = self::significantTokens($code);
        $accepted = self::acceptedOptions($tokens);
        $statements = [];
        $open = null;
        foreach (array_keys($tokens) as $i) {
            foreach (self::sqlPieces($tokens, $i, $accepted) as ['line' => $line, 'sql' => $piece]) {
                $starts = preg_match(self::CREATE_TABLE, $piece) === 1;
                if ($open !== null && ($starts || $piece === ';')) {
                    $statements[] = $open;
                    $open = null;
                }
                if ($starts) {
                    $open = ['line' => $line, 'sql' => $piece];
                } elseif ($open !== null) {
                    $open['sql'] .= $piece;
                }
            }
        }
        if ($open !== null) {
            $statements[] = $open;
        }

        return $statements;
    }

    /**
     * What the token at $at adds to the SQL, each piece with its line: a
     * text split at every `;` and CREATE TABLE (which are pieces of their
     * own), a `;` of the code, the value of the TableOptions constant, or a
     * blank.
     *
     * @param list<\PhpToken> $tokens
     * @param list<string> $accepted
     * @return list<array{line: int, sql: string}>
     */
    private static function sqlPieces(array $tokens, int $at, array $accepted): array
    {
        $token = $tokens[$at];
        $constant = $token->text . '::' . ($tokens[$at + 2]->text ?? '');
        if (($tokens[$at + 1] ?? null)?->is(T_DOUBLE_COLON) && in_array($constant, $accepted, true)) {
            return [['line' => $token->line, 'sql' => ' ' . TableOptions::UTF8MB4_UNICODE_CI . ' ']];
        }
        if (!self::isText($token)) {
            return [['line' => $token->line, 'sql' => $token->text === ';' ? ';' : ' ']];
        }
        $text = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : $token->text;
        $pieces = [];
        foreach (preg_split(self::STATEMENT_BOUNDARY, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$piece, $offset]) {
            $pieces[] = ['line' => $token->line + substr_count(substr($text, 0, $offset), "\n"), 'sql' => $piece];
        }

        return $pieces;
    }

    /**
     * The text after the first parenthesised group of $sql (the column
     * list): its table options; all of $sql without one, '' where it does
     * not end.
     */
    private static function tableOptionsOf(string $sql): string
    {
        $open = strpos($sql, '(');
        if ($open === false) {
            return $sql;
        }
        $depth = 0;
        for ($i = $open, $length = strlen($sql); $i < $length; $i++) {
            $depth += match ($sql[$i]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return substr($sql, $i + 1);
            }
        }

        return '';
    }

    private static function isText(\PhpToken $token): bool
    {
        return $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]);
    }

    /**
     * The tokens of $code without whitespace and comments.
     *
     * @return list<\PhpToken>
     */
    private static function significantTokens(string $code): array
    {
        return array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t): bool => !$t->isIgnorable()));
    }

    /**
     * The names of the TableOptions constant that $tokens may use: the
     * qualified one, and the short one where the code imports the class.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private static function acceptedOptions(array $tokens): array
    {
        return self::importsTableOptions($tokens) ? [self::QUALIFIED, self::CONSTANT] : [self::QUALIFIED];
    }

    /**
     * A call of createTable() on an object (`->`, `?->`) or a class
     * (`parent::`, `static::`, `self::`).
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isCreateTableCall(array $tokens, int $at): bool
    {
        return $tokens[$at]->text === 'createTable'
            && isset($tokens[$at - 1]) && $tokens[$at - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
            && ($tokens[$at + 1]->text ?? '') === '(';
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function importsTableOptions(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            if ($token->is(T_USE) && $next !== null && ltrim($next->text, '\\') === self::IMPORT && ($tokens[$i + 2]->text ?? '') === ';') {
                return true;
            }
        }

        return false;
    }

    /**
     * The arguments of the call whose `(` is at $open, each as the text of
     * its tokens without whitespace and comments.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $depth = 0;
        $arguments = [];
        $current = '';
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $depth += self::depthChange($tokens[$i]);
            if ($depth === 0) {
                break;
            }
            if ($i === $open) {
                continue;
            }
            if ($depth === 1 && $tokens[$i]->text === ',') {
                $arguments[] = $current;
                $current = '';
                continue;
            }
            $current .= $tokens[$i]->text;
        }
        if ($current !== '') {
            $arguments[] = $current;
        }

        return $arguments;
    }

    private static function depthChange(\PhpToken $token): int
    {
        if (in_array($token->text, ['(', '[', '{'], true) || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
            return 1;
        }

        return in_array($token->text, [')', ']', '}'], true) ? -1 : 0;
    }

    private static function namesACharsetWithoutTheCollation(string $text): bool
    {
        return preg_match('/\bCHARSET\b|\bCHARACTER\s+SET\b/i', $text) === 1
            && !str_contains($text, TableOptions::COLLATION);
    }
}
