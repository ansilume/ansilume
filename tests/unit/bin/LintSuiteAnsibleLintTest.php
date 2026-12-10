<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real bin/tests-lint.sh from a copy in a directory of its own,
 * with a docker that has a stack whose app container answers the
 * ansible-lint calls as the test says, and a PATH without ansible-lint, so
 * that the suite takes the container's.
 *
 * Regression: up to 2.17.2 the check probed `dc ansible-lint --version` and
 * skipped as "ansible-lint not available" when the probe failed, so an
 * ansible-lint that could not start in the app container (a broken venv, an
 * image without /opt/ansible) left deploy/ unlinted and the suite passed.
 * Every image ships ansible-lint, so such a probe now fails the check with
 * its exit code and its output, as the style suite's checks do for their
 * tools (StyleSuiteExitStatusTest).
 */
class LintSuiteAnsibleLintTest extends TestCase
{
    /**
     * docker with a stack: ps names the app container, ansible-lint in it
     * does what STUB_ALINT_PROBE and STUB_ALINT_RUN say, everything else succeeds
     * quietly; `docker run` (ShellCheck's image) fails.
     */
    private const STUB_DOCKER = <<<'BASH'
        #!/usr/bin/env bash
        # docker for LintSuiteAnsibleLintTest
        if [[ "${1:-}" == compose && "${2:-}" == ps ]]; then
            echo 0123456789ab
            exit 0
        fi
        [[ "${1:-}" == compose && "${2:-}" == exec ]] || exit 1
        shift 4
        case "$*" in
            "ansible-lint --version")
                printf '%s' "${STUB_ALINT_PROBE_OUT:-}"
                exit "${STUB_ALINT_PROBE:-0}"
                ;;
            "bash -c cd deploy && ansible-lint 2>&1")
                echo "ansible-lint ran on deploy/"
                exit "${STUB_ALINT_RUN:-0}"
                ;;
        esac
        exit 0
        BASH;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/lint-suite-alint-' . uniqid('', true);
        mkdir($this->directory . '/repo/bin', 0o700, true);
        mkdir($this->directory . '/stubs', 0o700, true);
        foreach (['tests-lint.sh', 'tests-common.sh'] as $script) {
            $source = (string)file_get_contents(dirname(__DIR__, 3) . '/bin/' . $script);
            file_put_contents($this->directory . '/repo/bin/' . $script, $source);
            chmod($this->directory . '/repo/bin/' . $script, 0o755);
        }
        file_put_contents($this->directory . '/stubs/docker', self::STUB_DOCKER . "\n");
        chmod($this->directory . '/stubs/docker', 0o755);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    public function testRegressionAnAnsibleLintThatCannotStartFailsTheCheck(): void
    {
        $output = $this->runSuite(['STUB_ALINT_PROBE' => '127', 'STUB_ALINT_PROBE_OUT' => "bash: ansible-lint: command not found\n"]);

        $this->assertStringContainsString(
            "✘  ansible-lint could not start (exit 127)\n     bash: ansible-lint: command not found\n",
            $output
        );
        $this->assertStringNotContainsString('ansible-lint not available', $output);
        $this->assertStringNotContainsString('ansible-lint ran on deploy/', $output, 'the lint run after a failed probe');
    }

    public function testAProbeThatEndsWithoutOutputSaysSo(): void
    {
        $output = $this->runSuite(['STUB_ALINT_PROBE' => '255']);

        $this->assertStringContainsString("✘  ansible-lint could not start (exit 255)\n     (no output)\n", $output);
    }

    public function testAnAnsibleLintThatStartsLintsDeploy(): void
    {
        $this->assertStringContainsString(
            "✔  ansible-lint (production profile) passed\n",
            $this->runSuite([])
        );
    }

    public function testFindingsOfTheContainersAnsibleLintFailTheCheckWithItsOutput(): void
    {
        $output = $this->runSuite(['STUB_ALINT_RUN' => '2']);

        $this->assertStringContainsString(
            "✘  ansible-lint found issues in deploy/ (exit 2)\n     ansible-lint ran on deploy/\n",
            $output
        );
    }

    /**
     * Runs the suite with a PATH of the stubs and the system's directories,
     * without /usr/local/bin, where the images link ansible-lint.
     *
     * @param array<string, string> $env
     */
    private function runSuite(array $env): string
    {
        $process = proc_open(
            ['bash', $this->directory . '/repo/bin/tests-lint.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->directory . '/repo',
            ['PATH' => $this->directory . '/stubs:/usr/bin:/bin', 'HOME' => $this->directory] + $env
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        $output = (string)preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('Ansible Lint (deploy/)', $output, 'the suite reached the check');

        return $output;
    }
}
