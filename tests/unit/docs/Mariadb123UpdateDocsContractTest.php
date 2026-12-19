<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\components\DbSessionSettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Contract: the update notes for MariaDB 12.3 (docs/updating.md), their
 * troubleshooting entries and the Rollback say what the move did when it
 * was run on 2026-12-10 on throwaway containers: MARIADB_AUTO_UPGRADE ran
 * mariadb-upgrade on the system tables at the first start of 12.3.4 on a
 * volume of 10.11.20 and kept the data; 10.11.20 on the upgraded volume
 * failed its own mariadb-upgrade (`FATAL ERROR: Upgrade failed`) and
 * restarted without end; 12.3 started again repaired it; a dump made on
 * 10.11 or on 12.3 went back into a new volume of 10.11 with the commands
 * the notes give, plain and with -f; the git way back
 * (`git checkout main -- docker-compose.yml docker/mysql/my.cnf` on the
 * tags v2.17.2, v2.17.1 and v2.14.0, with main's files of this release)
 * was run in a clone, and the next `git checkout main` takes both files
 * back. What `docker compose up -d` reports on the upgraded volume was run
 * on 2026-12-11 with the compose files of 2.17.2, the prebuilt images of
 * 2.17.2 and the deploy role's file rendered from its template of 2.17.2
 * (containers renamed): docker-compose.yml failed on the db after 11 to 21
 * seconds, and in six runs more with its db health check, restart policy
 * and depends_on after 11, 14, 14, 43, 49 and 70 seconds, as the restarts
 * of the db fell against the polls of Compose; it started none of the
 * services that wait for the db or for the app (Adminer needs the db),
 * while Redis, Mailpit and swagger-ui, which wait for neither, started.
 * The deploy role's failed after 27 seconds, and docker-compose.prebuilt.yml
 * warned of the optional db, started the app and failed on it after 69 and
 * 220 seconds,
 * once the app gave up waiting (nginx needs a healthy app).
 *
 * What the notes say about the code is read from it: the line tag of the
 * compose files and the deploy role and MARIADB_MIN_VERSION of
 * bin/diagnose, with the words diagnose prints; the backup of the
 * quickstart's update and its failure; the messages of the collation
 * migration; the statement that turns snapshot isolation off per session.
 * The next move of the line freezes the current-state bindings of this
 * test to the values of this section, as this move did to
 * Mariadb101120UpdateDocsContractTest. MariadbImageTest checks the image
 * of the three places and that every line has notes.
 */
final class Mariadb123UpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.17.2 or older: MariaDB 12.3';

    private const SECTION_ANCHOR = 'after-updating-from-2172-or-older-mariadb-123';

    private const UPDATING = 'docs/updating.md';

    private const TROUBLESHOOTING = 'docs/troubleshooting.md';

    private const DIAGNOSE = 'bin/diagnose';

    private const QUICKSTART = 'bin/quickstart';

    private const MIGRATION = 'm000098_000000_unify_collation';

    /** The troubleshooting entries of the move, with the anchors GitHub gives them. */
    private const ENTRIES = [
        '## The database does not start after going back: "FATAL ERROR: Upgrade failed"' => 'the-database-does-not-start-after-going-back-fatal-error-upgrade-failed',
        '## The app does not start: a table cannot be converted to the collation of the others' => 'the-app-does-not-start-a-table-cannot-be-converted-to-the-collation-of-the-others',
        '## A query fails with "Illegal mix of collations"' => 'a-query-fails-with-illegal-mix-of-collations',
        '## A server error with driver error 1020: "Record has changed since last read"' => 'a-server-error-with-driver-error-1020-record-has-changed-since-last-read',
        '## A backup is empty: "mysqldump: not found"' => 'a-backup-is-empty-mysqldump-not-found',
    ];

    /** The image of this move and the one it replaces. */
    private const IMAGE = 'mariadb:12.3';

    private const OLD_IMAGE = 'mariadb:10.11';

    /** What the first start of 12.3 on the volume of 10.11.20 logged (docker compose logs db). */
    private const UPGRADE_LOG = "```\n"
        . "[Note] [Entrypoint]: MariaDB upgrade information missing, assuming required\n"
        . "[Note] [Entrypoint]: Backing up system database to system_mysql_backup_unknown_version.sql.zst\n"
        . "[Note] [Entrypoint]: Starting mariadb-upgrade\n"
        . "The --upgrade-system-tables option was used, user tables won't be touched.\n"
        . "[Note] [Entrypoint]: Finished mariadb-upgrade\n"
        . '```';

    /** What MariaDB 10.11.20 logged on the volume that 12.3 upgraded, before it exited. */
    private const REFUSAL = "```\n"
        . "[ERROR] InnoDB: The change buffer is corrupted or has been removed on upgrade to MariaDB 11.0 or later\n"
        . "ERROR 1805 (HY000) at line 853: Column count of mysql.proc is wrong. Expected 21, found 22. The table is probably corrupted\n"
        . "FATAL ERROR: Upgrade failed\n"
        . '```';

    /** What `docker compose up -d` of docker-compose.prebuilt.yml warned while the db container could not start. */
    private const OPTIONAL_DEPENDENCY = '`optional dependency "db" failed to start: container ansilume_db is unhealthy`';

    /**
     * What `docker compose up -d` printed and ended with, exit code 1, for
     * each compose file of 2.17.2 on the volume that 12.3 upgraded.
     */
    private const COMPOSE_FAILURES = [
        '`docker compose up -d` fails with exit code 1.',
        'With `docker-compose.yml` it fails after ten seconds to a minute or more with `dependency failed to start: container ansilume_db is unhealthy`: Adminer (profile `internal-db`, which `.env` turns on) needs the database, and none of the services that wait for the database or for the app is started (`not started: condition "service_healthy" of service "db" not met`).',
        'With `docker-compose.prebuilt.yml`, whose services start without the database (`required: false`), it warns ' . self::OPTIONAL_DEPENDENCY . ', starts the app and the workers, and fails once the app gives up waiting for the database (`[entrypoint] ERROR: database not reachable after 60s` in `docker compose logs app`), after one to four minutes in the tests, with `dependency failed to start: container ansilume_app is unhealthy`: nginx needs a healthy app',
        'With the deploy role, whose services need the database (`condition: service_healthy`), starting the stack fails as with `docker-compose.yml`, with `dependency failed to start: container ansilume_db is unhealthy`, and the app does not start.',
    ];

    /** The way back to 10.11 from a backup, as it was run. */
    private const WAY_BACK = "```bash\n"
        . "docker compose stop\n"
        . "docker compose rm -sf db\n"
        . "docker volume rm ansilume_db_data\n"
        . "docker compose up -d --wait db\n"
        . DatabaseCommandsDocsContractTest::RESTORE . "\n"
        . "docker compose up -d\n"
        . '```';

    /** The same for an installation the quickstart made from source, whose .env names no compose file. */
    private const WAY_BACK_QUICKSTART_SOURCE = "```bash\n"
        . "docker compose -f docker-compose.prebuilt.yml stop\n"
        . "docker compose -f docker-compose.prebuilt.yml rm -sf db\n"
        . "docker volume rm ansilume_db_data\n"
        . "docker compose -f docker-compose.prebuilt.yml up -d --wait db\n"
        . "docker compose -f docker-compose.prebuilt.yml exec -T db sh -c 'mariadb -u\"\$MYSQL_USER\" -p\"\$MYSQL_PASSWORD\" \"\$MYSQL_DATABASE\"' < backup.sql\n"
        . "docker compose -f docker-compose.prebuilt.yml up -d\n"
        . '```';

    /** How a source installation started from docker-compose.yml keeps MariaDB 12.3 on the code of 2.17.2; the git part was run in a clone. */
    private const KEEP_FROM_SOURCE = "```bash\ngit checkout v2.17.2\ngit checkout main -- docker-compose.yml docker/mysql/my.cnf\ndocker compose up -d --build\n```";

    public function testTheSectionFollowsSingleUseTotpCodesAndRollsBack(): void
    {
        $this->assertUpdateSectionBetween(TotpSingleUseUpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, Redis812UpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, self::anchor(self::UPDATE_SECTION));
        $rollback = $this->flat(self::UPDATING, '## Rollback');
        foreach (
            [
                'To roll back from the update after 2.17.2 (MariaDB 12.3, and the migration `m000098`, which converts the tables to `utf8mb4_unicode_ci`), pin 2.17.2 and keep the compose file of the newer release: it needs nothing else, the migration needs no revert, and the database stays on MariaDB 12.3',
                '(a source installation started from `docker-compose.yml`, which builds its images: `git checkout v2.17.2`, then `git checkout main -- docker-compose.yml docker/mysql/my.cnf`)',
                'MariaDB 10.11, which the compose files of 2.17.2 and older run, cannot start on the data of 12.3 (`FATAL ERROR: Upgrade failed`) and comes back only from a backup.',
                '[After updating from 2.17.2 or older](#' . self::SECTION_ANCHOR . ')',
            ] as $needle
        ) {
            $this->assertMentions($needle, $rollback, 'the rollback');
        }
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (self::ENTRIES as $entry => $anchor) {
            $this->assertSame($anchor, self::anchor($entry));
            $this->assertMentions('(updating.md#' . self::SECTION_ANCHOR . ')', $this->flat(self::TROUBLESHOOTING, $entry), $entry);
        }
        $this->assertMentions('(troubleshooting.md#the-database-does-not-start-after-going-back-fatal-error-upgrade-failed)', $section, self::UPDATE_SECTION);
        $this->assertMentions('(troubleshooting.md#the-app-does-not-start-a-table-cannot-be-converted-to-the-collation-of-the-others)', $section, self::UPDATE_SECTION);
    }

    /**
     * The image the notes name is the one of the three places, the release
     * they name is the minimum of bin/diagnose, and the check is in the
     * words diagnose prints.
     */
    public function testTheNotesNameTheImageTheReleaseAndTheWordsOfDiagnose(): void
    {
        $minimum = $this->minimum();
        foreach (['docker-compose.yml', 'docker-compose.prebuilt.yml'] as $file) {
            $compose = Yaml::parseFile($this->root() . '/' . $file);
            $this->assertIsArray($compose);
            $this->assertSame(self::IMAGE, $compose['services']['db']['image'] ?? null, $file);
            $this->assertSame('ansilume_db', $compose['services']['db']['container_name'] ?? null, "the db container of {$file}, which the commands name");
            $this->assertSame('1', $compose['services']['db']['environment']['MARIADB_AUTO_UPGRADE'] ?? null, "{$file}: the first start upgrades the data directory");
            $this->assertContains('db_data:/var/lib/mysql', $compose['services']['db']['volumes'] ?? [], "{$file}: the volume the notes name");
        }
        $defaults = Yaml::parseFile($this->root() . '/deploy/roles/ansilume/defaults/main.yaml');
        $this->assertIsArray($defaults);
        $this->assertSame(self::IMAGE, $defaults['ansilume_db_image'] ?? null, 'the deploy role');
        $this->assertSame('ansilume', $defaults['ansilume_compose_project'] ?? null, 'the deploy role names its volume ansilume_db_data');
        $template = $this->read('deploy/roles/ansilume/templates/docker-compose.yaml');
        $this->assertStringContainsString('container_name: {{ ansilume_compose_project }}_db', $template, 'the container the notes name for the deploy role');
        $this->assertStringContainsString('MARIADB_AUTO_UPGRADE: "1"', $template, 'the deploy role upgrades the data directory too');
        $this->assertStringStartsWith('12.3.', $minimum, 'the minimum of diagnose is a release of the line of the notes');

        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'runs `' . self::IMAGE . '` instead of `' . self::OLD_IMAGE . '`.',
                'MariaDB 10.11 gets community support until 2028-02-16; 12.3 is a long-term support line, released on 2026-05-28, with community support until 2029-06-12',
                'The tag names the line, so every pull brings its newest release, ' . $minimum . ' now.',
                'only a backup made before the update goes back to 10.11.',
                'the deploy role names the container `<ansilume_compose_project>_db`',
                '`' . str_replace(['${version}', '${MARIADB_MIN_VERSION}'], $minimum, $this->diagnoseMessage('ok', 'MariaDB ${version} (service db)')) . '`',
                '`' . str_replace(['${version}', '${version%.*}', '${line}'], ['10.11.20', '10.11', '12.3'], $this->diagnoseProblem()) . '`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertStringContainsString(
            "```bash\ndocker compose exec db mariadb --version    # mariadb from {$minimum}-MariaDB, or newer\n"
                . "docker inspect -f '{{.State.Health.Status}}' ansilume_db    # healthy\n```",
            $this->section(self::UPDATING, self::UPDATE_SECTION)
        );
        $this->assertMatchesRegularExpression('/^MARIADB_LINE_NOTES="' . preg_quote(ltrim(self::UPDATE_SECTION, '# '), '/') . '"$/m', $this->read(self::DIAGNOSE), 'diagnose points to these notes');
    }

    /**
     * Back up first, by hand with the command of Before you update, or by
     * the quickstart's update, which names its file and stops when the dump
     * fails, in the words the quickstart prints.
     */
    public function testTheNotesSayToBackUpFirstAndWhatTheQuickstartDoes(): void
    {
        $raw = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $quickstart = $this->read(self::QUICKSTART);

        $this->assertStringContainsString("```bash\n" . DatabaseCommandsDocsContractTest::BACKUP . "\n```", $raw);
        $this->assertStringContainsString('backup="${INSTALL_DIR}/backup-mariadb-${running_line}-before-${new_line}-$(date +%Y%m%d-%H%M%S).sql"', $quickstart, 'the file the notes name');
        $this->assertStringContainsString('MARIADB_BACKUP_FAILED="Backing up the database failed (%s), so the update stops before any container is replaced"', $quickstart, 'the failure the notes quote');
        $this->assertStringContainsString('"-- Dump completed"*)', $quickstart, 'the check the notes name');
        $this->assertStringContainsString('chmod 600 "$backup"', $quickstart, 'readable by its owner only');
        foreach (
            [
                'The quickstart\'s update (`--update`, or **[2] Update**) now backs up the database by itself when the line of the running database differs from the line of the image the new compose file names, before it pulls any image: into the install directory, as `backup-mariadb-10.11-before-12.3-<date>-<time>.sql`, readable by its owner only, and it checks that the dump ends with `-- Dump completed`.',
                '`Backing up the database failed (<reason>), so the update stops before any container is replaced` and exit code 1, the reason',
                'among them: the old containers keep running, and the quickstart prints the command that backs up by hand, readable by its owner only',
                'a `./bin/quickstart --update` of a checkout of 2.17.2 or older runs the old script, which backs up nothing: take the backup by hand first.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
    }

    /**
     * The first start's upgrade in the words of its log, the collation
     * migration in the words it prints, and the server options with the
     * statement the app sends per session.
     */
    public function testTheNotesSayWhatTheUpdateChanges(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/' . self::MIGRATION . '.php';
        $raw = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertStringContainsString(self::UPGRADE_LOG, $raw, 'the log of the first start');
        $this->assertStringContainsString(
            "```\n"
                . sprintf(\m000098_000000_unify_collation::DATABASE_CHANGED, 'ansilume', 'utf8mb4_general_ci') . "\n"
                . sprintf(\m000098_000000_unify_collation::CONVERTING, 'job_task', 'utf8mb4_general_ci') . "\n"
                . sprintf(\m000098_000000_unify_collation::CONVERTED, 'job_task', 0.1) . "\n```",
            $raw,
            'the log of the migration'
        );
        foreach (
            [
                '`' . trim(\m000098_000000_unify_collation::NOTHING_TO_CONVERT, ' >') . '`',
                '`' . str_replace(['%s', '%d'], '…', trim((string)strstr(\m000098_000000_unify_collation::COLLISION, ', so the conversion', true), ' >')) . ', …`',
                'The migration `' . self::MIGRATION . '` converts the database\'s default and every table with another collation, of its own or of a column, to `utf8mb4_unicode_ci`',
                'Before it converts anything, the migration checks every unique key with a string column of the tables it converts',
                '`[entrypoint] ERROR: database migrations failed`',
                'The app also turns it off for each of its database connections, on every server (`' . DbSessionSettings::SNAPSHOT_ISOLATION_OFF . '`, which needs no privilege; a server that does not know the variable, MySQL or MariaDB 10.11.7 and older, answers it with error ' . DbSessionSettings::UNKNOWN_SYSTEM_VARIABLE . ', and the connection goes on as it is)',
                '`character-set-collations` is new in MariaDB 11.2, and `innodb_snapshot_isolation` came with 10.11.8, off by default up to 11.6.1. Both carry the prefix `loose-` (`--loose-` for the flags), so that a MariaDB without them starts with a warning',
                "10.11.20 logs `mariadbd: unknown variable 'loose-character-set-collations=utf8mb4=utf8mb4_unicode_ci'`, 10.11.4 (like every release up to 10.11.7) that and the same for the snapshot option: `loose-innodb_snapshot_isolation=OFF` with the `my.cnf` of `docker-compose.yml` and the deploy role, `loose-innodb-snapshot-isolation=OFF` with the flags of `docker-compose.prebuilt.yml`.",
                'The app turns snapshot isolation off for its own connections on every server that knows the variable, so nothing needs to change on the server.',
                '`character-set-collations=utf8mb4=utf8mb4_unicode_ci`, as the app\'s connections (`SET NAMES utf8mb4`) take their collation from it, not from `collation-server`',
                '`innodb_file_per_table` is gone from `my.cnf`',
                '**Scripts that call `mysqldump`, `mysql` or `mysqladmin` break.**',
                '`sh: 1: mysqldump: not found` (exit code 127), and a backup written with `> backup.sql` is empty.',
                '**An external database** (`DB_HOST` names no bundled `db`, and `COMPOSE_PROFILES` leaves out `internal-db`, or the deploy role with `ansilume_db_local: false`) is not changed by the update; only the migration runs on it.',
                'An inventory that sets `ansilume_db_image`, to `' . self::OLD_IMAGE . '` as the role\'s default was or to a copy in a registry of your own, keeps that image',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertStringContainsString('ERROR: database migrations failed', $this->read('docker/php/entrypoint-prod.sh'), 'the line the notes quote');
        $this->assertStringContainsString('ERROR: database migrations failed', $this->read('docker/php/entrypoint.sh'), 'the line the notes quote');
        // The two forms of the snapshot option the notes quote: MariaDB logs
        // the name as the file or the flag gives it.
        foreach (['docker/mysql/my.cnf', 'deploy/roles/ansilume/templates/my.cnf'] as $file) {
            $this->assertMatchesRegularExpression('/^loose-innodb_snapshot_isolation = OFF$/m', $this->read($file), "{$file}: the form the notes quote for a my.cnf");
        }
        $this->assertStringContainsString('- --loose-innodb-snapshot-isolation=OFF', $this->read('docker-compose.prebuilt.yml'), 'the form the notes quote for the flags');
    }

    /**
     * Regression (E2E rehearsal of the move, 2026-12-11): the host summaries
     * of a job's hosts `straße` and `strasse` stopped the collation
     * migration, and the fix of the troubleshooting entry ended with
     * `docker compose restart app`, which converted the tables but left
     * nginx `Created` and the web UI down; only `docker compose up -d`
     * brought the stack back. Host names compare exactly now
     * (job_host_summary.host in utf8mb4_bin, the migration's
     * CONVERTING_BINARY line), the collision line lists the primary keys
     * of the rows, and the entry says to start the stack with up -d.
     */
    public function testTheNotesSayThatHostNamesCompareExactlyAndHowTheStackStartsAgain(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/' . self::MIGRATION . '.php';
        $raw = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $entryHeading = (string)array_keys(self::ENTRIES)[1];
        $entry = $this->flat(self::TROUBLESHOOTING, $entryHeading);

        $this->assertStringContainsString(
            "```\n"
                . sprintf(\m000098_000000_unify_collation::CONVERTING_BINARY, 'job_host_summary', 'utf8mb4_unicode_ci', 'host') . "\n"
                . sprintf(\m000098_000000_unify_collation::CONVERTED, 'job_host_summary', 0.1) . "\n```",
            $raw,
            'what an installation in utf8mb4_unicode_ci logs'
        );
        $this->assertSame(['{{%job_host_summary}}' => ['host' => 'VARCHAR(255) COLLATE utf8mb4_bin NOT NULL']], \m000098_000000_unify_collation::BINARY_COLUMNS, 'the column the notes name');
        $this->assertStringContainsString('Find them, with the primary keys of their rows, with: %s;', \m000098_000000_unify_collation::COLLISION, 'the words the entry quotes');
        foreach (
            [
                '**Host names compare exactly.** Ansible host names are case-sensitive',
                'The migration gives that column the collation `utf8mb4_bin`, which compares host names byte by byte, on every installation',
                'The host summaries of `straße` and `strasse`, the case the tests of this move found, no longer stop it',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        foreach (
            [
                '(`Find them, with the primary keys of their rows, with: SELECT …`)',
                'the migration gives the host of a host summary the collation `utf8mb4_bin`, which compares host names exactly',
                'their primary keys (`primary_keys`, such as `17, 42`)',
                'Then start the stack again with `docker compose up -d` (for an installation the quickstart made from source, whose `.env` names no compose file: `docker compose -f docker-compose.prebuilt.yml up -d`)',
                '`docker compose restart app` is not enough: it starts only the app, and nginx, which waits for a healthy app, stays in the state `Created`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $entry, 'the troubleshooting entry');
        }
        $this->assertStringNotContainsString('(`docker compose restart app`): the migration runs', $entry, 'restart app left nginx Created');
    }

    /**
     * Going back keeps MariaDB 12.3 with the images pinned; a compose file
     * of 2.17.2 makes 10.11 exit, which compose reports in two ways, and
     * only a backup brings 10.11 back.
     */
    public function testTheWayBackIsTheOneThatWasRun(): void
    {
        $raw = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $entry = array_key_first(self::ENTRIES);
        $flatEntry = $this->flat(self::TROUBLESHOOTING, $entry);

        foreach (
            [
                'pin the images of 2.17.2 (`ANSILUME_IMAGE_TAG=2.17.2`, see [Rollback](#rollback)). The database stays on 12.3 with the options of this release, and the migration needs no revert',
                'sets the pin in `.env` and starts with `docker compose -f docker-compose.prebuilt.yml up -d`.',
                'run the role of this release with `ansilume_version: "v2.17.2"`: the role you run keeps MariaDB 12.3 and its `my.cnf`.',
                'or the image alone set back to `' . self::OLD_IMAGE . '`, starts MariaDB 10.11 on the upgraded volume `db_data`.',
                'Starting MariaDB 12.3 again on the volume repairs it: its log says `MariaDB upgrade not required`, and the data is intact.',
                '**Back to MariaDB 10.11 only from a backup.** The backup made before the update goes back, and so does one made on 12.3 right before you go back, which loses nothing',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertStringContainsString(self::KEEP_FROM_SOURCE, $raw, 'a source installation keeps the compose file and the my.cnf of this release');
        $this->assertStringContainsString(self::WAY_BACK, $raw, 'the way back from a backup');
        $this->assertStringContainsString(self::WAY_BACK_QUICKSTART_SOURCE, $raw, 'and for an installation the quickstart made from source');
        foreach ([self::UPDATE_SECTION => [$raw, $section], $entry => [$this->section(self::TROUBLESHOOTING, $entry), $flatEntry]] as $where => [$text, $flat]) {
            $this->assertStringContainsString(self::REFUSAL, $text, "{$where} quotes the log of MariaDB 10.11");
            $this->assertMentions(self::OPTIONAL_DEPENDENCY, $flat, $where);
        }
    }

    /**
     * Regression (review of the move): the notes said that `up -d` of the
     * two compose files still ends with exit code 0 when 10.11 cannot start
     * on the upgraded volume. It fails with both: docker-compose.yml on the
     * db, as Adminer needs it, docker-compose.prebuilt.yml on the app, as
     * nginx needs a healthy app, which gives up waiting for the database;
     * the deploy role on the db, as every service needs it. These are the
     * shapes of the files that decide it, and the words Compose printed.
     */
    public function testTheNotesSayHowComposeReportsTheFailure(): void
    {
        $dev = $this->compose('docker-compose.yml');
        $prebuilt = $this->compose('docker-compose.prebuilt.yml');
        $adminer = $dev['services']['adminer'] ?? [];
        $this->assertSame(['internal-db'], $adminer['profiles'] ?? null, 'Adminer starts with the bundled database');
        $this->assertSame('service_healthy', $adminer['depends_on']['db']['condition'] ?? null, 'Adminer needs the database');
        $this->assertArrayNotHasKey('required', $adminer['depends_on']['db'] ?? [], 'Adminer needs the database');
        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=internal-db$/m', $this->read('.env.example'), 'the .env of the development stack turns the profile on');
        $this->assertArrayNotHasKey('adminer', $prebuilt['services'] ?? [], 'docker-compose.prebuilt.yml has no Adminer');
        foreach ($prebuilt['services'] ?? [] as $name => $service) {
            if (isset($service['depends_on']['db'])) {
                $this->assertFalse($service['depends_on']['db']['required'] ?? true, "docker-compose.prebuilt.yml: {$name} starts without the database");
            }
        }
        foreach (['docker-compose.yml' => $dev, 'docker-compose.prebuilt.yml' => $prebuilt] as $file => $compose) {
            $this->assertSame('service_healthy', $compose['services']['app']['depends_on']['db']['condition'] ?? null, "{$file}: the app waits for the database");
            $this->assertSame('service_healthy', $compose['services']['nginx']['depends_on']['app']['condition'] ?? null, "{$file}: nginx needs a healthy app");
            $this->assertArrayNotHasKey('required', $compose['services']['nginx']['depends_on']['app'] ?? [], "{$file}: nginx needs a healthy app");
        }
        foreach (['docker/php/entrypoint-prod.sh', 'docker/php/entrypoint.sh'] as $entrypoint) {
            $this->assertStringContainsString('echo "[entrypoint] ERROR: database not reachable after 60s" >&2', $this->read($entrypoint), "{$entrypoint}: the line the notes quote");
        }
        $template = $this->read('deploy/roles/ansilume/templates/docker-compose.yaml');
        $this->assertStringContainsString("      db:\n        condition: service_healthy\n{% endif %}", $template, 'the deploy role needs the database');
        $this->assertStringNotContainsString('required: false', $template, 'the deploy role needs the database');

        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $entry = $this->flat(self::TROUBLESHOOTING, (string)array_key_first(self::ENTRIES));
        foreach (self::COMPOSE_FAILURES as $needle) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
            $this->assertMentions($needle, $entry, 'the troubleshooting entry');
        }
        $this->assertMentions('Check `docker compose ps` and `docker compose logs db`.', $section, self::UPDATE_SECTION);
        foreach ([self::UPDATING, self::TROUBLESHOOTING, 'CLAUDE.md'] as $file) {
            $this->assertStringNotContainsString('still ends with exit code 0', $this->flat($file), "{$file} says up -d succeeds");
            $this->assertStringNotContainsString('still exits 0', $this->flat($file), "{$file} says up -d succeeds");
        }
    }

    /**
     * Regression (review of the move): the older ways back of a source
     * installation took only `main`'s docker-compose.yml onto an older tag.
     * Since this move it runs MariaDB 12.3, whose snapshot isolation the
     * older code needs off, which only the my.cnf of `main` does: every
     * `git checkout main -- docker-compose.yml` of the docs takes it too,
     * and the ways back that take them say to back up a database on 10.11.
     */
    public function testEveryWayBackFromSourceTakesTheMyCnfWithTheComposeFile(): void
    {
        $found = 0;
        foreach ($this->operatorDocs() as $file) {
            $flat = $this->flat($file);
            $found += $count = substr_count($flat, 'git checkout main -- docker-compose.yml');
            $this->assertSame(
                $count,
                substr_count($flat, 'git checkout main -- docker-compose.yml docker/mysql/my.cnf'),
                "{$file}: a way back takes main's docker-compose.yml without docker/mysql/my.cnf"
            );
        }
        $this->assertGreaterThanOrEqual(9, $found, 'the ways back of Redis 8.10, Redis 8.12 and MariaDB 12.3');
        $warning = 'Since the update after 2.17.2, the compose file of `main` runs MariaDB 12.3, and its `my.cnf` turns off the snapshot isolation of 12.3, which the code of 2.17.2 and older needs off: take both files, never the compose file alone. '
            . 'While the database still runs MariaDB 10.11 (`docker compose exec db mariadb --version`), back it up first, as [After updating from 2.17.2 or older](#' . self::SECTION_ANCHOR . ') says: the first start of 12.3 upgrades its data directory, which 10.11 cannot use again.';
        $updating = $this->flat(self::UPDATING);
        $this->assertSame(2, substr_count($updating, $warning), 'the ways back of Redis 8.12 and of 2.14.0 warn');
        $this->assertSame(2, substr_count($updating, 'as the compose file of `main` runs MariaDB 12.3 since the update after 2.17.2)'), 'the Rollback of 2.17.1 and 2.14.0 says why');
        $this->assertSame(
            2,
            substr_count($this->flat(self::TROUBLESHOOTING), 'the compose file of `main` runs MariaDB 12.3 since the update after 2.17.2, which the code of 2.17.2 and older needs with that `my.cnf`, and a database still on MariaDB 10.11 is backed up first (see [After updating from 2.17.2 or older](updating.md#' . self::SECTION_ANCHOR . ')).'),
            'the Redis entries of troubleshooting.md'
        );
    }

    /**
     * The quickstart's update starts a stopped database and backs it up,
     * stops for one without a container and for an older line, checks the
     * free space and writes the dump under a temporary name: the notes say
     * so in the words the quickstart prints.
     */
    public function testTheNotesSayWhenTheQuickstartStops(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $quickstart = $this->read(self::QUICKSTART);
        $this->assertStringContainsString('partial="${backup}.partial"', $quickstart, 'the temporary name the notes give');
        $this->assertStringContainsString('(umask 077 && $COMPOSE_CMD $COMPOSE_ARGS exec -T db sh -c \'mariadb-dump --single-transaction', $quickstart, 'readable by its owner only from its first byte');
        $this->assertStringContainsString('trap \'rm -f -- "$MARIADB_PARTIAL_BACKUP"; exit 130\' INT', $quickstart, 'Ctrl-C removes the partial file');
        $this->assertStringContainsString('needed_mb=$((size_mb + size_mb / 10 + 1024))', $quickstart, 'the room the notes name');
        $this->assertMatchesRegularExpression('/^MARIADB_START_SECONDS=\$\{MARIADB_START_SECONDS:-120\}$/m', $quickstart, 'the wait the notes name');
        $this->assertStringContainsString('info "  (umask 077 && $(compose_command) exec -T db sh -c \'mariadb-dump --single-transaction', $quickstart, 'the command the notes quote');
        $this->assertStringContainsString('info "  $(compose_command) up -d db"', $quickstart, 'the command the notes name');
        $this->assertStringContainsString('git reset -q --keep "$PREVIOUS_REVISION"', $quickstart, 'a checkout goes back to its commit');
        $this->assertStringContainsString('stored_line=$(stopped_database_line "$container" "$data_line")', $quickstart, 'the line of a stopped database decides before any start');
        $this->assertStringContainsString('oneoff=$(docker inspect -f \'{{index .Config.Labels "com.docker.compose.oneoff"}}\' "$container"', $quickstart, 'the one-off containers are no database');
        $this->assertStringContainsString('info "Then finish the update with: $(compose_command) pull && $(compose_command) up -d"', $quickstart, 'the commands that finish the update after a failed backup');
        $this->assertMatchesRegularExpression('/^        drop_previous_compose_file$/m', $quickstart, 'a failed backup keeps the new compose file');
        foreach (
            [
                'The dump is written as `backup-mariadb-….sql.partial`, readable by its owner only from its first byte, and gets its name only once it ends so; an update interrupted meanwhile (Ctrl-C) removes the partial file.',
                'Before it dumps, the quickstart checks that the install directory has room for the database, a tenth more and 1024 MB for the running stack.',
                '`' . $this->printed('MARIADB_BACKUP_SPACE', ['<directory>', '<n>', '<n>'], ", the database's") . ', …`',
                '(`(umask 077 && docker compose … exec -T db sh -c \'mariadb-dump --single-transaction …\' > backup-mariadb-….sql)`)',
                'A database whose container is stopped (exited, or restarting after each crash) is started only when the line moves or cannot be told without it: the quickstart reads the line of the data in the volume `db_data`, as for a database without a container below, else the line of the container\'s image. Of the new line already, the update goes on without starting it; of a newer line, it stops as for an older line below.',
                'Otherwise the container is started on the image it has and backed up once it is healthy, within 120 seconds; one that does not start stops the update with `' . $this->printed('MARIADB_START_FAILED', ['<reason>']) . '`.',
                'A database that runs an older line on data of the new line already, such as 10.11 between its restarts on data that 12.3 upgraded, is not backed up: that dump would be no way back.',
                'Only the container of the service counts: the containers that `docker compose run db` leaves behind are no database, and the quickstart never starts them.',
                'A backup that fails or does not fit, and one interrupted with Ctrl-C, keep the new compose file, and a checkout its new commit: back up by hand, then finish the update with `docker compose pull` and `docker compose up -d` (with the installation\'s `-f`), as the quickstart prints after a failed backup. A plain `docker compose up -d` before the backup starts MariaDB 12.3 on the data without one.',
                '`' . $this->printed('MARIADB_NO_CONTAINER', ['12.3', 'MariaDB 10.11']) . '` and prints the command that starts the database with the compose file it ran with (`docker compose up -d db`, with the installation\'s `-f`): run it, then the update again.',
                'goes on only when there is no such volume or its data is of the new line already',
                'it warns `Could not tell whether the update moves the bundled MariaDB to another line`',
                'stops the update before any dump or pull with `' . $this->printed('MARIADB_OLDER_LINE', ['12.3', '10.11']) . '`.',
                'On these three stops the quickstart puts back the compose file the stack ran with: a prebuilt installation gets back its copy from before the download, a checkout the commit from before the update (`git reset --keep`).',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
    }

    /**
     * The deploy role up to 2.17.2 wrote its my.cnf where MariaDB could not
     * read it unless its user or group had the ID 999 (mode 0640); the role
     * now writes it readable by others, and the notes say what that changed.
     */
    public function testTheNotesSayWhatTheDeployRoleWroteBefore(): void
    {
        $tasks = Yaml::parseFile($this->root() . '/deploy/roles/ansilume/tasks/config.yaml');
        $this->assertIsArray($tasks);
        $modes = [];
        foreach ($tasks as $task) {
            if (is_array($task) && ($task['ansible.builtin.template']['src'] ?? null) === 'my.cnf') {
                $modes[] = $task['ansible.builtin.template']['mode'] ?? null;
                $this->assertSame('Restart ansilume stack', $task['notify'] ?? null, 'the role restarts the stack with the new my.cnf');
            }
        }
        $this->assertSame(['0644'], $modes, 'the mode the notes name');
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'Up to 2.17.2 the role wrote `my.cnf` with mode 0640, for its system user and group, while MariaDB reads it as the user `mysql` (ID 999) of its container: unless that user or that group had the ID 999, MariaDB skipped the file without a word and ran with its own defaults, `utf8mb4_general_ci` for the database and 151 connections instead of 200 on 10.11.20.',
                'The role now writes it with mode 0644 (it holds no secret) and restarts the stack, and the migration converts the tables that took `utf8mb4_general_ci`.',
                '`docker exec <ansilume_compose_project>_db sh -c \'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -N -e "SELECT @@max_connections"\'` before the update: 151 means it did not.',
                'and where MariaDB could not read the deploy role\'s `my.cnf` (see **Who must act**)',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertMatchesRegularExpression('/^ansilume_db_max_connections: 200$/m', $this->read('deploy/roles/ansilume/defaults/main.yaml'), 'the connections the notes name');
    }

    /**
     * A compose file of the repository, parsed.
     *
     * @return array<string, mixed>
     */
    private function compose(string $file): array
    {
        $compose = Yaml::parseFile($this->root() . '/' . $file);
        $this->assertIsArray($compose);

        return $compose;
    }

    /**
     * The Markdown files of docs/ an operator reads: every one but the
     * plans of past work under docs/superpowers/.
     *
     * @return list<string>
     */
    private function operatorDocs(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root() . '/docs', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr((string)$file, strlen($this->root()) + 1);
            if (str_ends_with($path, '.md') && !str_starts_with($path, 'docs/superpowers/')) {
                $files[] = $path;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The message $constant of bin/quickstart with its first placeholders
     * filled with $values, cut before $cut when one is given.
     *
     * @param list<string> $values
     */
    private function printed(string $constant, array $values, ?string $cut = null): string
    {
        $this->assertSame(1, preg_match('/^' . $constant . '="([^"]*)"$/m', $this->read(self::QUICKSTART), $match), "bin/quickstart has {$constant}");
        $text = $cut === null ? $match[1] : (string)strstr($match[1], $cut, true);
        $this->assertNotSame('', $text, "{$constant} holds {$cut}");

        return vsprintf($text, array_pad($values, substr_count($text, '%s'), '…'));
    }

    /**
     * MARIADB_MIN_VERSION of bin/diagnose.
     */
    private function minimum(): string
    {
        $this->assertSame(1, preg_match('/^MARIADB_MIN_VERSION=(\d+\.\d+\.\d+)$/m', $this->read(self::DIAGNOSE), $match));

        return $match[1];
    }

    /**
     * The text of the one call of $function in bin/diagnose whose message
     * starts with $start, as written in the script.
     */
    private function diagnoseMessage(string $function, string $start): string
    {
        $this->assertSame(
            1,
            preg_match_all('/^\s*' . $function . ' "(' . preg_quote($start, '/') . '[^"]*)"$/m', $this->read(self::DIAGNOSE), $match),
            "bin/diagnose has one {$function} \"{$start}…\""
        );

        return $match[1][0];
    }

    /**
     * The problem bin/diagnose reports for a bundled database of an older
     * line, as written in the script.
     */
    private function diagnoseProblem(): string
    {
        $this->assertSame(
            1,
            preg_match('/^\s*mariadb_problem="(MariaDB \$\{version\} of the bundled database is of the line [^"]*)"$/m', $this->read(self::DIAGNOSE), $match),
            'bin/diagnose names a database of an older line'
        );

        return $match[1];
    }

    /**
     * The anchor GitHub gives a heading.
     */
    private static function anchor(string $heading): string
    {
        return str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim($heading, '# '))));
    }
}
