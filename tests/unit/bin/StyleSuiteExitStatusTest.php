<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real bin/tests-style.sh without a Docker stack, with a stand-in
 * for php whose phpcs, PHP-CS-Fixer, PHPMD or PHPCPD prints what the case
 * gives it and exits with the case's code, as the real tool does: phpcs
 * 4.0.4 exits with a bit mask, 0 without errors, 1 with errors phpcbf can
 * fix, 2 with errors it cannot fix, 3 with both, 16 when it cannot run (a
 * standard that is not installed, a path that does not exist), 64 when its
 * requirements are not met and 255 on a fatal error; a dry run of PHP-CS-Fixer 3.94 exits 0 without
 * files to fix, 8 with them, 4, 16, 32 or 64 for a file it cannot lint, a
 * config it cannot use, an invalid rule option or an exception while
 * fixing, 1 on a PHP version newer than it supports and 255 on a fatal
 * error; PHPMD 3 exits 0 without violations, 2 with them, and 1, 3 or 255
 * when it did not complete; phpcpd 9.2.0 exits 0 without clones, 1 with
 * them ("Found N code clones"), 1 for an unknown option or "No files found
 * to scan" too, and 255 on a fatal error. The outputs of phpcs and phpcpd
 * are those of 4.0.4 and 9.2.0 (2026-12-10). The --version probe of each
 * tool exits 0 with its version; a tool that cannot start (a fatal error,
 * phpcs 4's 64 for requirements it does not meet, a vendor/ without the dev
 * packages) exits otherwise.
 *
 * Regression: a phpcs or php-cs-fixer that crashed counted as passed. The
 * suite read the number of findings of phpcs ("A TOTAL OF N ERRORS") and of
 * PHP-CS-Fixer ("Found N of M files") from their reports and took a missing
 * number for none (`|| echo "0"`), so a tool that ended before its report
 * passed: "PSR-12 check passed" for a ruleset phpcs could not read and for a
 * fatal error, "PHP-CS-Fixer passed (0 fixable issues)" for a config it
 * could not read, for an exception while fixing, and on a PHP version newer
 * than it supports, where it exits 1 before it checks a file, as 3.94 will
 * on PHP 8.6. The app container's php.ini logs errors without showing them,
 * so a fatal error left the output empty, and PHPMD, which fails on every
 * line it prints, passed that too. SuiteCountFallbackTest keeps the
 * fallback to 0 out of every suite.
 *
 * Regression: phpcs 4 exits 3 for errors that phpcbf can fix in part,
 * which phpcs 3 used for a run that could not start: read with the codes of
 * phpcs 3, a run with findings was reported as "did not complete", and a
 * ruleset or standard phpcs 4 cannot use (exit 16) was no case of its own.
 *
 * Regression: a phpcpd that crashed was reported as clones, "PHPCPD: ?
 * clone(s) found (exit 255)", with nothing under it but its version: the
 * check took every code but 0 for clones, and phpcpd ran without
 * -d display_errors=stderr, so its fatal error went to the log only.
 *
 * Regression: a tool that could not start passed the suite. Each check
 * skipped its tool as "not available" when its --version probe failed, and
 * the summary passes with skips: phpcs, PHP-CS-Fixer, PHPMD and PHPCPD that
 * could not start printed "All checks passed." and exited 0 with no check
 * run.
 */
class StyleSuiteExitStatusTest extends TestCase
{
    /** docker for the test: no stack, so the suite runs php itself. */
    private const STUB_DOCKER = "#!/usr/bin/env bash\n# docker for StyleSuiteExitStatusTest: no stack.\nexit 1\n";

    private const STUB_PHP = <<<'BASH'
        #!/usr/bin/env bash
        # php for StyleSuiteExitStatusTest: phpcs, PHP-CS-Fixer, PHPMD and PHPCPD
        # print $STUBS/<tool>.out and exit with $STUBS/<tool>.rc, their --version
        # probes $STUBS/<binary>.version.out and .rc where the case gives them;
        # every call is noted in $STUBS/calls.
        printf '%s\n' "$*" >> "$STUBS/calls"
        stub() { cat "$STUBS/$1.out"; exit "$(cat "$STUBS/$1.rc")"; }
        case "$*" in
            *" --version")
                binary="$*"
                binary="${binary% --version}"
                binary="${binary##*/}"
                if [[ -f "$STUBS/$binary.version.rc" ]]; then
                    cat "$STUBS/$binary.version.out"
                    exit "$(cat "$STUBS/$binary.version.rc")"
                fi
                echo "stub 1.0" ;;
            *"vendor/bin/phpcs "*) stub phpcs ;;
            *"vendor/bin/php-cs-fixer fix "*) stub fixer ;;
            *"vendor/bin/phpmd "*) stub phpmd ;;
            *"vendor/bin/phpcpd "*) stub phpcpd ;;
            *) echo "unexpected: php $*" >&2; exit 99 ;;
        esac
        BASH;

    /** What each tool prints and exits with when the case does not name it. */
    private const CLEAN = [
        'phpcs' => [0, ''],
        'fixer' => [0, "Found 0 of 543 files that can be fixed in 2.091 seconds, 324.00 MB memory used\n"],
        'phpmd' => [0, ''],
        'phpcpd' => [0, self::PHPCPD_HEAD . self::PHPCPD_PROGRESS . "No code clones found.\n\nTime: 00:00.334, Memory: 106.00 MB\n"],
    ];

    /** The runs of the tools, after their --version probes. */
    private const TOOL_RUNS = [
        'vendor/bin/phpcs ',
        'vendor/bin/php-cs-fixer fix ',
        'vendor/bin/phpmd analyze ',
        'vendor/bin/phpcpd ',
    ];

    /** The first line phpcpd 9.2.0 prints. */
    private const PHPCPD_HEAD = "Copy/Paste Detector 9.2.0\n";

    /** The progress bar of phpcpd 9.2.0, one line that redraws itself with carriage returns. */
    private const PHPCPD_PROGRESS = " 271/542 [===============>               ] 50% Loading & Processing\r"
        . " 542/542 [==============================>] 100% Loading & Processing\n";

    /** What phpcpd 9.2.0 prints, after its version, when PHP shows the fatal error it ended with. */
    private const PHPCPD_FATAL = "Fatal error: Allowed memory size of 20971520 bytes exhausted (tried to allocate 2097152 bytes)"
        . " in /var/www/vendor/systemsdk/phpcpd/src/Detector/Strategy/DefaultStrategy.php on line 235\n"
        . "Stack trace:\n#0 /var/www/vendor/systemsdk/phpcpd/src/Detector/Detector.php(46):"
        . " Systemsdk\\PhpCPD\\Detector\\Strategy\\DefaultStrategy->processFile()\n#1 {main}\n";

    /** The summary report of phpcs up to its total. */
    private const PHPCS_SUMMARY = "\nPHP CODE SNIFFER REPORT SUMMARY\n"
        . "----------------------------------------------------------------------\n"
        . "FILE                                                  ERRORS  WARNINGS\n"
        . "----------------------------------------------------------------------\n"
        . "/var/www/services/ExampleService.php                  3       0\n";

    private const FIXER_HEAD = "PHP CS Fixer 3.94.2 7th Gear by Fabien Potencier, Dariusz Ruminski and contributors.\n"
        . "PHP runtime: 8.5.12\nLoaded config default from \".php-cs-fixer.dist.php\".\n"
        . "Running analysis on 4 cores with 10 files per process.\n\n";

    /** What PHP-CS-Fixer 3.94 prints on a PHP newer than it supports. */
    private const UNSUPPORTED_PHP = 'PHP CS Fixer currently supports PHP syntax only up to PHP 8.5, current PHP version: 8.6.0.'
        . ' Add `Config::setUnsupportedPhpVersionAllowed(true)` to allow executions on unsupported PHP versions.'
        . ' Such execution may be unstable and you may experience code modified in a wrong way.';

    /** What the suite says under a check of a tool that ran without the stack. */
    private const NO_STACK = '     The app container is not running, so the suite ran PHP on this host: start the stack (docker compose up -d).';

    /** The summary when only the case's tool failed its check. */
    private const ONE_FAILED = 'Results: 3 passed  1 failed  0 skipped';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/style-suite-exit-' . uniqid('', true);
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

    #[DataProvider('incompleteRunProvider')]
    public function testRegressionAToolThatDidNotCompleteFailsItsCheck(
        string $tool,
        int $exitCode,
        string $output,
        string $reported,
        string $notReported
    ): void {
        [$status, $suite] = $this->runSuite($tool, $exitCode, $output);

        $this->assertStringContainsString($reported, $suite);
        $this->assertStringNotContainsString($notReported, $suite);
        $this->assertStringContainsString(self::ONE_FAILED, $suite, 'the other checks still run');
        $this->assertStringNotContainsString('ended early', $suite);
        $this->assertSame(1, $status, $suite);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string, 4: string}>
     */
    public static function incompleteRunProvider(): array
    {
        return [
            'phpcs: a fatal error without output' => [
                'phpcs', 255, '',
                "✘  PSR-12: phpcs did not complete (exit 255)\n     (no output)\n",
                'PSR-12 check passed',
            ],
            'phpcs: a ruleset it cannot read' => [
                'phpcs', 16,
                "ERROR: Ruleset /var/www/phpcs.xml is not valid\n- On line 3, column 1: Couldn't find end of Start Tag ruleset line 2\n\nRun \"phpcs --help\" for usage information\n",
                "✘  PSR-12: phpcs did not complete (exit 16)\n     ERROR: Ruleset /var/www/phpcs.xml is not valid\n",
                'PSR-12 check passed',
            ],
            'phpcs: a standard that is not installed' => [
                'phpcs', 16,
                "ERROR: the \"PSR12\" coding standard is not installed.\n\nThe installed coding standards are PEAR, PSR1, PSR2, Squiz and Zend\n",
                "✘  PSR-12: phpcs did not complete (exit 16)\n     ERROR: the \"PSR12\" coding standard is not installed.\n",
                'PSR-12 check passed',
            ],
            'phpcs: a path that does not exist' => [
                'phpcs', 16,
                "ERROR: The file \"services\" does not exist.\n\nRun \"phpcs --help\" for usage information\n\n",
                "✘  PSR-12: phpcs did not complete (exit 16)\n     ERROR: The file \"services\" does not exist.\n",
                'error(s) found',
            ],
            'phpcs: requirements not met' => [
                'phpcs', 64,
                "ERROR: PHP_CodeSniffer requires the tokenizer, libxml, xmlwriter and SimpleXML extensions to be enabled. Please enable xmlwriter.\n",
                "✘  PSR-12: phpcs did not complete (exit 64)\n",
                'PSR-12 check passed',
            ],
            'phpcs: a report that a fatal error cut off' => [
                'phpcs', 255,
                self::PHPCS_SUMMARY . "Fatal error: Allowed memory size of 268435456 bytes exhausted (tried to allocate 20480 bytes)\n",
                "✘  PSR-12: phpcs did not complete (exit 255)\n",
                'PSR-12 check passed',
            ],
            'fixer: a fatal error without output' => [
                'fixer', 255, '',
                "✘  PHP-CS-Fixer did not complete (exit 255)\n     (no output)\n",
                'PHP-CS-Fixer passed',
            ],
            'fixer: a PHP version newer than it supports' => [
                'fixer', 1,
                "PHP CS Fixer 3.94.2 7th Gear by Fabien Potencier, Dariusz Ruminski and contributors.\nPHP runtime: 8.6.0\n" . self::UNSUPPORTED_PHP . "\n",
                "✘  PHP-CS-Fixer did not complete (exit 1)\n",
                'PHP-CS-Fixer passed',
            ],
            'fixer: a file it cannot lint' => [
                'fixer', 4,
                self::FIXER_HEAD . "Files that were not fixed due to errors reported during linting before fixing:\n   1) /var/www/services/Broken.php\n",
                "✘  PHP-CS-Fixer did not complete (exit 4)\n",
                'PHP-CS-Fixer passed',
            ],
            'fixer: a config it cannot read' => [
                'fixer', 16,
                "\nIn ConfigurationResolver.php line 613:\n\n  Cannot read config file \".php-cs-fixer.dist.php\".\n\n",
                "✘  PHP-CS-Fixer did not complete (exit 16)\n",
                'PHP-CS-Fixer passed',
            ],
            'fixer: an invalid rule option' => [
                'fixer', 32,
                "\nIn FixerConfigurationResolver.php line 95:\n\n  [array_syntax] Invalid configuration: The option \"syntax\" with value \"longer\" is invalid.\n\n",
                "✘  PHP-CS-Fixer did not complete (exit 32)\n",
                'PHP-CS-Fixer passed',
            ],
            'fixer: an exception while fixing, after its report' => [
                'fixer', 64,
                self::FIXER_HEAD . "\nFound 0 of 543 files that can be fixed in 2.091 seconds, 324.00 MB memory used\n\n"
                . "Files that were not fixed due to errors reported during fixing:\n   1) services/ExampleService.php\n",
                "✘  PHP-CS-Fixer did not complete (exit 64)\n",
                'PHP-CS-Fixer passed',
            ],
            'phpmd: a fatal error without output' => [
                'phpmd', 255, '',
                "✘  PHPMD did not complete for controllers/ (exit 255)\n     (no output)\n",
                'PHPMD passed',
            ],
            'phpmd: an exception' => [
                'phpmd', 1,
                "The given file \"controllers\" does not exist.\n",
                "✘  PHPMD did not complete for controllers/ (exit 1)\n     The given file \"controllers\" does not exist.\n",
                'PHPMD passed',
            ],
            'phpmd: a file it could not process' => [
                'phpmd', 3,
                "controllers/Broken.php\t-\tUnexpected token: }, line: 12, col: 1, file: controllers/Broken.php.\n",
                "✘  PHPMD did not complete for controllers/ (exit 3)\n",
                'PHPMD passed',
            ],
            'phpcpd: a fatal error the log kept, after its version' => [
                'phpcpd', 255, self::PHPCPD_HEAD,
                "✘  PHPCPD did not complete (exit 255)\n     Copy/Paste Detector 9.2.0\n",
                'clone(s) found',
            ],
            'phpcpd: a fatal error that PHP shows' => [
                'phpcpd', 255, self::PHPCPD_HEAD . self::PHPCPD_FATAL,
                "✘  PHPCPD did not complete (exit 255)\n     Copy/Paste Detector 9.2.0\n     Fatal error: Allowed memory size of 20971520 bytes exhausted",
                'clone(s) found',
            ],
            'phpcpd: no files to scan' => [
                'phpcpd', 1, self::PHPCPD_HEAD . "No files found to scan\n",
                "✘  PHPCPD did not complete (exit 1)\n     Copy/Paste Detector 9.2.0\n     No files found to scan\n",
                'clone(s) found',
            ],
            'phpcpd: an unknown option' => [
                'phpcpd', 1, self::PHPCPD_HEAD . "Unknown option \"--frobnicate\". Most similar options are --quiet, --verbose, --algorithm, --fuzzy, --log-json\n",
                "✘  PHPCPD did not complete (exit 1)\n     Copy/Paste Detector 9.2.0\n     Unknown option \"--frobnicate\". Most similar options are",
                'clone(s) found',
            ],
        ];
    }

    #[DataProvider('startFailureProvider')]
    public function testRegressionAToolThatCannotStartFailsItsCheck(
        string $binary,
        int $exitCode,
        string $output,
        string $reported
    ): void {
        file_put_contents("{$this->directory}/{$binary}.version.rc", (string)$exitCode);
        file_put_contents("{$this->directory}/{$binary}.version.out", $output);

        [$status, $suite] = $this->runSuite('phpcs', 0, '');

        $this->assertStringContainsString($reported, $suite);
        $this->assertStringContainsString(self::NO_STACK . "\n", $suite, 'the stand-in docker has no stack');
        $this->assertStringNotContainsString('not available', $suite);
        $this->assertStringNotContainsString('All checks passed', $suite);
        $this->assertStringContainsString(self::ONE_FAILED, $suite, 'the other checks still run');
        $this->assertStringNotContainsString('ended early', $suite);
        $this->assertSame(1, $status, $suite);
        $this->assertSame(
            [],
            array_values(array_filter(
                $this->calls(),
                static fn (string $call): bool => str_contains($call, "vendor/bin/{$binary} ") && !str_ends_with($call, ' --version')
            )),
            'no run of a tool whose probe failed'
        );
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function startFailureProvider(): array
    {
        return [
            'phpcs: requirements not met' => [
                'phpcs', 64,
                "ERROR: PHP_CodeSniffer requires the tokenizer, libxml, xmlwriter and SimpleXML extensions to be enabled. Please enable xmlwriter.\n",
                "✘  PSR-12: phpcs could not start (exit 64)\n"
                . "     ERROR: PHP_CodeSniffer requires the tokenizer, libxml, xmlwriter and SimpleXML extensions to be enabled. Please enable xmlwriter.\n",
            ],
            'phpcs: a vendor/ without the dev packages' => [
                'phpcs', 1, "Could not open input file: vendor/bin/phpcs\n",
                "✘  PSR-12: phpcs could not start (exit 1)\n     Could not open input file: vendor/bin/phpcs\n",
            ],
            'PHP-CS-Fixer: a fatal error' => [
                'php-cs-fixer', 255,
                "PHP Fatal error:  Uncaught Error: Class \"PhpCsFixer\\Console\\Application\" not found in /var/www/vendor/friendsofphp/php-cs-fixer/php-cs-fixer:104\n",
                "✘  PHP-CS-Fixer could not start (exit 255)\n     PHP Fatal error:  Uncaught Error: Class",
            ],
            'PHPMD: a fatal error without output' => [
                'phpmd', 255, '',
                "✘  PHPMD could not start (exit 255)\n     (no output)\n",
            ],
            'PHPCPD: a vendor/ without the dev packages' => [
                'phpcpd', 1, "Could not open input file: vendor/bin/phpcpd\n",
                "✘  PHPCPD could not start (exit 1)\n     Could not open input file: vendor/bin/phpcpd\n",
            ],
        ];
    }

    public function testPhpmdStopsAtTheFirstDirectoryItDidNotComplete(): void
    {
        [$status, $suite] = $this->runSuite(
            'phpmd',
            255,
            "Fatal error: Uncaught PHPMD\\Exception\\RuleSetNotFoundException: Cannot find specified rule-set \"phpmd.xml\".\n"
        );

        $this->assertStringContainsString(
            "✘  PHPMD did not complete for controllers/ (exit 255)\n"
            . "     Fatal error: Uncaught PHPMD\\Exception\\RuleSetNotFoundException: Cannot find specified rule-set \"phpmd.xml\".\n",
            $suite
        );
        $this->assertStringNotContainsString('PHPMD did not complete for services/', $suite);
        $this->assertStringContainsString(self::ONE_FAILED, $suite, 'PHPMD fails once, PHPCPD still runs');
        $this->assertSame(1, $status, $suite);
    }

    public function testTheMessageOfAToolThatDidNotCompleteIsShown(): void
    {
        [, $fixer] = $this->runSuite('fixer', 1, "PHP runtime: 8.6.0\n" . self::UNSUPPORTED_PHP . "\n");
        [, $phpcs] = $this->runSuite('phpcs', 255, self::PHPCS_SUMMARY . "Fatal error: Allowed memory size exhausted\n");

        $this->assertStringContainsString(
            "✘  PHP-CS-Fixer did not complete (exit 1)\n     PHP runtime: 8.6.0\n     " . self::UNSUPPORTED_PHP . "\n",
            $fixer
        );
        $this->assertStringContainsString("✘  PSR-12: phpcs did not complete (exit 255)\n", $phpcs);
        $this->assertStringNotContainsString('error(s) found', $phpcs, 'a report without its total is no count of errors');
        $this->assertStringContainsString(
            "     /var/www/services/ExampleService.php                  3       0\n     Fatal error: Allowed memory size exhausted\n",
            $phpcs
        );
    }

    public function testFindingsAreCountedAndListed(): void
    {
        $summary = self::PHPCS_SUMMARY . "----------------------------------------------------------------------\n"
            . "A TOTAL OF 3 ERRORS AND 0 WARNINGS WERE FOUND IN 1 FILE\n"
            . "----------------------------------------------------------------------\n";
        $canFix = static fn (int $count): string => $summary . "PHPCBF CAN FIX {$count} OF THESE SNIFF VIOLATIONS AUTOMATICALLY\n"
            . "----------------------------------------------------------------------\n";
        [$fixableStatus, $fixable] = $this->runSuite('phpcs', 1, $canFix(3));
        [$phpcsStatus, $phpcs] = $this->runSuite('phpcs', 2, $summary);
        [$bothStatus, $both] = $this->runSuite('phpcs', 3, $canFix(2));
        [$fixerStatus, $fixer] = $this->runSuite(
            'fixer',
            8,
            self::FIXER_HEAD . "   1) services/ExampleService.php\n   2) models/Example.php\n\n"
            . "Found 2 of 543 files that can be fixed in 2.091 seconds, 324.00 MB memory used\n"
        );

        foreach ([$fixable, $phpcs, $both] as $suite) {
            $this->assertStringNotContainsString('did not complete', $suite);
            $this->assertStringContainsString("✘  PSR-12: 3 error(s) found\n", $suite);
            $this->assertStringContainsString("     A TOTAL OF 3 ERRORS AND 0 WARNINGS WERE FOUND IN 1 FILE\n", $suite);
            $this->assertStringContainsString(self::ONE_FAILED, $suite);
        }
        $this->assertSame(1, $fixableStatus, $fixable);
        $this->assertSame(1, $phpcsStatus, $phpcs);
        $this->assertStringContainsString("     PHPCBF CAN FIX 2 OF THESE SNIFF VIOLATIONS AUTOMATICALLY\n", $both);
        $this->assertSame(1, $bothStatus, $both);
        $this->assertStringContainsString(
            "✘  PHP-CS-Fixer: 2 file(s) need fixing — run: php vendor/bin/php-cs-fixer fix\n"
            . "        1) services/ExampleService.php\n        2) models/Example.php\n",
            $fixer
        );
        $this->assertSame(1, $fixerStatus, $fixer);
    }

    public function testEveryLinePhpmdPrintsStillCountsAsAViolation(): void
    {
        $violation = "/var/www/services/ExampleService.php:12\tCyclomaticComplexity\tThe method run() has a Cyclomatic Complexity of 10.\n";
        [$violations, $suite] = $this->runSuite('phpmd', 2, $violation);
        [$printed, $deprecation] = $this->runSuite('phpmd', 0, "Deprecated: something PHPMD calls is deprecated\n");

        $this->assertStringContainsString("✘  PHPMD: 7 violation(s) found\n", $suite, 'one line in each of the 7 directories');
        $this->assertStringNotContainsString('did not complete', $suite);
        $this->assertSame(1, $violations, $suite);
        $this->assertStringContainsString("✘  PHPMD: 7 violation(s) found\n     Deprecated: something PHPMD calls is deprecated\n", $deprecation);
        $this->assertSame(1, $printed, $deprecation);
    }

    /**
     * An exit 1 with "Found N code clones" is clones: phpcpd writes "clones"
     * for one clone too. The output is that of phpcpd 9.2.0, which marks a
     * clone whose variable names differ "[inconsistent]".
     */
    public function testClonesAreCountedAndListed(): void
    {
        [$status, $suite] = $this->runSuite(
            'phpcpd',
            1,
            self::PHPCPD_HEAD . self::PHPCPD_PROGRESS . "Found 2 code clones with 72 duplicated lines in 4 files:\n\n"
            . "  - /var/www/config/services.php:178-218 (40 lines) [inconsistent]\n    /var/www/config/test.php:231-271\n\n"
            . "  - /var/www/services/ExampleService.php:49-81 (32 lines)\n    /var/www/services/OtherService.php:101-133\n\n"
            . "0.07% duplicated lines out of 99336 total lines of code.\n"
            . "Average code clone size is 36 lines, the largest code clone has 40 lines\n\nTime: 00:00.334, Memory: 106.00 MB\n"
        );
        [$oneStatus, $one] = $this->runSuite(
            'phpcpd',
            1,
            self::PHPCPD_HEAD . self::PHPCPD_PROGRESS . "Found 1 code clones with 31 duplicated lines in 2 files:\n\n"
            . "  - /var/www/services/ExampleService.php:5-36 (31 lines) [inconsistent]\n    /var/www/services/OtherService.php:5-36\n\n"
            . "0.03% duplicated lines out of 99336 total lines of code.\n"
            . "Average code clone size is 31 lines, the largest code clone has 31 lines\n\nTime: 00:00.334, Memory: 106.00 MB\n"
        );

        $this->assertStringContainsString(
            "✘  PHPCPD: 2 clone(s) found\n     Copy/Paste Detector 9.2.0\n",
            $suite
        );
        $this->assertStringContainsString(
            "     Found 2 code clones with 72 duplicated lines in 4 files:\n     \n"
            . "       - /var/www/config/services.php:178-218 (40 lines) [inconsistent]\n",
            $suite
        );
        $this->assertStringNotContainsString('did not complete', $suite);
        $this->assertStringContainsString(self::ONE_FAILED, $suite);
        $this->assertSame(1, $status, $suite);
        $this->assertStringContainsString("✘  PHPCPD: 1 clone(s) found\n", $one);
        $this->assertStringNotContainsString('did not complete', $one);
        $this->assertSame(1, $oneStatus, $one);
    }

    /**
     * The app container's php.ini only logs errors, so a tool that ends with
     * a fatal error prints nothing of it unless PHP runs with
     * -d display_errors=stderr: every run of a tool has it (StyleSuitePhpmdTest
     * shows the difference with the real PHPMD), and so does every --version
     * probe, under whose failed check the fatal error shows.
     */
    public function testEveryToolRunsWithPhpShowingItsErrors(): void
    {
        [$status, $suite] = $this->runSuite('phpcs', 0, '');
        $this->assertSame(0, $status, $suite);

        $runs = array_values(array_filter($this->calls(), static fn (string $call): bool => !str_ends_with($call, ' --version')));
        $probes = array_values(array_filter($this->calls(), static fn (string $call): bool => str_ends_with($call, ' --version')));
        $this->assertSame(
            [
                '-d display_errors=stderr vendor/bin/phpcs --version',
                '-d display_errors=stderr vendor/bin/php-cs-fixer --version',
                '-d display_errors=stderr vendor/bin/phpmd --version',
                '-d display_errors=stderr vendor/bin/phpcpd --version',
            ],
            $probes
        );
        foreach (self::TOOL_RUNS as $tool) {
            $this->assertNotEmpty(
                array_filter($runs, static fn (string $call): bool => str_contains($call, $tool)),
                "a run of {$tool}"
            );
        }
        $showsItsErrors = '~^-d display_errors=stderr (?:'
            . implode('|', array_map(static fn (string $tool): string => preg_quote($tool, '~'), self::TOOL_RUNS))
            . ')~';
        foreach ($runs as $call) {
            $this->assertMatchesRegularExpression($showsItsErrors, $call, 'php runs the tool with -d display_errors=stderr');
        }
    }

    public function testACleanRunPasses(): void
    {
        [$status, $suite] = $this->runSuite('phpcs', 0, '');

        $this->assertStringContainsString("✔  PSR-12 check passed\n", $suite);
        $this->assertStringContainsString("✔  PHP-CS-Fixer passed (0 fixable issues)\n", $suite);
        $this->assertStringContainsString("✔  PHPMD passed (no violations)\n", $suite);
        $this->assertStringContainsString("✔  PHPCPD passed (no duplications)\n", $suite);
        $this->assertStringContainsString('Results: 4 passed  0 failed  0 skipped', $suite);
        $this->assertSame(0, $status, $suite);
    }

    /**
     * Runs bin/tests-style.sh with $tool printing $output and exiting with
     * $exitCode, the other tools clean.
     *
     * @return array{0: int, 1: string} exit code, output without colours
     */
    private function runSuite(string $tool, int $exitCode, string $output): array
    {
        foreach (array_replace(self::CLEAN, [$tool => [$exitCode, $output]]) as $name => [$code, $text]) {
            file_put_contents("{$this->directory}/{$name}.rc", (string)$code);
            file_put_contents("{$this->directory}/{$name}.out", $text);
        }
        file_put_contents($this->directory . '/calls', '');
        $process = proc_open(
            ['bash', dirname(__DIR__, 3) . '/bin/tests-style.sh'],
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
     * The arguments of each call of php that the last run made.
     *
     * @return list<string>
     */
    private function calls(): array
    {
        return file($this->directory . '/calls', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
