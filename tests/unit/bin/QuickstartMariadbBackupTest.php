<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/quickstart --update backs up the bundled database before MariaDB moves
 * to another line. The first start of the newer line (mariadb:12.3 on the
 * data of 10.11) upgrades the data directory, which the older line cannot
 * use again: mariadb:10.11 on it ends with "FATAL ERROR: Upgrade failed" and
 * restarts without end, so a dump made before the update is the only way
 * back. Up to 2.17.2 the update only printed a hint, which named no compose
 * file, so in a source installation (docker-compose.prebuilt.yml through
 * -f) it did not name the installation's stack.
 *
 * Runs the update from the backup to "Containers updated" in bash under the
 * quickstart's options and umask 022, with its real helpers and stand-ins
 * for docker, df, git and sleep that note every call: the dump runs only for
 * a bundled database whose line moves, before anything is pulled or
 * started, under a temporary name readable by its owner only; a stopped db
 * container is started on the image it has first; a database without a
 * container, a move to an older line, a container that does not start, too
 * little free space and a dump that fails, comes out empty, is cut short or
 * interrupted end the update before the pull, and every stop before the
 * pull puts the compose file back.
 *
 * Regressions of the review of the move to 12.3: a stopped db container
 * (`compose ps -q db` lists running containers only) and one removed by
 * `docker compose down` got no backup and no visible word, and 12.3 then
 * upgraded their data; a move to an older line (12.3 running, a compose
 * file of 2.17.2 naming mariadb:10.11) was dumped as an upgrade and 10.11
 * then failed on the upgraded data; the dump was written under its final
 * name, so an interrupted one looked like a backup, without a check of the
 * free space; and the manual backup commands wrote the dump with the
 * operator's umask.
 */
class QuickstartMariadbBackupTest extends TestCase
{
    /** What mariadbd --version prints in mariadb:10.11 and mariadb:12.3. */
    private const MARIADBD_10_11 = 'mariadbd  Ver 10.11.20-MariaDB-ubu2204 for debian-linux-gnu on x86_64 (mariadb.org binary distribution)';

    private const MARIADBD_12_3 = 'mariadbd  Ver 12.3.4-MariaDB-ubu2404 for debian-linux-gnu on x86_64 (mariadb.org binary distribution)';

    /** What the clients print, the form of 10.11 and that of 11 and later. */
    private const CLIENT_10_11 = 'mariadb  Ver 15.1 Distrib 10.11.20-MariaDB, for debian-linux-gnu (x86_64) using  EditLine wrapper';

    private const CLIENT_12_3 = 'mariadb from 12.3.4-MariaDB, client 15.2 for debian-linux-gnu (x86_64) using  EditLine wrapper';

    /** A dump as mariadb-dump writes it, ending with its last line. */
    private const DUMP = "-- MariaDB dump 10.19  Distrib 10.11.20-MariaDB\n"
        . "CREATE TABLE `migration` (`version` varchar(180) NOT NULL);\n"
        . "INSERT INTO `migration` VALUES ('m000097_000000_add_scm_revision_to_job');\n"
        . "-- Dump completed on 2026-12-10 21:59:26\n";

    /** The dump command the db container's shell runs: the credentials stay in the container. */
    private const DUMP_COMMAND = 'sh -c mariadb-dump --single-transaction -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"';

    private const PREBUILT_ARGS = '-f docker-compose.prebuilt.yml';

    /** The commit of a source installation's checkout before its git pull, and after. */
    private const PREVIOUS_REVISION = '4f2c9e1d7b3a5c8e0f6d2b4a9c1e3f5a7b9d0c2e';

    private const PULLED_REVISION = '9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b';

    /** What the harness prints once the update goes on after the start. */
    private const GOES_ON = 'The update goes on.';

    /** The compose file the update downloaded, and the one the stack ran with before. */
    private const NEW_COMPOSE = "services:\n  db:\n    image: mariadb:12.3\n";

    private const OLD_COMPOSE = "services:\n  db:\n    image: mariadb:10.11\n";

    /** What the update says when it stops before the pull, after putting back the compose file. */
    private const COMPOSE_PUT_BACK = "  docker-compose.yml is the one from before the update again.\n";

    /**
     * docker for this test, every call noted in STUB_CALLS. STUB_SERVICES:
     * the services of the active profiles; STUB_DB_CONTAINER: a db
     * container exists, whose state STUB_DB_STATE is (running, exited,
     * restarting; ps -q lists it only while it runs, ps -aq in every
     * state), of the image STUB_DB_IMAGE (mariadb:10.11 without);
     * STUB_ONEOFF: ps -aq lists an exited one-off container of `docker
     * compose run db` (runcid) before it, as compose does;
     * STUB_START_EXIT and STUB_STATE_AFTER_START: what docker start does to
     * it; STUB_HEALTH: the health that each inspect reports in turn, the
     * last one again (none: no health check), STUB_PING_EXIT the exit code
     * of mariadb-admin ping; STUB_MARIADBD and STUB_MARIADB: what mariadbd
     * --version and mariadb --version print in it, both fail without;
     * STUB_IMAGE: the image of db in the new compose file; STUB_VOLUME: the
     * volume db_data of the project mdbf (STUB_VOLUME_LS_EXIT: docker volume
     * ls fails), whose upgrade info STUB_DATA_INFO is, read through an
     * image of STUB_LOCAL_IMAGES; STUB_DB_SIZE: the bytes of the database,
     * the query fails without; STUB_DUMP_FILE and STUB_DUMP_EXIT: what
     * mariadb-dump writes and its exit code, and STUB_DUMP_SIGNAL the
     * signal it sends the update while it writes. The dump notes the mode
     * and the path of the file it writes in dump-seen. Compose calls are
     * matched without the -f of the compose file.
     */
    private const STUB_DOCKER = <<<'BASH'
        #!/usr/bin/env bash
        printf '%s\n' "$*" >> "$STUB_CALLS"
        args="$*"
        args=${args#compose -f docker-compose.prebuilt.yml }
        args=${args#compose }
        state="$STUB_DIR/state"
        [ -f "$state" ] || echo "${STUB_DB_STATE:-running}" > "$state"
        case "$args" in
            "config --services")
                printf '%s\n' $STUB_SERVICES ;;
            "config")
                printf 'name: mdbf\nservices:\n  db:\n    image: %s\n' "$STUB_IMAGE" ;;
            "config --images")
                printf '%s\n' ghcr.io/ansilume/ansilume:latest nginx:1.30-alpine-slim "$STUB_IMAGE" ;;
            "config --images db")
                echo "$STUB_IMAGE" ;;
            "ps -aq db")
                if [ -n "${STUB_ONEOFF:-}" ]; then
                    echo runcid
                fi
                if [ -n "${STUB_DB_CONTAINER:-}" ]; then
                    echo dbcid
                fi ;;
            'inspect -f {{index .Config.Labels "com.docker.compose.oneoff"}} dbcid')
                echo False ;;
            'inspect -f {{index .Config.Labels "com.docker.compose.oneoff"}} runcid')
                echo True ;;
            "inspect -f {{.Config.Image}} dbcid")
                echo "${STUB_DB_IMAGE:-mariadb:10.11}" ;;
            "ps -q db")
                if [ -n "${STUB_DB_CONTAINER:-}" ] && [ "$(cat "$state")" = "running" ]; then
                    echo dbcid
                fi ;;
            "inspect -f {{.State.Status}} dbcid")
                cat "$state" ;;
            "inspect -f {{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}} dbcid")
                read -r -a healths <<< "$STUB_HEALTH"
                n=$(cat "$STUB_DIR/inspected" 2>/dev/null || echo 0)
                echo $((n + 1)) > "$STUB_DIR/inspected"
                [ "$n" -lt "${#healths[@]}" ] || n=$((${#healths[@]} - 1))
                echo "$(cat "$state") ${healths[$n]}" ;;
            "start dbcid")
                if [ "${STUB_START_EXIT:-0}" != "0" ]; then
                    echo 'Error response from daemon: failed to set up container networking: network 4f1c not found' >&2
                    echo 'Error: failed to start containers: dbcid' >&2
                    exit "$STUB_START_EXIT"
                fi
                echo "${STUB_STATE_AFTER_START:-running}" > "$state"
                echo dbcid ;;
            "exec dbcid mariadb-admin ping")
                exit "${STUB_PING_EXIT:-0}" ;;
            "exec dbcid mariadbd --version")
                if [ -z "${STUB_MARIADBD:-}" ]; then
                    echo 'OCI runtime exec failed: exec: "mariadbd": executable file not found in $PATH' >&2
                    exit 126
                fi
                echo "$STUB_MARIADBD" ;;
            "exec dbcid mariadb --version")
                if [ -z "${STUB_MARIADB:-}" ]; then
                    echo 'OCI runtime exec failed: exec: "mariadb": executable file not found in $PATH' >&2
                    exit 126
                fi
                echo "$STUB_MARIADB" ;;
            "volume ls -q --filter label=com.docker.compose.project=mdbf --filter label=com.docker.compose.volume=db_data")
                if [ "${STUB_VOLUME_LS_EXIT:-0}" != "0" ]; then
                    echo 'permission denied while trying to connect to the Docker daemon socket' >&2
                    exit "$STUB_VOLUME_LS_EXIT"
                fi
                if [ -n "${STUB_VOLUME:-}" ]; then
                    echo "$STUB_VOLUME"
                fi ;;
            "run --rm --pull never --network none --user 0 --entrypoint sh -v "*)
                if [ "${12}" != "${STUB_VOLUME:-}:/data:ro" ] || [ "${14} ${15}" != '-c cat /data/mariadb_upgrade_info 2>/dev/null || cat /data/mysql_upgrade_info' ]; then
                    echo "unexpected: docker $*" >&2
                    exit 1
                fi
                case " ${STUB_LOCAL_IMAGES:-} " in
                    *" ${13} "*) ;;
                    *)
                        echo "docker: Error response from daemon: No such image: ${13}" >&2
                        exit 125 ;;
                esac
                if [ -z "${STUB_DATA_INFO:-}" ]; then
                    echo 'cat: /data/mysql_upgrade_info: No such file or directory' >&2
                    exit 1
                fi
                printf '%s' "$STUB_DATA_INFO" ;;
            "exec -T db sh -c mariadb-dump "*)
                printf '%s %s\n' "$(stat -L -c %a "/proc/$$/fd/1")" "$(readlink "/proc/$$/fd/1")" > "$STUB_DIR/dump-seen"
                cat "$STUB_DUMP_FILE"
                if [ -n "${STUB_DUMP_SIGNAL:-}" ]; then
                    kill -s "$STUB_DUMP_SIGNAL" "$HARNESS_PID"
                fi
                if [ "$STUB_DUMP_EXIT" != "0" ]; then
                    echo "mariadb-dump: Got error: 1045: \"Access denied for user 'ansilume'@'localhost' (using password: YES)\" when trying to connect" >&2
                fi
                exit "$STUB_DUMP_EXIT" ;;
            "exec -T db sh -c mariadb -N -B "*)
                if [ -z "${STUB_DB_SIZE:-}" ]; then
                    echo "ERROR 1045 (28000): Access denied for user 'ansilume'@'localhost' (using password: YES)" >&2
                    exit 1
                fi
                echo "$STUB_DB_SIZE" ;;
            "pull" | "up -d")
                exit 0 ;;
            *)
                echo "unexpected: docker $*" >&2
                exit 1 ;;
        esac
        BASH;

    /** df -Pk with STUB_DF_AVAIL_KB free; fails without. */
    private const STUB_DF = <<<'BASH'
        #!/usr/bin/env bash
        printf '%s\n' "df $*" >> "$STUB_CALLS"
        if [ -z "${STUB_DF_AVAIL_KB:-}" ]; then
            echo "df: $2: No such file or directory" >&2
            exit 1
        fi
        printf 'Filesystem     1024-blocks      Used Available Capacity Mounted on\n/dev/sda1        203056560  91000000 %s      45%% /\n' "$STUB_DF_AVAIL_KB"
        BASH;

    /** git of a source installation: HEAD is STUB_GIT_HEAD, reset exits with STUB_GIT_RESET_EXIT. */
    private const STUB_GIT = <<<'BASH'
        #!/usr/bin/env bash
        printf '%s\n' "git $*" >> "$STUB_CALLS"
        case "$*" in
            "rev-parse HEAD") echo "$STUB_GIT_HEAD" ;;
            "reset -q --keep "*)
                if [ "${STUB_GIT_RESET_EXIT:-0}" != "0" ]; then
                    echo 'error: Entry '"'"'docker-compose.prebuilt.yml'"'"' not uptodate. Cannot merge.' >&2
                    exit "$STUB_GIT_RESET_EXIT"
                fi ;;
            *) echo "unexpected: git $*" >&2; exit 1 ;;
        esac
        BASH;

    /**
     * sleep, noted and at once; the 101st call ends the update (KILL), as a
     * wait that never ends would otherwise hang the test.
     */
    private const STUB_SLEEP = <<<'BASH'
        #!/usr/bin/env bash
        printf '%s\n' "sleep $*" >> "$STUB_CALLS"
        if [ "$(grep -c '^sleep ' "$STUB_CALLS")" -gt 100 ]; then
            echo 'The wait does not end: sleep was called more than 100 times.' >&2
            kill -s KILL "$HARNESS_PID"
        fi
        BASH;

    /** cp; fails to copy the compose file back from the temporary directory with STUB_CP_FAIL. */
    private const STUB_CP = <<<'BASH'
        #!/usr/bin/env bash
        if [ -n "${STUB_CP_FAIL:-}" ] && [[ $1 == "$TMPDIR"/* ]]; then
            echo "cp: cannot create regular file '$2': Read-only file system" >&2
            exit 1
        fi
        PATH=${PATH#"$STUB_DIR":} exec cp "$@"
        BASH;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/quickstart-mariadb-backup-' . uniqid('', true);
        mkdir($this->directory . '/stubs', 0o700, true);
        mkdir($this->directory . '/tmp', 0o700);
        foreach (['docker' => self::STUB_DOCKER, 'df' => self::STUB_DF, 'git' => self::STUB_GIT, 'sleep' => self::STUB_SLEEP, 'cp' => self::STUB_CP] as $name => $stub) {
            file_put_contents($this->directory . '/stubs/' . $name, $stub . "\n");
            chmod($this->directory . '/stubs/' . $name, 0o755);
        }
        file_put_contents($this->directory . '/.env', "DB_HOST=db\nCOMPOSE_PROFILES=internal-db\n");
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function lineMovesProvider(): array
    {
        return [
            'a prebuilt installation, mariadbd names the release' => ['', ['STUB_MARIADBD' => self::MARIADBD_10_11]],
            'a source installation, the client names it' => [self::PREBUILT_ARGS, ['STUB_MARIADB' => self::CLIENT_10_11]],
        ];
    }

    /**
     * The line moves from 10.11 to 12.3: the dump runs in the db container
     * before the pull and the start, and is kept next to .env, readable by
     * its owner only, with its path and that it is the only way back.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('lineMovesProvider')]
    public function testTheDatabaseIsBackedUpWhenTheLineMoves(string $composeArgs, array $env): void
    {
        [$status, $output, $calls] = $this->runUpdate($composeArgs, $env + ['STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $backups = $this->backups();
        $this->assertCount(1, $backups, $output);
        $backup = $backups[0];
        $this->assertMatchesRegularExpression('#/backup-mariadb-10\.11-before-12\.3-\d{8}-\d{6}\.sql$#', $backup);
        $this->assertSame(self::DUMP, file_get_contents($backup), 'the dump is kept as mariadb-dump wrote it');
        $this->assertSame(0o600, fileperms($backup) & 0o777, 'it holds the whole database');
        $this->assertSame("600 {$backup}.partial", $this->dumpSeen(), 'under umask 022 too, the dump is readable by its owner only while it is written, under a name that is no backup yet');
        $this->assertSame([], glob($this->directory . '/*.partial') ?: [], 'the temporary name is gone');
        $this->assertStringContainsString("  MariaDB moves from 10.11 to 12.3, which upgrades its data directory: backing up the database first...\n", $output);
        $this->assertStringContainsString("  ✓ Backed up the database to {$backup}\n", $output);
        $this->assertStringContainsString('  ⚠ Keep this file: it is the only way back to MariaDB 10.11, as the first start of 12.3 upgrades the data directory', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);

        $compose = 'compose' . ($composeArgs === '' ? '' : ' ' . $composeArgs);
        $dump = array_search("{$compose} exec -T db " . self::DUMP_COMMAND, $calls, true);
        $this->assertIsInt($dump, 'the dump runs in the db container, with its credentials: ' . implode("\n", $calls));
        $this->assertGreaterThan($dump, array_search("{$compose} pull", $calls, true), 'the pull comes after the dump');
        $this->assertGreaterThan($dump, array_search("{$compose} up -d", $calls, true), 'the start comes after the dump');
        $this->assertSame([], $this->leftInTmp(), 'the copy of the old compose file is removed');
        $this->assertNotContains('git reset -q --keep ' . self::PREVIOUS_REVISION, $calls, 'the checkout stays at the new release');
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function sameLineProvider(): array
    {
        return [
            'a patch release of 12.3' => [['STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:12.3']],
            'the client of 12.3' => [['STUB_MARIADB' => self::CLIENT_12_3, 'STUB_IMAGE' => 'mariadb:12.3']],
            'a patch release of 10.11 that stays' => [['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:10.11']],
        ];
    }

    /**
     * A pull of the same line upgrades nothing: no dump, and the update
     * goes on as before.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('sameLineProvider')]
    public function testTheSameLineNeedsNoBackup(array $env): void
    {
        [$status, $output, $calls] = $this->runUpdate('', $env);

        $this->assertSame(0, $status, $output);
        $this->assertSame([], $this->backups());
        $this->assertNoDump($calls);
        $this->assertStringNotContainsString('Backed up', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function noBundledDatabaseProvider(): array
    {
        return [
            'an external database: no internal-db profile' => [['STUB_SERVICES' => 'app nginx redis']],
            'an external database, with a db container of before' => [['STUB_SERVICES' => 'app nginx redis', 'STUB_DB_STATE' => 'exited']],
        ];
    }

    /**
     * An external database is the operator's own: nothing is read, started
     * or dumped.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('noBundledDatabaseProvider')]
    public function testNoBundledDatabaseNeedsNoBackup(array $env): void
    {
        [$status, $output, $calls] = $this->runUpdate('', $env + ['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $this->assertSame([], $this->backups());
        $this->assertNoDump($calls);
        $this->assertStringNotContainsString('version', implode("\n", $calls), 'no release is read');
        $this->assertNotContains('start dbcid', $calls, 'no container is started');
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function unknownLineProvider(): array
    {
        return [
            'neither program names a release' => [['STUB_IMAGE' => 'mariadb:12.3'], 'it runs an unknown line, the new compose file names mariadb:12.3'],
            'a tag that names no line' => [['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:lts'], 'it runs 10.11, the new compose file names mariadb:lts'],
            'an image of another make' => [['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mysql:8.4'], 'it runs 10.11, the new compose file names mysql:8.4'],
        ];
    }

    /**
     * Where it cannot tell either line, the update says so with the reason
     * to back up, and goes on: it does not stop an update it cannot judge.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('unknownLineProvider')]
    public function testAnUnknownLineIsAWarningAndTheUpdateGoesOn(array $env, string $what): void
    {
        [$status, $output, $calls] = $this->runUpdate('', $env);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString(
            "  ⚠ Could not tell whether the update moves the bundled MariaDB to another line ({$what})."
                . " A move upgrades the data directory, which the older line cannot use again: back up the database first if it does.\n",
            $output
        );
        $this->assertNoDump($calls);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function failedDumpProvider(): array
    {
        return [
            'mariadb-dump fails' => ['2', '', 'mariadb-dump exited with 2'],
            'the dump is empty' => ['0', '', 'the dump is empty'],
            'the dump is cut short' => ['0', "-- MariaDB dump 10.19  Distrib 10.11.20-MariaDB\nCREATE TABLE `job` (\n", "the dump ends before mariadb-dump's last line, -- Dump completed"],
        ];
    }

    /**
     * A backup that did not work stops the update before anything is
     * pulled or started: the old containers keep running on the old data,
     * no partial file is left that looks like a backup, and the operator
     * learns why and how to back up by hand, in the form of the
     * installation's compose file.
     */
    #[DataProvider('failedDumpProvider')]
    public function testAFailedBackupStopsTheUpdateBeforeTheContainersAreReplaced(string $exit, string $dump, string $reason): void
    {
        [$status, $output, $calls] = $this->runUpdate(self::PREBUILT_ARGS, [
            'STUB_MARIADBD' => self::MARIADBD_10_11,
            'STUB_IMAGE' => 'mariadb:12.3',
            'STUB_DUMP_EXIT' => $exit,
        ], $dump);

        $this->assertSame(1, $status, $output);
        $this->assertSame([], $this->backups(), 'no partial dump is kept');
        $this->assertSame([], glob($this->directory . '/*.partial') ?: [], 'nor its temporary name');
        $this->assertNotFalse(array_search('compose -f docker-compose.prebuilt.yml exec -T db ' . self::DUMP_COMMAND, $calls, true));
        $this->assertNotContains('compose -f docker-compose.prebuilt.yml pull', $calls, 'nothing is pulled');
        $this->assertNotContains('compose -f docker-compose.prebuilt.yml up -d', $calls, 'no container is replaced');
        $this->assertStringNotContainsString(self::GOES_ON, $output);
        $this->assertStringContainsString("  ✗ Backing up the database failed ({$reason}), so the update stops before any container is replaced\n", $output);
        $this->assertMatchesRegularExpression(
            '/^  The containers keep running as they were\. Back up the database by hand, where there is room for it, and check that the file ends with -- Dump completed:\n'
                . '    \(umask 077 && docker compose -f docker-compose\.prebuilt\.yml exec -T db sh -c \'mariadb-dump --single-transaction -u"\$MYSQL_USER" -p"\$MYSQL_PASSWORD" "\$MYSQL_DATABASE"\''
                . ' > backup-mariadb-10\.11-before-12\.3-\d{8}-\d{6}\.sql\)\n'
                . '  Then finish the update with: docker compose -f docker-compose\.prebuilt\.yml pull && docker compose -f docker-compose\.prebuilt\.yml up -d\n'
                . '  See the notes on MariaDB 12\.3 in docs\/updating\.md\.\n\z/m',
            $output
        );
    }

    /**
     * mariadb-dump's error reaches the operator.
     */
    public function testTheErrorOfMariadbDumpIsShown(): void
    {
        [, $output] = $this->runUpdate('', ['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:12.3', 'STUB_DUMP_EXIT' => '2']);

        $this->assertStringContainsString("    mariadb-dump: Got error: 1045: \"Access denied for user 'ansilume'@'localhost' (using password: YES)\" when trying to connect\n", $output);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function imageProvider(): array
    {
        return [
            'the line tag' => ['mariadb:12.3', '12.3'],
            'a patch tag' => ['mariadb:12.3.4', '12.3'],
            'a tag with a base' => ['mariadb:12.3-noble', '12.3'],
            'a tag and a digest' => ['mariadb:10.11@sha256:0123abcd', '10.11'],
            'a mirror' => ['registry.example:5000/mirror/mariadb:12.3', '12.3'],
            'docker.io in full' => ['docker.io/library/mariadb:10.11', '10.11'],
            'a major alone' => ['mariadb:12', ''],
            'lts' => ['mariadb:lts', ''],
            'no tag' => ['mariadb', ''],
            'a digest alone' => ['mariadb@sha256:0123abcd', ''],
            'another make' => ['mysql:8.4', ''],
            'a name that ends in mariadb' => ['notmariadb:12.3', ''],
            'nothing' => ['', ''],
        ];
    }

    #[DataProvider('imageProvider')]
    public function testTheLineOfTheNewImageComesFromItsTag(string $image, string $line): void
    {
        $this->assertSame($line, $this->call('mariadb_line_of_image', $image));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function versionProvider(): array
    {
        return [
            'mariadbd of 12.3' => [self::MARIADBD_12_3, '12.3'],
            'the client of 12.3' => [self::CLIENT_12_3, '12.3'],
            'mariadbd of 10.11' => [self::MARIADBD_10_11, '10.11'],
            'the client of 10.11' => [self::CLIENT_10_11, '10.11'],
            'MySQL' => ['mysqld  Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)', ''],
            'nothing' => ['', ''],
        ];
    }

    #[DataProvider('versionProvider')]
    public function testTheLineOfTheRunningServerComesFromItsRelease(string $version, string $line): void
    {
        $this->assertSame($line, $this->call('mariadb_line_of_version', $version));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function hintProvider(): array
    {
        return [
            'a prebuilt installation' => ['false', 'docker compose exec'],
            'regression: a source installation' => ['true', 'docker compose -f docker-compose.prebuilt.yml exec'],
        ];
    }

    /**
     * Regression (2.17.2): the hint named a plain docker compose, which in a
     * source installation, whose .env names no compose file, is the
     * development stack of docker-compose.yml, not the installation's.
     * Regression (verification of the move to 12.3): it left out
     * --single-transaction, which every other backup the quickstart prints
     * gives, so its dump of a running stack was no consistent snapshot.
     */
    #[DataProvider('hintProvider')]
    public function testTheBackupHintNamesTheInstallationsComposeFile(string $sourceMode, string $compose): void
    {
        $start = '    # The compose file of the installation';
        $end = '    # ── Source: git pull ──';
        $script = "set -euo pipefail\n" . $this->extract('/^RED=.*?^die\(\)[^\n]*\n/ms', 'the output helpers')
            . $this->extract('/^compose_override_args\(\) \{.*?\n\}\n/ms', 'the override of a source installation')
            . $this->extract('/^' . preg_quote($start, '/') . '.*?(?=^' . preg_quote($end, '/') . ')/ms', 'the backup hint of the update')
            . "echo \"\$COMPOSE_FILE|\$COMPOSE_ARGS\"\n";

        [$status, $output] = $this->bash($script, ['SOURCE_MODE' => $sourceMode, 'COMPOSE_CMD' => 'docker compose']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString(
            "    (umask 077 && {$compose} -T db sh -c 'mariadb-dump --single-transaction -u\"\$MYSQL_USER\" -p\"\$MYSQL_PASSWORD\" \"\$MYSQL_DATABASE\"' > backup.sql)\n",
            $output
        );
        $this->assertStringEndsWith($sourceMode === 'true' ? "docker-compose.prebuilt.yml|-f docker-compose.prebuilt.yml\n" : "docker-compose.yml|\n", $output, 'the update goes on with the same compose file');
    }

    /**
     * The update backs up once the new compose file is in place, whose
     * image it compares, and before it pulls and starts the containers.
     */
    public function testTheBackupComesBetweenTheNewComposeFileAndThePull(): void
    {
        $quickstart = $this->quickstart();
        $download = strpos($quickstart, '    ok "docker-compose.yml updated"');
        $backup = strpos($quickstart, "\n    backup_before_mariadb_line_move\n");
        $pull = strpos($quickstart, '    info "Pulling latest images and restarting..."');
        $this->assertIsInt($download);
        $this->assertIsInt($backup);
        $this->assertIsInt($pull);
        $this->assertGreaterThan($download, $backup);
        $this->assertGreaterThan($backup, $pull);
        $this->assertSame(1, substr_count($quickstart, "\n    backup_before_mariadb_line_move\n"), 'only the update backs up');
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function stoppedContainerProvider(): array
    {
        return [
            'its health check reports healthy' => [['STUB_HEALTH' => 'starting starting healthy'], 'sleep 2'],
            'regression: a container without a health check answers mariadb-admin ping' => [['STUB_HEALTH' => 'none'], 'exec dbcid mariadb-admin ping'],
        ];
    }

    /**
     * Regression: `compose ps -q db` lists running containers only, so a
     * stopped db container (docker compose stop, a reboot after a stop)
     * got no backup and no visible word, and 12.3 upgraded its data. The
     * update starts that container on the image it has, with docker start
     * (compose up would start the new compose file's 12.3), waits until it
     * is healthy, backs it up and leaves it running for the update.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('stoppedContainerProvider')]
    public function testAStoppedDatabaseIsStartedOnItsOwnImageAndBackedUp(array $env, string $waited): void
    {
        [$status, $output, $calls] = $this->runUpdate('', $env + [
            'STUB_DB_STATE' => 'exited',
            'STUB_MARIADBD' => self::MARIADBD_10_11,
            'STUB_IMAGE' => 'mariadb:12.3',
        ]);

        $this->assertSame(0, $status, $output);
        $this->assertCount(1, $this->backups(), $output);
        $this->assertStringContainsString(
            "  The bundled database (service db) is stopped: starting its container on the image it has, to back it up before the update...\n"
                . "  ✓ The bundled database runs again on the image it had\n"
                . "  MariaDB moves from 10.11 to 12.3, which upgrades its data directory: backing up the database first...\n",
            $output
        );
        $start = array_search('start dbcid', $calls, true);
        $this->assertIsInt($start, implode("\n", $calls));
        $this->assertContains($waited, $calls, 'it waits until the server answers');
        $dump = array_search('compose exec -T db ' . self::DUMP_COMMAND, $calls, true);
        $this->assertIsInt($dump);
        $this->assertGreaterThan($start, array_search('exec dbcid mariadbd --version', $calls, true), 'the line is read once it runs');
        $this->assertGreaterThan($start, $dump);
        $this->assertSame($dump + 1, array_search('compose pull', $calls, true), 'nothing starts the new image before the dump');
        $this->assertNotContains('stop dbcid', $calls, 'it stays running for the update to replace');
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * A running container is not started again.
     */
    public function testARunningDatabaseIsNotStartedAgain(): void
    {
        [$status, $output, $calls] = $this->runUpdate('', ['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $this->assertNotContains('start dbcid', $calls);
        $this->assertStringNotContainsString('is stopped', $output);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string}>
     */
    public static function stoppedContainerThatDoesNotStartProvider(): array
    {
        return [
            'never healthy, a prebuilt installation' => ['', ['STUB_HEALTH' => 'starting starting unhealthy'], 'not healthy after 6 seconds'],
            'docker start fails, a source installation' => [self::PREBUILT_ARGS, ['STUB_START_EXIT' => '1'], 'docker start failed'],
            'it exits again' => ['', ['STUB_STATE_AFTER_START' => 'exited'], 'it is exited'],
            'no health check, and the server never answers' => ['', ['STUB_HEALTH' => 'none', 'STUB_PING_EXIT' => '1'], 'not healthy after 6 seconds'],
        ];
    }

    /**
     * A stopped container that does not come up cannot be backed up: the
     * update stops before the pull, at most MARIADB_START_SECONDS later,
     * with the reason and where to see why, and puts the compose file back.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('stoppedContainerThatDoesNotStartProvider')]
    public function testAStoppedDatabaseThatDoesNotStartStopsTheUpdate(string $composeArgs, array $env, string $reason): void
    {
        [$status, $output, $calls] = $this->runUpdate($composeArgs, $env + [
            'STUB_DB_STATE' => 'exited',
            'STUB_MARIADBD' => self::MARIADBD_10_11,
            'STUB_IMAGE' => 'mariadb:12.3',
            'MARIADB_START_SECONDS' => '6',
        ]);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString(
            "  ✗ The stopped bundled database (service db) did not start on the image it has ({$reason}), so it cannot be backed up and the update stops before any image is pulled\n",
            $output
        );
        $this->assertStringContainsString("  See why with: docker logs dbcid\n", $output);
        $this->assertLessThanOrEqual(3, count(array_keys($calls, 'sleep 2', true)), 'it waits at most MARIADB_START_SECONDS');
        $this->assertStoppedBeforeThePull($composeArgs, $calls, $output);
        if (isset($env['STUB_START_EXIT'])) {
            $this->assertStringContainsString("    Error response from daemon: failed to set up container networking: network 4f1c not found\n", $output, 'the error of docker start');
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function installationProvider(): array
    {
        return [
            'a prebuilt installation' => [''],
            'a source installation' => [self::PREBUILT_ARGS],
        ];
    }

    /**
     * Regression: a bundled database without a container (docker compose
     * down) keeps its data in the volume db_data, which the update's start
     * of 12.3 upgraded with no backup and no word. Nothing can dump it, so
     * the update stops before the pull, puts back the compose file it ran
     * with and says how to go on.
     */
    #[DataProvider('installationProvider')]
    public function testADatabaseWithoutAContainerStopsTheUpdateWhenItsLineMoves(string $composeArgs): void
    {
        $compose = 'docker compose' . ($composeArgs === '' ? '' : ' ' . $composeArgs);
        [$status, $output, $calls] = $this->runUpdate($composeArgs, [
            'STUB_DB_CONTAINER' => '',
            'STUB_IMAGE' => 'mariadb:12.3',
            'STUB_DATA_INFO' => '10.11.20-MariaDB',
        ]);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString(
            "  ✗ The bundled database (service db) has no container, so it cannot be backed up before MariaDB 12.3 upgrades its data directory of MariaDB 10.11, and the update stops before any image is pulled\n",
            $output
        );
        $this->assertStringContainsString(
            "  Start the database with the compose file it ran with, then run the update again, which backs it up first:\n"
                . "    {$compose} up -d db\n"
                . "  See the notes on MariaDB 12.3 in docs/updating.md.\n",
            $output
        );
        $this->assertContains('run --rm --pull never --network none --user 0 --entrypoint sh -v mdbf_db_data:/data:ro ghcr.io/ansilume/ansilume:latest -c cat /data/mariadb_upgrade_info 2>/dev/null || cat /data/mysql_upgrade_info', $calls, 'the line is read from the volume, without a pull');
        $this->assertStoppedBeforeThePull($composeArgs, $calls, $output);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function unknownDataProvider(): array
    {
        return [
            'no image is there to read the volume with' => [['STUB_LOCAL_IMAGES' => '', 'STUB_DATA_INFO' => '10.11.20-MariaDB'], 'nothing is read'],
            'the data directory has no upgrade info' => [['STUB_DATA_INFO' => ''], 'nothing is read'],
            'docker volume ls fails' => [['STUB_VOLUME_LS_EXIT' => '1'], 'no volume is looked into'],
        ];
    }

    /**
     * Where it cannot tell the line of the data, a database without a
     * container stops the update too: it fails closed.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('unknownDataProvider')]
    public function testADatabaseWithoutAContainerWhoseLineIsUnknownStopsTheUpdate(array $env, string $what): void
    {
        [$status, $output, $calls] = $this->runUpdate('', $env + ['STUB_DB_CONTAINER' => '', 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('upgrades its data directory of an unknown line, and the update stops before any image is pulled', $output, $what);
        $this->assertStoppedBeforeThePull('', $calls, $output);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function nothingToProtectProvider(): array
    {
        return [
            'the data is of the new line already (11 and later write mariadb_upgrade_info)' => [['STUB_DATA_INFO' => '12.3.4-MariaDB']],
            'the project has no volume db_data' => [['STUB_VOLUME' => '']],
        ];
    }

    /**
     * A database without a container whose data is of the new line, or
     * which has no volume at all, does not block the update.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('nothingToProtectProvider')]
    public function testADatabaseWithoutAContainerGoesOnWhenNothingMoves(array $env): void
    {
        [$status, $output, $calls] = $this->runUpdate('', $env + ['STUB_DB_CONTAINER' => '', 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $this->assertNoDump($calls);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * A database without a container and a new image that names no line:
     * the warning of a line it cannot tell, and the update goes on.
     */
    public function testADatabaseWithoutAContainerAndAnUnknownNewLineIsAWarning(): void
    {
        [$status, $output] = $this->runUpdate('', ['STUB_DB_CONTAINER' => '', 'STUB_IMAGE' => 'mariadb:lts', 'STUB_DATA_INFO' => '10.11.20-MariaDB']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('  ⚠ Could not tell whether the update moves the bundled MariaDB to another line (it has no container, its data is of 10.11, the new compose file names mariadb:lts).', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: string}>
     */
    public static function olderLineProvider(): array
    {
        return [
            'regression: 12.3 runs, the compose file of 2.17.2 names 10.11' => ['', ['STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:10.11'], '12.3', '10.11'],
            'an older minor of the same major' => ['', ['STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:12.2'], '12.3', '12.2'],
            'a source installation' => [self::PREBUILT_ARGS, ['STUB_MARIADB' => self::CLIENT_12_3, 'STUB_IMAGE' => 'mariadb:10.11'], '12.3', '10.11'],
            'a database without a container' => ['', ['STUB_DB_CONTAINER' => '', 'STUB_DATA_INFO' => '12.3.4-MariaDB', 'STUB_IMAGE' => 'mariadb:10.11'], '12.3', '10.11'],
            'a stopped container, by its data' => ['', ['STUB_DB_STATE' => 'exited', 'STUB_DATA_INFO' => '12.3.4-MariaDB', 'STUB_DB_IMAGE' => 'mariadb:12.3', 'STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:10.11'], '12.3', '10.11'],
            'a stopped container, by its image' => [self::PREBUILT_ARGS, ['STUB_DB_STATE' => 'exited', 'STUB_DB_IMAGE' => 'mariadb:12.3', 'STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:10.11'], '12.3', '10.11'],
        ];
    }

    /**
     * Regression: the update took any other line for a newer one. With 12.3
     * running and a compose file that names 10.11 it dumped, said that 10.11
     * upgrades the data directory, and started 10.11 on the upgraded data,
     * which fails ("FATAL ERROR: Upgrade failed") and restarts without end.
     * A move to an older line stops the update before anything is dumped,
     * pulled or started, and the compose file the stack ran with comes back.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('olderLineProvider')]
    public function testAMoveToAnOlderLineStopsTheUpdate(string $composeArgs, array $env, string $running, string $older): void
    {
        [$status, $output, $calls] = $this->runUpdate($composeArgs, $env);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString(
            "  ✗ The data of the bundled database is of MariaDB {$running}, and the new compose file names the older line {$older}, which cannot start on data that a newer line upgraded, so the update stops before any image is pulled\n",
            $output
        );
        $this->assertStringContainsString("  Keep the compose file that names mariadb:{$running}: see Going back in the notes on MariaDB {$running} in docs/updating.md.\n", $output);
        $this->assertStringNotContainsString('upgrades its data directory', $output);
        $this->assertSame([], $this->backups());
        $this->assertNoDump($calls);
        $this->assertNotContains('start dbcid', $calls, 'a stopped container is not started to learn its line');
        $this->assertStoppedBeforeThePull($composeArgs, $calls, $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function lineOrderProvider(): array
    {
        return [
            '10.11 before 12.3' => ['10.11', '12.3', true],
            '12.2 before 12.3' => ['12.2', '12.3', true],
            '12.3 after 10.11' => ['12.3', '10.11', false],
            '12.3 after 12.2' => ['12.3', '12.2', false],
            'by number, not by text: 10.11 after 10.9' => ['10.11', '10.9', false],
            'by number, not by text: 9.9 before 10.0' => ['9.9', '10.0', true],
            'the same line' => ['12.3', '12.3', false],
        ];
    }

    #[DataProvider('lineOrderProvider')]
    public function testLinesCompareByMajorThenMinor(string $line, string $other, bool $older): void
    {
        $script = $this->extract('/^mariadb_line_is_older\(\) \{\n.*?^\}\n/ms', 'mariadb_line_is_older()')
            . 'if mariadb_line_is_older "$1" "$2"; then echo older; else echo not; fi';
        $process = proc_open(['bash', '-c', "set -euo pipefail\n" . $script, 'bash', $line, $other], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame($older ? "older\n" : "not\n", $stdout);
    }

    /**
     * Regression (review): nothing compared the size of the database with
     * the free space before the dump, which could fill the disk of the
     * running stack. A dump that would not fit with a tenth more and 1024
     * MB to spare stops the update before it starts, with the numbers and
     * the way to back up by hand where there is room.
     */
    public function testTooLittleFreeSpaceStopsTheUpdateBeforeTheDump(): void
    {
        [$status, $output, $calls] = $this->runUpdate('', [
            'STUB_MARIADBD' => self::MARIADBD_10_11,
            'STUB_IMAGE' => 'mariadb:12.3',
            'STUB_DB_SIZE' => (string)(8 * 1073741824),
            'STUB_DF_AVAIL_KB' => (string)(6 * 1048576),
        ]);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString(
            "  ✗ Backing up the database failed (too little free space: {$this->directory} has 6144 MB free, and the dump needs about 10035 MB, the database's 8192 MB, a tenth more and 1024 MB for the running stack), so the update stops before any container is replaced\n",
            $output
        );
        $this->assertContains("df -Pk {$this->directory}", $calls);
        $this->assertStringContainsString('Back up the database by hand, where there is room for it', $output);
        $this->assertNoDump($calls);
        $this->assertSame([], glob($this->directory . '/backup-*') ?: []);
        $this->assertNotContains('compose pull', $calls);
        $this->assertNotContains('compose up -d', $calls);
    }

    /**
     * A dump that just fits goes on.
     */
    public function testADumpThatFitsGoesOn(): void
    {
        [$status, $output] = $this->runUpdate('', [
            'STUB_MARIADBD' => self::MARIADBD_10_11,
            'STUB_IMAGE' => 'mariadb:12.3',
            'STUB_DB_SIZE' => (string)(1000 * 1048576),
            'STUB_DF_AVAIL_KB' => (string)(2124 * 1024),
        ]);

        $this->assertSame(0, $status, $output);
        $this->assertCount(1, $this->backups());
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function unknownSpaceProvider(): array
    {
        return [
            'the size query fails' => [['STUB_DB_SIZE' => '']],
            'df fails' => [['STUB_DF_AVAIL_KB' => '']],
        ];
    }

    /**
     * Where it cannot tell the size or the free space, the update says so
     * and dumps: a dump that runs out of space stops it anyway.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('unknownSpaceProvider')]
    public function testAnUnknownSizeIsAWarningAndTheDumpGoesOn(array $env): void
    {
        [$status, $output] = $this->runUpdate('', $env + ['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString("  ⚠ Could not tell whether the dump fits into the free space of {$this->directory}: it goes on, and a dump that runs out of space stops the update.\n", $output);
        $this->assertCount(1, $this->backups());
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function signalProvider(): array
    {
        return [
            'Ctrl-C' => ['INT', 130],
            'kill' => ['TERM', 143],
            'the SSH session ends' => ['HUP', 129],
        ];
    }

    /**
     * Regression (review): an interrupted dump stayed behind under the name
     * of a good backup. It is written under a temporary name, which an
     * interruption removes, and nothing is pulled or started.
     */
    #[DataProvider('signalProvider')]
    public function testAnInterruptedDumpLeavesNoFile(string $signal, int $exit): void
    {
        [$status, $output, $calls] = $this->runUpdate('', [
            'STUB_MARIADBD' => self::MARIADBD_10_11,
            'STUB_IMAGE' => 'mariadb:12.3',
            'STUB_DUMP_SIGNAL' => $signal,
        ], "-- MariaDB dump 10.19  Distrib 10.11.20-MariaDB\nCREATE TABLE `job` (\n");

        $this->assertSame($exit, $status, $output);
        $this->assertStringEndsWith('.sql.partial', $this->dumpSeen(), 'the dump was written');
        $this->assertSame([], glob($this->directory . '/backup-*') ?: [], 'neither a backup nor its temporary name is left');
        $this->assertNotContains('compose pull', $calls);
        $this->assertNotContains('compose up -d', $calls);
        $this->assertSame([], $this->leftInTmp(), 'regression (verification of the move to 12.3): the copy of the compose file stayed in the temporary directory');
        $this->assertSame(self::NEW_COMPOSE, file_get_contents($this->directory . '/docker-compose.yml'), 'an interrupted backup keeps the new compose file, as a failed one does');
    }

    /**
     * Regression (verification of the move to 12.3): `compose ps -aq db`
     * lists the one-off containers of `docker compose run db` too, named
     * <project>-db-run-<id>, which sorts before ansilume_db, and the update
     * took the first: it ran docker start on an exited one-off, which ran
     * its command again (or a second mariadbd on the same volume), and
     * stopped with "did not start on the image it has (it is exited)"
     * while the db container ran. Only the container that compose labels
     * as no one-off is the database.
     */
    public function testAOneOffContainerOfTheDbServiceIsNotTheDatabase(): void
    {
        [$status, $output, $calls] = $this->runUpdate('', ['STUB_ONEOFF' => '1', 'STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $this->assertCount(1, $this->backups(), $output);
        $this->assertContains('inspect -f {{index .Config.Labels "com.docker.compose.oneoff"}} runcid', $calls, 'the one-off comes first');
        $this->assertNotContains('start runcid', $calls, 'the one-off is not started');
        $this->assertNotContains('start dbcid', $calls, 'the running db container is not started again');
        $this->assertStringNotContainsString('is stopped', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * A db service with one-off containers only has no container of its
     * own: the update looks at its volume, as after docker compose down.
     */
    public function testOnlyOneOffContainersAreNoContainer(): void
    {
        [$status, $output, $calls] = $this->runUpdate('', ['STUB_ONEOFF' => '1', 'STUB_DB_CONTAINER' => '', 'STUB_IMAGE' => 'mariadb:12.3', 'STUB_DATA_INFO' => '12.3.4-MariaDB']);

        $this->assertSame(0, $status, $output);
        $this->assertNotContains('start runcid', $calls);
        $this->assertNoDump($calls);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function stoppedDatabaseOfTheNewLineProvider(): array
    {
        return [
            'its data is of 12.3' => ['', ['STUB_DATA_INFO' => '12.3.4-MariaDB', 'STUB_DB_IMAGE' => 'mariadb:12.3']],
            'its image is 12.3, its data tells nothing' => [self::PREBUILT_ARGS, ['STUB_DB_IMAGE' => 'mariadb:12.3']],
            'regression: 10.11 restarts without end on data that 12.3 upgraded' => ['', ['STUB_DB_STATE' => 'restarting', 'STUB_DB_IMAGE' => 'mariadb:10.11', 'STUB_DATA_INFO' => '12.3.4-MariaDB']],
        ];
    }

    /**
     * Regression (verification of the move to 12.3): a stopped db container
     * was started before the update knew whether the line moves, so an
     * update from 12.3 to 12.3 stopped with exit 1 when that container
     * could not start (a pruned network, a slow crash recovery, a
     * configuration the new release fixes), where `up -d` would have made
     * it anew; and 10.11 restarting without end on data that 12.3 upgraded
     * blocked the update to 12.3 that repairs it. The line of the data,
     * else of the image, decides first: of the new line, the container is
     * not started and the update goes on.
     *
     * @param array<string, string> $env
     */
    #[DataProvider('stoppedDatabaseOfTheNewLineProvider')]
    public function testAStoppedDatabaseOfTheNewLineIsNotStarted(string $composeArgs, array $env): void
    {
        [$status, $output, $calls] = $this->runUpdate($composeArgs, $env + [
            'STUB_DB_STATE' => 'exited',
            'STUB_START_EXIT' => '1',
            'STUB_IMAGE' => 'mariadb:12.3',
        ]);

        $this->assertSame(0, $status, $output);
        $this->assertNotContains('start dbcid', $calls, 'the container is not started');
        $this->assertSame([], $this->backups());
        $this->assertNoDump($calls);
        $this->assertStringNotContainsString('is stopped', $output);
        $this->assertStringNotContainsString('did not start', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * Regression (second verification of the move to 12.3): with an image
     * whose tag names no line (mariadb:lts, a digest) the update cannot tell
     * a move, and a start of the stopped container would only have led to
     * that warning, never to a dump; yet a container that could not start
     * stopped the update. It warns and goes on without a start.
     */
    public function testAStoppedDatabaseIsNotStartedForAnImageWithoutALine(): void
    {
        [$status, $output, $calls] = $this->runUpdate('', [
            'STUB_DB_STATE' => 'exited',
            'STUB_START_EXIT' => '1',
            'STUB_DATA_INFO' => '12.3.4-MariaDB',
            'STUB_DB_IMAGE' => 'mariadb:12.3',
            'STUB_IMAGE' => 'mariadb:lts',
        ]);

        $this->assertSame(0, $status, $output);
        $this->assertNotContains('start dbcid', $calls, 'the container is not started');
        $this->assertSame([], $this->backups());
        $this->assertNoDump($calls);
        $this->assertStringContainsString('Could not tell whether the update moves the bundled MariaDB to another line (its stopped container is of 12.3, the new compose file names mariadb:lts)', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * Regression (verification of the move to 12.3): 10.11 restarting
     * without end on data that 12.3 upgraded is running for a moment
     * between its restarts; the update caught it then, dumped it and called
     * the file "the only way back to MariaDB 10.11", although its data was
     * of 12.3. A server whose data is of the new line already is not
     * dumped.
     */
    public function testAServerOnDataOfTheNewLineIsNotDumped(): void
    {
        [$status, $output, $calls] = $this->runUpdate('', ['STUB_MARIADBD' => self::MARIADBD_10_11, 'STUB_DATA_INFO' => '12.3.4-MariaDB', 'STUB_IMAGE' => 'mariadb:12.3']);

        $this->assertSame(0, $status, $output);
        $this->assertSame([], $this->backups());
        $this->assertNoDump($calls);
        $this->assertStringNotContainsString('only way back', $output);
        $this->assertStringEndsWith("  ✓ Containers updated\n" . self::GOES_ON . "\n", $output);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function startSecondsProvider(): array
    {
        return [
            'regression: a word' => ['abc'],
            'a negative number' => ['-5'],
            'a number with a unit' => ['30s'],
            'regression: a number beyond the shell\'s integers' => ['99999999999999999999'],
        ];
    }

    /**
     * Regression (verification of the move to 12.3): a MARIADB_START_SECONDS
     * that is no whole number made the test of the wait fail inside its
     * condition, which read as "not yet", so the wait for a container that
     * stays starting never ended. Such a value counts as the default, 120.
     */
    #[DataProvider('startSecondsProvider')]
    public function testAStartTimeThatIsNoWholeNumberIsTheDefault(string $seconds): void
    {
        [$status, $output, $calls] = $this->runUpdate('', [
            'STUB_DB_STATE' => 'exited',
            'STUB_HEALTH' => 'starting',
            'STUB_IMAGE' => 'mariadb:12.3',
            'MARIADB_START_SECONDS' => $seconds,
        ]);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('did not start on the image it has (not healthy after 120 seconds)', $output);
        $this->assertCount(60, array_keys($calls, 'sleep 2', true), 'it waits 120 seconds');
    }

    /**
     * When the compose file cannot be copied back, the warning names the
     * copy, which stays: the EXIT trap leaves it.
     */
    public function testACopyThatCannotGoBackStays(): void
    {
        [$status, $output] = $this->runUpdate('', ['STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:10.11', 'STUB_CP_FAIL' => '1']);

        $this->assertSame(1, $status, $output);
        $left = $this->leftInTmp();
        $this->assertCount(1, $left, $output);
        $this->assertSame(self::OLD_COMPOSE, file_get_contents($left[0]));
        $this->assertStringContainsString("  ⚠ Could not put back docker-compose.yml from before the update: copy it from {$left[0]} before you start the stack.\n", $output);
    }

    /**
     * When the checkout of a source installation cannot go back, the update
     * says how to take it back.
     */
    public function testACheckoutThatCannotGoBackIsNamed(): void
    {
        [$status, $output] = $this->runUpdate(self::PREBUILT_ARGS, ['STUB_MARIADBD' => self::MARIADBD_12_3, 'STUB_IMAGE' => 'mariadb:10.11', 'STUB_GIT_RESET_EXIT' => '1']);

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('  ⚠ Could not take the checkout back to ' . self::PREVIOUS_REVISION . ', the commit before the update: run git reset --keep ' . self::PREVIOUS_REVISION . " before you start the stack.\n", $output);
    }

    /**
     * The update keeps what the stack ran with before it replaces the
     * compose file: the commit before the git pull of a source installation,
     * a copy of the compose file before the download of a prebuilt one.
     */
    public function testTheUpdateKeepsTheComposeFileItRanWith(): void
    {
        $quickstart = $this->quickstart();
        $revision = strpos($quickstart, '        PREVIOUS_REVISION=$(git rev-parse HEAD 2>/dev/null || true)');
        $pull = strpos($quickstart, '        git pull --ff-only');
        $copy = strpos($quickstart, "        if [ -f \"\$COMPOSE_FILE\" ]; then\n            keep_previous_compose_file\n        fi\n");
        $download = strpos($quickstart, '        curl -fsSL \\' . "\n" . '            "https://raw.githubusercontent.com/ansilume/ansilume/${COMPOSE_DOWNLOAD_REF}/docker-compose.prebuilt.yml" \\' . "\n" . '            -o "$COMPOSE_FILE"');
        $this->assertIsInt($revision);
        $this->assertIsInt($pull);
        $this->assertIsInt($copy);
        $this->assertIsInt($download);
        $this->assertGreaterThan($revision, $pull);
        $this->assertGreaterThan($copy, $download);
    }

    /**
     * Regression (review): a source installation is a git checkout, whose
     * .gitignore did not name the dumps, so a backup of the whole database
     * could be committed with `git add .`.
     */
    public function testTheDumpsAreLeftOutOfGit(): void
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/.gitignore');
        $this->assertIsString($content);
        $lines = preg_split('/\R/', $content) ?: [];
        foreach (['/backup-mariadb-*.sql', '/backup-mariadb-*.sql.partial', '/backup.sql'] as $pattern) {
            $this->assertContains($pattern, $lines);
        }
    }

    /**
     * What a stop before the pull leaves: nothing pulled or started, no
     * dump, and the compose file the stack ran with, put back in a prebuilt
     * installation, the checkout taken back in a source one.
     *
     * @param list<string> $calls
     */
    private function assertStoppedBeforeThePull(string $composeArgs, array $calls, string $output): void
    {
        $compose = 'compose' . ($composeArgs === '' ? '' : ' ' . $composeArgs);
        $this->assertNotContains("{$compose} pull", $calls, 'nothing is pulled');
        $this->assertNotContains("{$compose} up -d", $calls, 'no container is replaced');
        $this->assertSame([], glob($this->directory . '/backup-*') ?: []);
        $this->assertStringNotContainsString(self::GOES_ON, $output);
        if ($composeArgs === '') {
            $this->assertSame(self::OLD_COMPOSE, file_get_contents($this->directory . '/docker-compose.yml'), 'the compose file the stack ran with is back');
            $this->assertSame([], $this->leftInTmp(), 'and its copy is removed');
            $this->assertStringContainsString(self::COMPOSE_PUT_BACK, $output);
        } else {
            $this->assertContains('git reset -q --keep ' . self::PREVIOUS_REVISION, $calls, 'the checkout goes back to the commit it had');
        }
    }

    /**
     * The mode and the path of the file mariadb-dump wrote into, as the
     * stand-in saw them while it wrote.
     */
    private function dumpSeen(): string
    {
        $seen = $this->directory . '/stubs/dump-seen';

        return is_file($seen) ? trim((string)file_get_contents($seen)) : '';
    }

    /**
     * What is left in the temporary directory of the update: the copy of
     * the compose file the stack ran with, while it is there.
     *
     * @return list<string>
     */
    private function leftInTmp(): array
    {
        return glob($this->directory . '/tmp/*') ?: [];
    }

    /**
     * @param list<string> $calls
     */
    private function assertNoDump(array $calls): void
    {
        foreach ($calls as $call) {
            $this->assertStringNotContainsString('mariadb-dump', $call);
        }
    }

    /**
     * @return list<string>
     */
    private function backups(): array
    {
        return glob($this->directory . '/backup-*') ?: [];
    }

    /**
     * Runs the update from the backup to "Containers updated" in the
     * installation's directory under umask 022, with the quickstart's
     * helpers and the stand-ins: a prebuilt installation (no compose
     * arguments) whose docker-compose.yml the update copied with
     * keep_previous_compose_file (into tmp/, its TMPDIR) before it wrote the
     * new one there, a source one whose git pull moved the checkout from
     * PREVIOUS_REVISION.
     *
     * @param array<string, string> $env
     * @return array{0: int, 1: string, 2: list<string>} exit status, output without colours, the docker, df, git and sleep calls
     */
    private function runUpdate(string $composeArgs, array $env, string $dump = self::DUMP): array
    {
        file_put_contents($this->directory . '/dump.sql', $dump);
        $prebuilt = $composeArgs === '';
        file_put_contents($this->directory . '/docker-compose.yml', $prebuilt ? self::OLD_COMPOSE : self::NEW_COMPOSE);
        file_put_contents($this->directory . '/new-compose.yml', self::NEW_COMPOSE);
        // proc_open() leaves out a variable whose value is empty.
        $script = "set -euo pipefail\numask 022\nHARNESS_PID=\$\$\nexport HARNESS_PID\n"
            . "COMPOSE_ARGS=\"\${COMPOSE_ARGS:-}\"\nPREVIOUS_COMPOSE_FILE=\"\${PREVIOUS_COMPOSE_FILE:-}\"\nPREVIOUS_REVISION=\"\${PREVIOUS_REVISION:-}\"\n"
            . $this->extract('/^RED=.*?^die\(\)[^\n]*\n/ms', 'the output helpers');
        foreach (['show_compose_output', 'start_containers'] as $function) {
            $script .= $this->extract('/^' . $function . '\(\) \{\n.*?^\}\n/ms', $function . '()');
        }
        $script .= $this->extract('/^# ── Helper: back up the database before MariaDB moves to another line ──.*?(?=^# ── Helper: wait for app container health)/ms', 'the backup helpers')
            . "ensure_redis_password() { :; }\n"
            . ($prebuilt ? "keep_previous_compose_file\ncat new-compose.yml > \"\$COMPOSE_FILE\"\n" : '')
            . $this->extract('/^    # ── Backup before a move of the MariaDB line ──\n.*?^    ok "Containers updated"\n/ms', 'the backup and the start of the update')
            . 'echo "' . self::GOES_ON . "\"\n";

        [$status, $output] = $this->bash($script, $env + [
            'VERBOSE' => '0',
            'INSTALL_DIR' => $this->directory,
            'COMPOSE_CMD' => 'docker compose',
            'COMPOSE_ARGS' => $composeArgs,
            'COMPOSE_FILE' => $prebuilt ? 'docker-compose.yml' : 'docker-compose.prebuilt.yml',
            'TMPDIR' => $this->directory . '/tmp',
            'PREVIOUS_REVISION' => $prebuilt ? '' : self::PREVIOUS_REVISION,
            'STUB_GIT_HEAD' => self::PULLED_REVISION,
            'STUB_CALLS' => $this->directory . '/calls',
            'STUB_DIR' => $this->directory . '/stubs',
            'STUB_SERVICES' => 'app nginx redis db',
            'STUB_DB_CONTAINER' => '1',
            'STUB_DB_STATE' => 'running',
            'STUB_HEALTH' => 'healthy',
            'STUB_VOLUME' => 'mdbf_db_data',
            'STUB_LOCAL_IMAGES' => 'ghcr.io/ansilume/ansilume:latest',
            'STUB_DB_SIZE' => '1048576',
            'STUB_DF_AVAIL_KB' => '104857600',
            'STUB_DUMP_FILE' => $this->directory . '/dump.sql',
            'STUB_DUMP_EXIT' => '0',
        ]);
        unlink($this->directory . '/dump.sql');
        unlink($this->directory . '/new-compose.yml');
        $calls = is_file($this->directory . '/calls') ? (string)file_get_contents($this->directory . '/calls') : '';

        return [$status, $output, preg_split('/\n/', $calls, -1, PREG_SPLIT_NO_EMPTY) ?: []];
    }

    private function call(string $function, string $argument): string
    {
        $script = $this->extract('/^' . $function . '\(\) \{\n.*?^\}\n/ms', $function . '()') . $function . ' "$1"';
        $process = proc_open(['bash', '-c', "set -euo pipefail\n" . $script, 'bash', $argument], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stderr);

        return $stdout;
    }

    /**
     * @param array<string, string> $env
     * @return array{0: int, 1: string} exit status, stdout and stderr without colours
     */
    private function bash(string $script, array $env): array
    {
        $process = proc_open(
            ['bash', '-c', $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->directory,
            ['PATH' => $this->directory . '/stubs:' . (string)getenv('PATH')] + $env
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string)preg_replace('/\e\[[0-9;]*m/', '', $output)];
    }

    private function extract(string $pattern, string $what): string
    {
        $this->assertSame(1, preg_match($pattern, $this->quickstart(), $match), "Could not extract {$what} from bin/quickstart");

        return $match[0];
    }

    private function quickstart(): string
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/bin/quickstart');
        $this->assertIsString($content);

        return $content;
    }
}
