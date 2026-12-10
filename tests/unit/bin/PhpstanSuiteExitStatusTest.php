<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real bin/tests-phpstan.sh without a Docker stack, with a stand-in
 * for php whose PHPStan prints what the case gives it and exits with the
 * case's code, as PHPStan 2.4.0 does: 0 with "[OK] No errors", 1 with its
 * findings ("[ERROR] Found N errors", "Found 1 error" for one), 1 as well for
 * a config it cannot read or use, a path that does not exist and a memory
 * limit it cannot set, and after a worker that crashed or ran out of memory
 * or a file it could not parse, which it lists as errors under "Result is
 * incomplete because of severe errors"; 255 on a fatal error. The outputs
 * are those of PHPStan 2.4.0 (2026-12-10).
 *
 * Past 1000 errors (TableErrorFormatter::ERRORS_LIMIT) it prints
 * "[ERROR] Found 1000+ errors" instead of the number. Its --version probe
 * exits 0 with its version; a PHPStan that cannot start (a fatal error, a
 * vendor/ without the dev packages) exits otherwise.
 *
 * Regression: the check ended the run with `|| true` and read only the
 * "[OK]" marker of its output, so an output that held "[OK]" passed whatever
 * PHPStan exited with, such as a fatal error after its report, and a PHPStan
 * that did not complete (a config it could not read, a worker that ran out
 * of memory) was reported as "PHPStan found errors".
 *
 * Regression: the check skipped PHPStan as "phpstan not available" when its
 * --version probe failed, and the summary passes with skips, so a PHPStan
 * that could not start passed the suite ("All checks passed.", exit 0) with
 * no analysis.
 *
 * Regression: the check named a level of its own, "level max", which
 * phpstan.neon does not set (it sets 9; PHPStan 2's max is 10), and a run
 * past 1000 errors ("Found 1000+ errors") was reported as "did not
 * complete".
 */
class PhpstanSuiteExitStatusTest extends TestCase
{
    /** docker for the test: no stack, so the suite runs php itself. */
    private const STUB_DOCKER = "#!/usr/bin/env bash\n# docker for PhpstanSuiteExitStatusTest: no stack.\nexit 1\n";

    private const STUB_PHP = <<<'BASH'
        #!/usr/bin/env bash
        # php for PhpstanSuiteExitStatusTest: PHPStan prints $STUBS/phpstan.out
        # and exits with $STUBS/phpstan.rc; every call is noted in $STUBS/calls.
        printf '%s\n' "$*" >> "$STUBS/calls"
        case "$*" in
            *"vendor/bin/phpstan --version") cat "$STUBS/version.out"; exit "$(cat "$STUBS/version.rc")" ;;
            *"vendor/bin/phpstan analyse "*) cat "$STUBS/phpstan.out"; exit "$(cat "$STUBS/phpstan.rc")" ;;
            *) echo "unexpected: php $*" >&2; exit 99 ;;
        esac
        BASH;

    /** What PHPStan 2.4.0 prints for a clean run. */
    private const CLEAN = "\n [OK] No errors                                                                 \n\n";

    /** What PHPStan 2.4.0 prints for one finding. */
    private const ONE_ERROR = " ------ --------------------------------------------------------------- \n"
        . "  Line   services/ExampleService.php                                    \n"
        . " ------ --------------------------------------------------------------- \n"
        . "  7      Function example() should return int but returns string.       \n"
        . "         🪪  return.type                                                \n"
        . " ------ --------------------------------------------------------------- \n\n\n"
        . " [ERROR] Found 1 error                                                          \n\n";

    /** What PHPStan 2.4.0 prints when a parallel worker reached its memory limit. */
    private const WORKER_CRASHED = " -- --------------------------------------------------------------------------- \n"
        . "     Error                                                                      \n"
        . " -- --------------------------------------------------------------------------- \n"
        . "     Child process error: PHPStan process crashed because it reached            \n"
        . "     configured PHP memory limit: 100M                                          \n"
        . "     Increase your memory limit in php.ini or run PHPStan with --memory-limit   \n"
        . "     CLI option.                                                                \n"
        . "      while running parallel worker                                             \n"
        . " -- --------------------------------------------------------------------------- \n\n\n"
        . " [ERROR] Found 1 error                                                          \n\n"
        . "⚠️  Result is incomplete because of severe errors. ⚠️\n"
        . "   Fix these errors first and then re-run PHPStan\n   to get all reported errors.\n\n";

    /** The end of what PHPStan 2.4.0 prints past TableErrorFormatter::ERRORS_LIMIT, after the first 1000 errors. */
    private const OVER_THE_LIMIT = "  1001   Function undefined_fn_999 not found.                                  \n"
        . "         🪪  function.notFound                                                 \n"
        . "         💡  Learn more at https://phpstan.org/user-guide/discovering-symbols  \n"
        . " ------ ---------------------------------------------------------------------- \n"
        . "\n"
        . "\n"
        . " [ERROR] Found 1000+ errors                                                     \n"
        . "\n"
        . " ! [NOTE] Result is limited to the first 1000 errors                            \n"
        . " !        - Consider lowering the PHPStan level                                 \n"
        . " !        - Pass PHPSTAN_TABLE_ERROR_FORMATTER_FORCE_SHOW_ALL_ERRORS=1          \n"
        . " !        environment variable to show all errors                               \n"
        . " !        - Consider using PHPStan Pro for more comfortable error browsing      \n"
        . " !          Learn more: https://phpstan.com                                     \n"
        . "\n";

    /** What the --version probe of PHPStan 2.4.0 prints. */
    private const VERSION = "PHPStan - PHP Static Analysis Tool 2.4.0\n";

    /** What PHP prints for a vendor/ without the dev packages, and exits 1 for. */
    private const NO_PHPSTAN = "Could not open input file: vendor/bin/phpstan\n";

    /** What the suite says under a check of a tool that ran without the stack. */
    private const NO_STACK = '     The app container is not running, so the suite ran PHP on this host: start the stack (docker compose up -d).';

    /** What PHPStan 2.4.0 prints for a config that does not parse. */
    private const BROKEN_CONFIG = "\nIn NeonCachedFileReader.php line 46:\n"
        . "                                                                               \n"
        . "  Error while loading /var/www/phpstan.neon: Unexpected end on line 6, column 1.\n"
        . "                                                                               \n\n"
        . "analyse [-c|--configuration CONFIGURATION] [-l|--level LEVEL] [--no-progress] [--] [<paths>...]\n\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpstan-suite-exit-' . uniqid('', true);
        mkdir($this->directory, 0o700, true);
        file_put_contents($this->directory . '/docker', self::STUB_DOCKER);
        file_put_contents($this->directory . '/php', self::STUB_PHP . "\n");
        chmod($this->directory . '/docker', 0o755);
        chmod($this->directory . '/php', 0o755);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    public function testACleanRunPasses(): void
    {
        [$status, $suite] = $this->runSuite(0, self::CLEAN);

        $this->assertStringContainsString('══ PHPStan (level ' . self::level() . ') ══', $suite);
        $this->assertStringContainsString('✔  PHPStan level ' . self::level() . " passed\n", $suite);
        $this->assertStringContainsString('Results: 1 passed  0 failed  0 skipped', $suite);
        $this->assertSame(0, $status, $suite);
    }

    public function testFindingsAreCountedAndListed(): void
    {
        [$oneStatus, $one] = $this->runSuite(1, self::ONE_ERROR);
        [$manyStatus, $many] = $this->runSuite(
            1,
            str_replace('Found 1 error ', 'Found 2 errors', self::ONE_ERROR)
        );

        $this->assertStringContainsString("✘  PHPStan: 1 error(s) found\n", $one);
        $this->assertStringContainsString("     7      Function example() should return int but returns string.", $one);
        $this->assertStringContainsString("✘  PHPStan: 2 error(s) found\n", $many);
        $this->assertStringNotContainsString('did not complete', $one . $many);
        $this->assertStringNotContainsString('could not start', $one . $many);
        $this->assertStringContainsString('Results: 0 passed  1 failed  0 skipped', $one);
        $this->assertSame(1, $oneStatus, $one);
        $this->assertSame(1, $manyStatus, $many);
    }

    /**
     * Regression: past 1000 errors PHPStan names no number ("Found 1000+
     * errors"), and the check reported its findings as a run that did not
     * complete.
     */
    public function testRegressionFindingsPastTheLimitOfTheTableAreFindings(): void
    {
        [$status, $suite] = $this->runSuite(1, self::OVER_THE_LIMIT);

        $this->assertStringContainsString("✘  PHPStan: 1000+ error(s) found\n", $suite);
        $this->assertStringContainsString("      [ERROR] Found 1000+ errors", $suite);
        $this->assertStringContainsString('      ! [NOTE] Result is limited to the first 1000 errors', $suite);
        $this->assertStringNotContainsString('did not complete', $suite);
        $this->assertStringContainsString('Results: 0 passed  1 failed  0 skipped', $suite);
        $this->assertSame(1, $status, $suite);
    }

    /**
     * The level the section and the pass name is the one phpstan.neon sets,
     * not "max", which PHPStan 2 runs as level 10.
     */
    public function testRegressionTheSuiteNamesTheLevelOfPhpstanNeon(): void
    {
        [, $suite] = $this->runSuite(0, self::CLEAN);

        $this->assertMatchesRegularExpression('/^\d+$/', self::level(), 'phpstan.neon sets a numbered level');
        $this->assertStringNotContainsString('level max', $suite);
        $this->assertStringContainsString('PHPStan level ' . self::level() . ' passed', $suite);
    }

    #[DataProvider('startFailureProvider')]
    public function testRegressionAPhpstanThatCannotStartFailsTheSuite(int $exitCode, string $output, string $reported): void
    {
        [$status, $suite] = $this->runSuite(0, self::CLEAN, [$exitCode, $output]);

        $this->assertStringContainsString($reported, $suite);
        $this->assertStringContainsString(self::NO_STACK, $suite, 'the stand-in docker has no stack');
        $this->assertStringNotContainsString('not available', $suite);
        $this->assertStringNotContainsString('All checks passed', $suite);
        $this->assertStringContainsString('Results: 0 passed  1 failed  0 skipped', $suite);
        $this->assertStringContainsString("Failed checks:\n  ✘  PHPStan could not start (exit {$exitCode})\n", $suite);
        $this->assertStringNotContainsString('ended early', $suite);
        $this->assertSame(1, $status, $suite);
        $this->assertSame(
            ['-d display_errors=stderr vendor/bin/phpstan --version'],
            $this->calls(),
            'no analysis after a probe that failed; the probe shows a fatal error'
        );
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function startFailureProvider(): array
    {
        return [
            'a vendor/ without the dev packages' => [
                1, self::NO_PHPSTAN,
                "✘  PHPStan could not start (exit 1)\n     Could not open input file: vendor/bin/phpstan\n",
            ],
            'a fatal error' => [
                255, "PHP Fatal error:  Uncaught Error: Class \"PHPStan\\Command\\AnalyseCommand\" not found in phar:///var/www/vendor/phpstan/phpstan/phpstan.phar/bin/phpstan:1\n",
                "✘  PHPStan could not start (exit 255)\n     PHP Fatal error:  Uncaught Error: Class",
            ],
            'a fatal error without output' => [
                255, '',
                "✘  PHPStan could not start (exit 255)\n     (no output)\n",
            ],
        ];
    }

    /**
     * --fast leaves PHPStan out on purpose: no probe, no failure.
     */
    public function testTheFastModeStillSkipsPhpstan(): void
    {
        [$status, $suite] = $this->runSuite(0, self::CLEAN, [1, self::NO_PHPSTAN], ['--fast']);

        $this->assertStringContainsString("–  PHPStan (--fast mode) (skipped)\n", $suite);
        $this->assertStringContainsString('Results: 0 passed  0 failed  1 skipped', $suite);
        $this->assertSame(0, $status, $suite);
        $this->assertSame([], $this->calls());
    }

    #[DataProvider('incompleteRunProvider')]
    public function testRegressionARunThatDidNotCompleteFailsAsSuch(int $exitCode, string $output, string $reported): void
    {
        [$status, $suite] = $this->runSuite($exitCode, $output);

        $this->assertStringContainsString($reported, $suite);
        $this->assertStringNotContainsString('✔', $suite, 'no check passed');
        $this->assertStringNotContainsString('error(s) found', $suite, 'no count of findings for a run that did not complete');
        $this->assertStringContainsString('Results: 0 passed  1 failed  0 skipped', $suite);
        $this->assertStringNotContainsString('ended early', $suite);
        $this->assertSame(1, $status, $suite);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function incompleteRunProvider(): array
    {
        return [
            'a fatal error without output' => [
                255, '',
                "✘  PHPStan did not complete (exit 255)\n     (no output)\n",
            ],
            'the old false pass: a fatal error after its report' => [
                255, self::CLEAN . "PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted (tried to allocate 20480 bytes)\n",
                "✘  PHPStan did not complete (exit 255)\n",
            ],
            'a worker that ran out of memory' => [
                1, self::WORKER_CRASHED,
                "✘  PHPStan did not complete (exit 1)\n",
            ],
            'a config that does not parse' => [
                1, self::BROKEN_CONFIG,
                "✘  PHPStan did not complete (exit 1)\n     \n     In NeonCachedFileReader.php line 46:\n",
            ],
            'an unknown parameter in the config' => [
                1, "Invalid configuration:\nUnexpected item 'parameters › frobnicate'.\n",
                "✘  PHPStan did not complete (exit 1)\n     Invalid configuration:\n     Unexpected item 'parameters › frobnicate'.\n",
            ],
            'a path that does not exist' => [
                1, "Path /var/www/services does not exist\n",
                "✘  PHPStan did not complete (exit 1)\n     Path /var/www/services does not exist\n",
            ],
            'an exit 0 without its OK line' => [
                0, '',
                "✘  PHPStan did not complete (exit 0)\n     (no output)\n",
            ],
        ];
    }

    public function testTheCrashOfAWorkerIsShown(): void
    {
        [, $suite] = $this->runSuite(1, self::WORKER_CRASHED);

        $this->assertStringContainsString('     Child process error: PHPStan process crashed because it reached', $suite);
        $this->assertStringContainsString('     ⚠️  Result is incomplete because of severe errors. ⚠️', $suite);
    }

    /**
     * The app container's php.ini only logs errors: without
     * -d display_errors=stderr a fatal error of PHPStan prints nothing.
     */
    public function testPhpstanRunsWithPhpShowingItsErrors(): void
    {
        $this->runSuite(0, self::CLEAN);

        $runs = array_values(array_filter(
            $this->calls(),
            static fn (string $call): bool => str_contains($call, 'vendor/bin/phpstan analyse ')
        ));
        $this->assertCount(1, $runs, implode("\n", $this->calls()));
        $this->assertStringStartsWith('-d display_errors=stderr vendor/bin/phpstan analyse ', $runs[0]);
    }

    /**
     * Runs bin/tests-phpstan.sh with PHPStan printing $output and exiting
     * with $exitCode, its --version probe as $version has it (by default
     * PHPStan's version and exit 0).
     *
     * @param array{0: int, 1: string} $version exit code and output of the --version probe
     * @param list<string> $arguments
     * @return array{0: int, 1: string} exit code, output without colours
     */
    private function runSuite(int $exitCode, string $output, array $version = [0, self::VERSION], array $arguments = []): array
    {
        file_put_contents($this->directory . '/phpstan.rc', (string)$exitCode);
        file_put_contents($this->directory . '/phpstan.out', $output);
        file_put_contents($this->directory . '/version.rc', (string)$version[0]);
        file_put_contents($this->directory . '/version.out', $version[1]);
        file_put_contents($this->directory . '/calls', '');
        $process = proc_open(
            ['bash', dirname(__DIR__, 3) . '/bin/tests-phpstan.sh', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->directory,
            [
                'PATH' => $this->directory . ':' . (string)getenv('PATH'),
                'HOME' => $this->directory,
                'STUBS' => $this->directory,
            ]
        );
        $this->assertIsResource($process);
        $suite = (string)preg_replace('/\e\[[0-9;]*m/', '', (string)stream_get_contents($pipes[1]));
        fclose($pipes[1]);

        return [proc_close($process), $suite];
    }

    /**
     * The level phpstan.neon sets.
     */
    private static function level(): string
    {
        $neon = (string)file_get_contents(dirname(__DIR__, 3) . '/phpstan.neon');
        if (preg_match('/^\s+level:\s*(\S+)/m', $neon, $match) !== 1) {
            self::fail('phpstan.neon sets no level');
        }

        return $match[1];
    }

    /**
     * The arguments of each call of php that the last run made.
     *
     * @return list<string>
     */
    private function calls(): array
    {
        return file($this->directory . '/calls', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
