<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/diagnose reports the release of the bundled MariaDB (the compose
 * service db): the compose files name the line, mariadb:10.11, so every pull
 * brings its newest release, but a database started without a pull keeps the
 * release it had, which `docker compose ps` and Image Versions do not show.
 * A release older than MARIADB_MIN_VERSION, which lacks the security fixes of
 * 10.11.20 (13 CVEs of 10.11.19, CVSS 4.4 to 7.5), is a warning with the
 * command that pulls the newest of the line, in the form of the compose file
 * that started the database; a release it cannot read is a warning too, and
 * neither ends the run. An external database is the operator's own.
 *
 * Regression (2.16.3): nothing told an operator whose prebuilt installation
 * still ran MariaDB 10.11.19 after the release of 10.11.20 that it lacked
 * the fixes, nor how to get them.
 */
class DiagnoseMariadbVersionTest extends TestCase
{
    /** The release with the security fixes of 2026-11-16. */
    private const CURRENT = '10.11.20';

    private const MARIADBD_CURRENT = 'mariadbd  Ver 10.11.20-MariaDB-ubu2204 for debian-linux-gnu on x86_64 (mariadb.org binary distribution)';

    private const MARIADBD_OLD = 'mariadbd  Ver 10.11.19-MariaDB-ubu2204 for debian-linux-gnu on x86_64 (mariadb.org binary distribution)';

    private const MARIADB_CLIENT_OLD = 'mariadb  Ver 15.1 Distrib 10.11.9-MariaDB, for debian-linux-gnu (x86_64) using  EditLine wrapper';

    private const OK = '  ✓ MariaDB 10.11.20 (service db): 10.11.20 or newer, with the security fixes of its line';

    private const OLD = 'MariaDB %s of the bundled database is older than 10.11.20 and lacks its security fixes';

    private const FIX = ': pull the newest 10.11 with: %1$s pull db && %1$s up -d db (the data stays in its volume)';

    private const UNREADABLE = '  ⚠ Could not read the MariaDB release of the bundled database (service db), see it with: %1$s exec db mariadb --version.'
        . ' Older than 10.11.20 lacks security fixes; the newest 10.11 comes with: %1$s pull db && %1$s up -d db (the data stays in its volume)';

    private const EXTERNAL = '  No bundled database (service db): keep your own database on a supported MariaDB or MySQL release with its security fixes';

    private const DOWN = '  ⚠ The bundled database (service db) is down, so its MariaDB release is unknown';

    private const PREBUILT = 'docker compose -f docker-compose.prebuilt.yml';

    private const PLAIN = 'docker compose';

    private const STUBS = [
        'docker' => <<<'BASH'
            #!/usr/bin/env bash
            # docker for DiagnoseMariadbVersionTest: a stack of app, nginx and, with
            # STUB_DB, the service db, whose container dbcid runs with STUB_DB_RUNS.
            # STUB_MARIADBD and STUB_MARIADB: what mariadbd --version and mariadb --version
            # print in it, both fail without; STUB_CONFIG_FILES: the compose files that
            # started it, as its label names them. Other calls print nothing.
            case "$*" in
                "version --format {{.Server.Version}}") echo "27.3.1" ;;
                "compose version") echo "Docker Compose version v2.29.7" ;;
                "compose version --short") echo "2.29.7" ;;
                "compose config --services")
                    printf 'app\nnginx\n'
                    if [ -n "${STUB_DB:-}" ]; then
                        echo db
                    fi ;;
                "compose ps -q" | "compose ps -q db")
                    if [ -n "${STUB_DB_RUNS:-}" ]; then
                        echo dbcid
                    fi ;;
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
                'inspect --format {{index .Config.Labels "com.docker.compose.project.config_files"}} dbcid')
                    echo "${STUB_CONFIG_FILES:-}" ;;
            esac
            BASH,
        'free' => "#!/usr/bin/env bash\necho 'Mem:           15843        4987        1234         456        9621       10531'",
        'df' => "#!/usr/bin/env bash\necho 'Filesystem Size Used Avail Use% Mounted on'\necho '/dev/sda1 98G 40G 54G 43% /'",
        'uptime' => "#!/usr/bin/env bash\necho 'up 3 days'",
        'curl' => "#!/usr/bin/env bash\nexit 7",
        'ss' => "#!/usr/bin/env bash\nexit 0",
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/diagnose-mariadb-' . uniqid('', true);
        mkdir($this->directory . '/stubs', 0o755, true);
        copy(dirname(__DIR__, 3) . '/bin/diagnose', $this->directory . '/diagnose');
        file_put_contents($this->directory . '/docker-compose.yml', "services:\n  db:\n    image: mariadb:10.11\n");
        file_put_contents($this->directory . '/.env', "DB_HOST=db\nREDIS_PASSWORD=x\n");
        foreach (self::STUBS as $name => $script) {
            file_put_contents($this->directory . '/stubs/' . $name, $script . "\n");
            chmod($this->directory . '/stubs/' . $name, 0o755);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        foreach (glob($this->directory . '/stubs/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory . '/stubs');
        rmdir($this->directory);
    }

    public function testACurrentReleaseIsOk(): void
    {
        [$status, $output] = $this->runDiagnose(['STUB_DB' => '1', 'STUB_DB_RUNS' => '1', 'STUB_MARIADBD' => self::MARIADBD_CURRENT]);

        $this->assertStringContainsString(self::OK . "\n", $this->imageVersions($output));
        $this->assertStringNotContainsString('database:', $this->summary($output));
        $this->assertReachesItsEnd($status, $output);
    }

    /**
     * An installation the quickstart made from source started the database
     * from docker-compose.prebuilt.yml: the command names it with -f, as a
     * plain docker compose there names the development stack. An override
     * listed with it is named too (regression: the command named the
     * prebuilt file alone, and as -f takes precedence over COMPOSE_FILE,
     * `up -d db` recreated the database without the override's settings):
     * a file beside the prebuilt one by its name, any other by its path.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function composeFilesProvider(): array
    {
        return [
            'the quickstart from source' => ['/opt/ansilume/docker-compose.prebuilt.yml', self::PREBUILT],
            'the prebuilt file with an override' => ['/opt/ansilume/docker-compose.prebuilt.yml,/opt/ansilume/docker-compose.override.yml', self::PREBUILT . ' -f docker-compose.override.yml'],
            'an override listed first' => ['/opt/ansilume/docker-compose.override.yml,/opt/ansilume/docker-compose.prebuilt.yml', 'docker compose -f docker-compose.override.yml -f docker-compose.prebuilt.yml'],
            'an override in another directory' => ['/opt/ansilume/docker-compose.prebuilt.yml,/etc/ansilume/db.yml', self::PREBUILT . ' -f /etc/ansilume/db.yml'],
            'an override in a directory below' => ['/opt/ansilume/docker-compose.prebuilt.yml,/opt/ansilume/local/db.yml', self::PREBUILT . ' -f /opt/ansilume/local/db.yml'],
            'the quickstart, or the deploy role' => ['/opt/ansilume/docker-compose.yml', self::PLAIN],
            'a source installation with an override' => ['/srv/ansilume/docker-compose.yml,/srv/ansilume/docker-compose.override.yml', self::PLAIN],
            'a file of another name' => ['/opt/ansilume/my-docker-compose.prebuilt.yml.bak', self::PLAIN],
            'no label' => ['', self::PLAIN],
        ];
    }

    #[DataProvider('composeFilesProvider')]
    public function testRegressionAnOlderReleaseWarnsWithTheCommandThatPullsTheNewest(string $files, string $compose): void
    {
        [$status, $output] = $this->runDiagnose([
            'STUB_DB' => '1',
            'STUB_DB_RUNS' => '1',
            'STUB_MARIADBD' => self::MARIADBD_OLD,
            'STUB_CONFIG_FILES' => $files,
        ]);

        $problem = sprintf(self::OLD, '10.11.19');
        $this->assertStringContainsString('  ⚠ ' . $problem . sprintf(self::FIX, $compose) . "\n", $this->imageVersions($output));
        $this->assertStringContainsString("  ⚠ database: {$problem} (see Image Versions)\n", $this->summary($output));
        $this->assertReachesItsEnd($status, $output);
    }

    /**
     * Without mariadbd, as in an image of another make, the client names
     * the release; 10.11.9 is older than 10.11.20, whatever its text.
     */
    public function testTheClientNamesTheReleaseWhereMariadbdDoesNot(): void
    {
        [$status, $output] = $this->runDiagnose(['STUB_DB' => '1', 'STUB_DB_RUNS' => '1', 'STUB_MARIADB' => self::MARIADB_CLIENT_OLD]);

        $this->assertStringContainsString('  ⚠ ' . sprintf(self::OLD, '10.11.9') . sprintf(self::FIX, self::PLAIN) . "\n", $this->imageVersions($output));
        $this->assertReachesItsEnd($status, $output);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function unreadableProvider(): array
    {
        return [
            'neither program runs' => [[]],
            'an answer without a MariaDB release' => [['STUB_MARIADBD' => 'mysqld  Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)']],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('unreadableProvider')]
    public function testAReleaseItCannotReadIsAWarningAndTheRunGoesOn(array $env): void
    {
        [$status, $output] = $this->runDiagnose(['STUB_DB' => '1', 'STUB_DB_RUNS' => '1', 'STUB_CONFIG_FILES' => '/x/docker-compose.prebuilt.yml'] + $env);

        $this->assertStringContainsString(sprintf(self::UNREADABLE, self::PREBUILT) . "\n", $this->imageVersions($output));
        $this->assertStringNotContainsString('✗', $this->imageVersions($output), 'no failure');
        $this->assertStringNotContainsString('database:', $this->summary($output));
        $this->assertReachesItsEnd($status, $output);
    }

    public function testAnExternalDatabaseIsTheOperatorsOwn(): void
    {
        [$status, $output] = $this->runDiagnose();

        $this->assertStringContainsString(self::EXTERNAL . "\n", $this->imageVersions($output));
        $this->assertStringNotContainsString('database:', $this->summary($output));
        $this->assertReachesItsEnd($status, $output);
    }

    public function testABundledDatabaseThatIsDownHasNoKnownRelease(): void
    {
        [$status, $output] = $this->runDiagnose(['STUB_DB' => '1']);

        $this->assertStringContainsString(self::DOWN . "\n", $this->imageVersions($output));
        $this->assertStringNotContainsString(self::EXTERNAL, $output);
        $this->assertReachesItsEnd($status, $output);
    }

    /**
     * The comparison of releases, part by part as numbers: 10.11.9 is older
     * than 10.11.20, which a comparison of the text gets wrong.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function releaseProvider(): array
    {
        return [
            'the minimum' => [self::CURRENT, true],
            'a newer patch release' => ['10.11.21', true],
            'a two-digit patch release' => ['10.11.100', true],
            'a newer line' => ['11.4.2', true],
            'an older patch release' => ['10.11.19', false],
            'a one-digit patch release' => ['10.11.9', false],
            'an older line' => ['10.6.30', false],
        ];
    }

    #[DataProvider('releaseProvider')]
    public function testReleasesCompareAsNumbers(string $release, bool $atLeast): void
    {
        $script = $this->extractFunction('version_at_least') . "\nversion_at_least " . escapeshellarg($release) . ' ' . self::CURRENT;

        $this->assertSame($atLeast ? 0 : 1, $this->bash($script));
    }

    /**
     * The minimum is the release of the last security fixes of the line.
     */
    public function testTheMinimumIsTheReleaseWithTheFixes(): void
    {
        $this->assertMatchesRegularExpression('/^MARIADB_MIN_VERSION=' . preg_quote(self::CURRENT, '/') . '$/m', $this->diagnose());
    }

    /**
     * @param array<string, string> $env
     * @return array{0: int, 1: string} exit code, output without colours
     */
    private function runDiagnose(array $env = []): array
    {
        $process = proc_open(
            ['bash', $this->directory . '/diagnose'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->directory,
            ['PATH' => $this->directory . '/stubs:' . (string)getenv('PATH'), 'HOME' => $this->directory] + $env
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string)preg_replace('/\e\[[0-9;]*m/', '', $output)];
    }

    private function assertReachesItsEnd(int $status, string $output): void
    {
        $this->assertStringEndsWith("\nEnd of diagnostics.\n", $output, $output);
        $this->assertSame(0, $status, $output);
        $this->assertDoesNotMatchRegularExpression('/diagnose: line \d+: /', $output, 'no shell errors');
    }

    private function imageVersions(string $output): string
    {
        return $this->between($output, '═══ Image Versions ═══', '═══ Network Connectivity ═══');
    }

    private function summary(string $output): string
    {
        return $this->between($output, '═══ Diagnosis Summary ═══', 'End of diagnostics.');
    }

    private function between(string $output, string $from, string $to): string
    {
        $start = strpos($output, $from);
        $this->assertIsInt($start, "No {$from}: {$output}");
        $end = strpos($output, $to, $start);
        $this->assertIsInt($end, "No {$to} after {$from}: {$output}");

        return substr($output, $start, $end - $start);
    }

    private function diagnose(): string
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/bin/diagnose');
        $this->assertIsString($content);

        return $content;
    }

    private function extractFunction(string $name): string
    {
        $this->assertSame(
            1,
            preg_match('/^' . preg_quote($name, '/') . '\(\) \{.*?\n\}/ms', $this->diagnose(), $m),
            "could not extract {$name}() from bin/diagnose"
        );

        return $m[0];
    }

    /**
     * The exit code of $script under bash with set -euo pipefail.
     */
    private function bash(string $script): int
    {
        $process = proc_open(['bash', '-c', "set -euo pipefail\n" . $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($process);

        return proc_close($process);
    }
}
