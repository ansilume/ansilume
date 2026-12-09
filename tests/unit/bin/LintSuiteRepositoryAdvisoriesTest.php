<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real bin/tests-lint.sh from a copy in a directory of its own,
 * without a Docker stack, with a stand-in for php whose run of
 * tests/repository-advisories.php prints what the case gives it and exits
 * with the case's code, as the script does: 0 when no repository advisory
 * affects a locked package, 1 with "Found N repository advisories …", 2
 * when it did not complete, 255 on a fatal error.
 *
 * Regression: composer audit, the only check of the dependencies, knew none
 * of the advisories that the maintainers of phpdotenv (four), egulias (high),
 * predis and pdepend had published in their repositories, and the lint
 * suite passed the lock of 2.16.4 that held all of them. The check judges
 * the script by its exit code, so a run that did not complete never passes.
 */
class LintSuiteRepositoryAdvisoriesTest extends TestCase
{
    private const TOKEN = 'ghp_suite0123456789abcdefghijklmnopqrstu';

    private const STUB_DOCKER = "#!/usr/bin/env bash\n# docker for LintSuiteRepositoryAdvisoriesTest: no stack.\nexit 1\n";

    /**
     * docker for the test with a stack: compose exec runs the command here,
     * with only the variables it names with -e, as Docker hands them to the
     * container; the run of the advisory script records its arguments.
     */
    private const STUB_DOCKER_STACK = <<<'BASH'
        #!/usr/bin/env bash
        # docker for LintSuiteRepositoryAdvisoriesTest: a stack whose app runs here.
        [ "${1:-} ${2:-}" = 'compose ps' ] && { echo 0123456789ab; exit 0; }
        [ "${1:-} ${2:-}" = 'compose exec' ] || exit 0
        argv="$*"
        shift 2
        names=()
        while [ $# -gt 0 ] && [ "$1" != app ]; do
            if [ "$1" = -e ]; then names+=("$2"); shift; fi
            shift
        done
        shift
        passed=()
        for name in "${names[@]}"; do passed+=("$name=${!name-}"); done
        [ "${1:-} ${2:-}" = 'php tests/repository-advisories.php' ] && printf '%s' "$argv" > "$STUBS/advisories.argv"
        exec env -i PATH="$PATH" STUBS="$STUBS" REAL_PHP="$REAL_PHP" HOME="$HOME" "${passed[@]}" "$@"
        BASH;

    /** composer for the test: validate and audit pass. */
    private const STUB_COMPOSER = "#!/usr/bin/env bash\ncase \"\$1\" in validate) ;; audit) echo 'No security vulnerability advisories found.' ;; *) exit 99 ;; esac\n";

    /**
     * php for the test: the advisory script prints $STUBS/advisories.out
     * and exits with $STUBS/advisories.rc, and writes the token it was
     * given to $STUBS/token; every other run is the real php.
     */
    private const STUB_PHP = <<<'BASH'
        #!/usr/bin/env bash
        # php for LintSuiteRepositoryAdvisoriesTest.
        if [ "${1:-}" = tests/repository-advisories.php ]; then
            printf '%s' "${GITHUB_TOKEN-unset}" > "$STUBS/token"
            cat "$STUBS/advisories.out"
            exit "$(cat "$STUBS/advisories.rc")"
        fi
        exec "$REAL_PHP" "$@"
        BASH;

    /** ShellCheck and ansible-lint for the test: nothing to report. */
    private const STUB_QUIET = "#!/usr/bin/env bash\nexit 0\n";

    /** Two advisories, as the script prints them. */
    private const FOUND = "Found 2 repository advisories affecting the locked packages:\n"
        . "  egulias/email-validator 4.0.4: GHSA-9H5M-6MJ8-8R36 (high, affected >= 1.0.0, <= 4.0.4) RFCValidation accepts any bytes after a domain-literal, including CRLF that reaches SMTP commands; https://github.com/egulias/EmailValidator/security/advisories/GHSA-9h5m-6mj8-8r36\n"
        . "  pdepend/pdepend 3.0.0 (require-dev): GHSA-3V6P-9FW4-W68R (low, affected = 3.0.0) Repository-controlled cache symlink lets a contributor delete files outside the cache root; https://github.com/pdepend/pdepend/security/advisories/GHSA-3v6p-9fw4-w68r\n";

    private const FOUND_CHECK = 'Repository advisories affect locked packages';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/lint-suite-advisories-' . uniqid('', true);
        mkdir($this->directory . '/repo/bin', 0o700, true);
        mkdir($this->directory . '/stubs', 0o700, true);
        foreach (['tests-lint.sh', 'tests-common.sh'] as $script) {
            $this->executable('repo/bin/' . $script, (string)file_get_contents(dirname(__DIR__, 3) . '/bin/' . $script));
        }
        $this->executable('stubs/docker', self::STUB_DOCKER);
        $this->executable('stubs/composer', self::STUB_COMPOSER);
        $this->executable('stubs/php', self::STUB_PHP . "\n");
        $this->executable('stubs/shellcheck', self::STUB_QUIET);
        $this->executable('stubs/ansible-lint', self::STUB_QUIET);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    public function testRegressionAdvisoriesOfTheRepositoriesFailTheSuite(): void
    {
        [$status, $suite] = $this->runSuite(1, self::FOUND);

        $this->assertStringContainsString('✘  ' . self::FOUND_CHECK . "\n     Found 2 repository advisories affecting the locked packages:\n", $suite);
        $this->assertStringContainsString('GHSA-9H5M-6MJ8-8R36 (high', $suite, 'every advisory is listed');
        $this->assertStringContainsString('pdepend/pdepend 3.0.0 (require-dev): GHSA-3V6P-9FW4-W68R', $suite);
        $this->assertListedAsFailed(self::FOUND_CHECK, $suite);
        $this->assertSame(1, $status, $suite);
    }

    public function testOneAdvisoryFailsTheSuiteToo(): void
    {
        [$status, $suite] = $this->runSuite(1, "Found 1 repository advisory affecting the locked packages:\n  a/b 1.0: GHSA-2222-3333-4444\n");

        $this->assertListedAsFailed(self::FOUND_CHECK, $suite);
        $this->assertSame(1, $status, $suite);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function incompleteProvider(): array
    {
        $limit = 'The repository advisories could not be checked: a/b: GitHub refused the request for its rate limit (HTTP 403).';

        return [
            'GitHub\'s rate limit' => [2, $limit . "\n", $limit],
            'a fatal error without output' => [255, '', '(no output)'],
            'an exit 1 without its line' => [1, "PHP Warning: something\n", 'PHP Warning: something'],
            'an exit 0 is no exit 1' => [3, self::FOUND, 'Found 2 repository advisories'],
        ];
    }

    /**
     * A check that did not complete never passes, and is never reported as
     * advisories.
     */
    #[DataProvider('incompleteProvider')]
    public function testRegressionACheckThatDidNotCompleteFails(int $exitCode, string $output, string $shown): void
    {
        [$status, $suite] = $this->runSuite($exitCode, $output);

        $this->assertListedAsFailed("Repository advisory check did not complete (exit {$exitCode})", $suite);
        $this->assertStringContainsString($shown, $suite);
        $this->assertStringNotContainsString('No repository advisories affect', $suite);
        $this->assertStringNotContainsString('✘  ' . self::FOUND_CHECK, $suite);
        $this->assertSame(1, $status, $suite);
    }

    /** A clean check passes and keeps the advisories it ignores in sight. */
    public function testACleanCheckPasses(): void
    {
        $ignored = 'predis/predis v3.8.0: GHSA-9GPG-4H23-3W4Q (medium, affected >= 3.0.0-RC1) Cluster transaction abort leaves MULTI open; https://github.com/predis/predis/security/advisories/GHSA-9gpg-4h23-3w4q Ignored: no cluster.';
        [, $suite] = $this->runSuite(0, $ignored . "\nNo repository advisory affects the 102 locked packages (102 repositories).\n");

        $this->assertStringContainsString("✔  No repository advisories affect the locked packages\n     {$ignored}\n", $suite);
        $this->assertStringNotContainsString('Repository advisor', $suite);
        $this->assertStringNotContainsString('ended early', $suite);
    }

    /**
     * GITHUB_TOKEN reaches the script by its name, and the token never
     * reaches the suite's output.
     */
    public function testTheTokenOfTheEnvironmentReachesTheScript(): void
    {
        [, $suite] = $this->runSuite(0, '', ['GITHUB_TOKEN' => self::TOKEN]);

        $this->assertSame(self::TOKEN, $this->tokenSeen());
        $this->assertStringNotContainsString(self::TOKEN, $suite);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function githubCliProvider(): array
    {
        return [
            'gh auth token' => ["case \"\$1 \$2\" in 'auth token') echo " . self::TOKEN . " ;; *) exit 1 ;; esac\n"],
            // Regression: gh 2.4 answers "auth token" with its usage on
            // stdout, which the suite took for the start of the token, and
            // GitHub refused it with 401 on every run of a developer's
            // machine.
            'gh 2.4, which has no auth token' => [
                "case \"\$1 \$2\" in 'auth token') printf '%s\\n' 'unknown command \"token\" for \"gh auth\"' '' 'Usage:  gh auth <command> [flags]' '' 'Available commands:' '  login' '  logout' '  refresh' '  status'; exit 1 ;;"
                . " 'config get') [ \"\$*\" = 'config get -h github.com oauth_token' ] && echo " . self::TOKEN . " ;;"
                . " *) exit 1 ;; esac\n",
            ],
        ];
    }

    /** Without GITHUB_TOKEN the suite takes the token of the GitHub CLI. */
    #[DataProvider('githubCliProvider')]
    public function testWithoutGithubTokenTheTokenOfTheGithubCliIsUsed(string $gh): void
    {
        $this->executable('stubs/gh', "#!/usr/bin/env bash\n" . $gh);

        [, $suite] = $this->runSuite(0, '');

        $this->assertSame(self::TOKEN, $this->tokenSeen());
        $this->assertStringNotContainsString(self::TOKEN, $suite);
    }

    /** A GitHub CLI that is signed out gives no token, and no text of its own instead. */
    public function testASignedOutGithubCliGivesNoToken(): void
    {
        $this->executable('stubs/gh', "#!/usr/bin/env bash\ncase \"\$1 \$2\" in 'auth token') echo 'no oauth token' ; exit 1 ;; 'config get') echo ; exit 0 ;; *) exit 1 ;; esac\n");

        $this->runSuite(0, '');

        $this->assertSame('', $this->tokenSeen());
    }

    /**
     * With the stack, the token reaches the app container by its name
     * (docker compose exec -e GITHUB_TOKEN), as the CI runs it, and never on
     * a command line, where ps shows it.
     */
    public function testTheTokenReachesTheAppContainerByItsName(): void
    {
        $this->executable('stubs/docker', self::STUB_DOCKER_STACK);

        [, $suite] = $this->runSuite(0, '', ['GITHUB_TOKEN' => self::TOKEN]);

        $this->assertSame(self::TOKEN, $this->tokenSeen());
        $argv = (string)file_get_contents($this->directory . '/advisories.argv');
        $this->assertStringContainsString('compose exec -T -e GITHUB_TOKEN app php tests/repository-advisories.php', $argv);
        $this->assertStringNotContainsString(self::TOKEN, $argv);
        $this->assertStringNotContainsString(self::TOKEN, $suite);
        $this->assertStringContainsString('No repository advisories affect the locked packages', $suite);
    }

    /** Without a token and a GitHub CLI the script runs without one, and says so when GitHub refuses. */
    public function testWithoutAnyTokenTheScriptRunsWithoutOne(): void
    {
        $this->runSuite(0, '');

        $this->assertSame('', $this->tokenSeen());
    }

    private function tokenSeen(): string
    {
        return (string)file_get_contents($this->directory . '/token');
    }

    /**
     * $failure fails its check and is listed under "Failed checks:" of the
     * summary, which the suite reached.
     */
    private function assertListedAsFailed(string $failure, string $output): void
    {
        $summary = strstr($output, "\nFailed checks:\n");
        $this->assertIsString($summary, $output);
        $this->assertStringContainsString("\n  ✘  {$failure}\n", $summary);
        $this->assertStringNotContainsString('ended early', $output);
    }

    /**
     * Runs the copy of bin/tests-lint.sh with the stand-ins on PATH, the
     * advisory script printing $output and exiting with $exitCode.
     *
     * @param array<string, string> $environment
     * @return array{0: int, 1: string} exit code, output without colours
     */
    private function runSuite(int $exitCode, string $output, array $environment = []): array
    {
        file_put_contents($this->directory . '/advisories.rc', (string)$exitCode);
        file_put_contents($this->directory . '/advisories.out', $output);
        $process = proc_open(
            ['bash', $this->directory . '/repo/bin/tests-lint.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->directory . '/repo',
            $environment + [
                'PATH' => $this->directory . '/stubs:/usr/local/bin:/usr/bin:/bin',
                'HOME' => $this->directory,
                'STUBS' => $this->directory,
                'REAL_PHP' => PHP_BINARY,
            ]
        );
        $this->assertIsResource($process);
        $suite = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string)preg_replace('/\e\[[0-9;]*m/', '', $suite)];
    }

    private function executable(string $path, string $content): void
    {
        file_put_contents($this->directory . '/' . $path, $content);
        chmod($this->directory . '/' . $path, 0o755);
    }
}
