<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real bin/tests-e2e.sh with a stand-in for docker whose workers
 * run as root for their first calls, as a worker does while its entrypoint
 * still runs (the composer install under flock, the chown -R of runtime/).
 *
 * Regression: the suite checked each worker once and seeded right after.
 * In the CI run of PR #32 the queue-worker's entrypoint was still running:
 * the check failed ("uid=0"), and the entrypoint's chown, which came after
 * the seed, gave the seed's root file locked.txt to www-data, so that
 * jobs/artifacts-unreadable.spec.ts read it (200 instead of 404). The check
 * waits now until every worker has reached its command, before the seed.
 *
 * Regression: the app and the runners run the same entrypoint, which the
 * suite did not wait for. After a restart of the runners right before the
 * suite, runner-1 was still in its composer install (under the flock) when
 * the workers were done; its chown -R of runtime/artifacts came one second
 * after the seed, and the three locked.txt tests of
 * jobs/artifacts-unreadable.spec.ts failed. The suite waits now until PID 1
 * of the app and of each runner no longer runs entrypoint.sh.
 */
final class E2eSuiteWaitsForEntrypointsTest extends TestCase
{
    private const STUB_DOCKER = <<<'BASH'
        #!/usr/bin/env bash
        # docker for E2eSuiteWaitsForEntrypointsTest: the queue-worker runs as
        # root for its first $ROOT_CALLS calls, runner-1's PID 1 runs the
        # entrypoint for its first $RUNNER_ENTRYPOINT_CALLS calls; every call
        # is noted in $STUBS/calls.
        printf '%s\n' "$*" >> "$STUBS/calls"
        case "$*" in
            "compose ps app --quiet") echo stubbed-app ;;
            "compose exec -T queue-worker sh -c "*)
                n=$(grep -c '^compose exec -T queue-worker ' "$STUBS/calls")
                if (( n <= ROOT_CALLS )); then echo "0 1000"; else echo "1000 1000"; fi ;;
            "compose exec -T notification-worker sh -c "*) echo "1000 1000" ;;
            "compose exec -T schedule-runner sh -c "*) [[ -n "${NO_SCHEDULE_RUNNER:-}" ]] && exit 1; echo "1000 1000" ;;
            "compose exec -T app sh -c "*) echo "php-fpm: master process (/usr/local/etc/php-fpm.conf) " ;;
            "compose exec -T runner-1 sh -c "*)
                n=$(grep -c '^compose exec -T runner-1 ' "$STUBS/calls")
                if (( n <= ${RUNNER_ENTRYPOINT_CALLS:-0} )); then
                    echo "/bin/sh /usr/local/bin/entrypoint.sh php yii runner/start "
                else
                    echo "php yii runner/start "
                fi ;;
            "compose exec -T runner-2 sh -c "*) [[ -n "${NO_RUNNER_2:-}" ]] && exit 1; echo "php yii runner/start " ;;
            "compose exec -T app php yii e2e/seed") echo "E2E seed complete." ;;
            "compose --profile e2e build playwright") echo "#1 [playwright] building" ;;
            "compose --profile e2e run --rm playwright") printf 'Running 2 tests using 1 worker\n\n  2 passed (1.0s)\n' ;;
            "compose exec -T app php yii e2e/teardown") echo "E2E teardown complete." ;;
            *) echo "unexpected: docker $*" >&2; exit 99 ;;
        esac
        BASH;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/e2e-suite-entrypoints-' . uniqid('', true);
        mkdir($this->directory, 0o700, true);
        file_put_contents($this->directory . '/docker', self::STUB_DOCKER . "\n");
        chmod($this->directory . '/docker', 0o755);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    public function testRegressionTheSuiteWaitsForAWorkerWhoseEntrypointStillRuns(): void
    {
        [$code, $output] = $this->runSuite(3, 300);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('queue-worker main process runs as www-data (uid=1000)', $output);
        $this->assertStringNotContainsString('gosu drop missing', $output);

        $calls = $this->calls();
        $lastCheck = max(array_keys(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'compose exec -T queue-worker '))));
        $seed = array_search('compose exec -T app php yii e2e/seed', $calls, true);
        $this->assertSame(4, count(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'compose exec -T queue-worker '))), 'three calls as root, then one as www-data');
        $this->assertIsInt($seed);
        $this->assertGreaterThan($lastCheck, $seed, 'the seed comes after the entrypoints ended');
    }

    public function testRegressionTheSuiteWaitsForARunnerWhoseEntrypointStillRuns(): void
    {
        [$code, $output] = $this->runSuite(0, 300, ['RUNNER_ENTRYPOINT_CALLS' => '3']);

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('still runs entrypoint.sh', $output);

        $calls = $this->calls();
        $runnerChecks = array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'compose exec -T runner-1 '));
        $seed = array_search('compose exec -T app php yii e2e/seed', $calls, true);
        $this->assertCount(4, $runnerChecks, 'three calls in the entrypoint, then one in the command');
        $this->assertIsInt($seed);
        $this->assertGreaterThan(max(array_keys($runnerChecks)), $seed, 'the seed comes after the runner\'s entrypoint ended');
        foreach (['app', 'runner-2'] as $service) {
            $this->assertContains("compose exec -T {$service} sh -c tr \"\\0\" \" \" < /proc/1/cmdline", $calls, "{$service} is asked too");
        }
    }

    public function testARunnerThatStaysInItsEntrypointFailsAfterTheWait(): void
    {
        [$code, $output] = $this->runSuite(0, 0, ['RUNNER_ENTRYPOINT_CALLS' => (string)PHP_INT_MAX]);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('runner-1 still runs entrypoint.sh after 0s — see docker compose logs runner-1', $output);
    }

    /** A runner that is not running, as on a stack without runners, is not waited for. */
    public function testARunnerThatIsNotRunningIsNotWaitedFor(): void
    {
        $started = microtime(true);
        [$code, $output] = $this->runSuite(0, 300, ['NO_RUNNER_2' => '1', 'E2E_ENTRYPOINT_POLL_SECONDS' => '30']);

        $this->assertSame(0, $code, $output);
        $this->assertLessThan(20, microtime(true) - $started, 'no poll of a runner that is not running');
        $this->assertSame(1, count(array_filter($this->calls(), static fn (string $call): bool => str_starts_with($call, 'compose exec -T runner-2 '))));
    }

    public function testAWorkerThatStaysRootFailsAfterTheWait(): void
    {
        [$code, $output] = $this->runSuite(PHP_INT_MAX, 0);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('queue-worker main process uid=0 (expected www-data uid=1000) after 0s — gosu drop missing', $output);
    }

    /** A worker that is not running, such as a schedule-runner a local stack did not start, is skipped at once, not waited for. */
    public function testAWorkerThatIsNotRunningIsSkippedWithoutWaiting(): void
    {
        $started = microtime(true);
        [$code, $output] = $this->runSuite(0, 300, ['NO_SCHEDULE_RUNNER' => '1', 'E2E_ENTRYPOINT_POLL_SECONDS' => '30']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('schedule-runner not running or /proc not readable', $output);
        $this->assertLessThan(20, microtime(true) - $started, 'no poll of a worker that is not running');
        $this->assertSame(1, count(array_filter($this->calls(), static fn (string $call): bool => str_starts_with($call, 'compose exec -T schedule-runner '))));
    }

    /**
     * @param array<string, string> $env more of the environment
     * @return array{0: int, 1: string} the exit code and the output, colours removed
     */
    private function runSuite(int $rootCalls, int $waitSeconds, array $env = []): array
    {
        $process = proc_open(
            ['bash', dirname(__DIR__, 3) . '/bin/tests-e2e.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->directory,
            array_replace([
                'PATH' => $this->directory . ':' . (string)getenv('PATH'),
                'HOME' => $this->directory,
                'STUBS' => $this->directory,
                'ROOT_CALLS' => (string)$rootCalls,
                'E2E_ENTRYPOINT_WAIT_SECONDS' => (string)$waitSeconds,
                'E2E_ENTRYPOINT_POLL_SECONDS' => '0',
            ], $env)
        );
        $this->assertIsResource($process);
        $output = (string)preg_replace('/\e\[[0-9;]*m/', '', (string)stream_get_contents($pipes[1]));
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    /** @return list<string> the calls of docker that the last run made */
    private function calls(): array
    {
        return file($this->directory . '/calls', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
