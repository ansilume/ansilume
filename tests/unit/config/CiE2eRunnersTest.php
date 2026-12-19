<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The E2E job of CI starts the runners and the schedule-runner while a spec
 * needs them, and waits until both runners registered before the suite
 * starts.
 *
 * Regression: 2.18.0 added specs whose jobs runner-1 and runner-2 of the
 * stack run (tests/e2e/lib/run-helpers.ts) and a spec whose schedule the
 * schedule-runner fires. CI started only the app and its workers: the
 * runner group default, which the first registration creates, did not
 * exist, and 16 specs failed with "exactly one option default in
 * #jobtemplate-runner_group_id" (run 50374031823), while they passed on the
 * development stack, which runs every service.
 *
 * Regression: a runner registers only once a user exists, and CI's fresh
 * database has none: both runners kept answering "No users exist yet. Run
 * setup/admin first." and the E2E job of 2.19.0 failed after 300 s (run
 * 50499623436). The step creates the admin first, as a development stack
 * has one.
 *
 * The step runs as on GitHub (bash -e), with stand-ins for docker and sleep.
 */
final class CiE2eRunnersTest extends TestCase
{
    use RunsWorkflowSteps;

    private const CI = '.github/workflows/ci.yaml';

    private const STEP = 'Start runners and the schedule-runner';

    private const RUN_HELPERS = 'tests/e2e/lib/run-helpers.ts';

    /** What a spec may import from run-helpers.ts without needing a runner. */
    private const NEEDS_NO_RUNNER = ['uniqueName'];

    /** docker for the step: setup/admin exits STUB_SETUP_EXIT, every runner's health is STUB_HEALTH; notes each call in STUB_CALLS. */
    private const DOCKER = <<<'BASH'
        #!/usr/bin/env bash
        # docker for CiE2eRunnersTest
        printf '%s\n' "$*" >> "$STUB_CALLS"
        case "$*" in
            "compose exec -T -u www-data app php yii setup/admin "*) echo "Superadmin created."; exit "${STUB_SETUP_EXIT:-0}" ;;
            "inspect --format {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}} "*) echo "$STUB_HEALTH" ;;
            "compose logs "*) echo "the logs of $3" ;;
        esac
        BASH;

    /** sleep for the step: returns at once, and is noted in STUB_CALLS. */
    private const SLEEP = <<<'BASH'
        #!/usr/bin/env bash
        printf 'sleep %s\n' "$*" >> "$STUB_CALLS"
        BASH;

    public function testRegressionTheE2eJobStartsTheRunnersAndTheScheduleRunnerWhileASpecNeedsThem(): void
    {
        $specs = $this->specsThatNeedRunners();
        $this->assertContains('tests/e2e/tests/jobs/run-to-completion.spec.ts', $specs, 'the rule finds the specs that run jobs');
        $this->assertContains('tests/e2e/tests/schedules/schedule-runner.spec.ts', $specs, 'the rule finds the spec of the schedule-runner');
        $this->assertNotContains('tests/e2e/tests/audit-log/filters-more.spec.ts', $specs, 'uniqueName() needs no runner');

        $step = $this->step();
        $this->assertSame("matrix.suite == 'e2e'", $step['if'] ?? null, 'only the E2E job starts them');
        $this->assertSame(1, preg_match('/^\s*docker compose up -d (runner-[^\n]+)$/m', (string)($step['run'] ?? ''), $start), 'the step starts the runners');
        $started = preg_split('/\s+/', trim($start[1] ?? '')) ?: [];

        $needed = array_merge($this->runnersOfRunHelpers(), ['schedule-runner']);
        foreach ($needed as $service) {
            $this->assertContains($service, $started, "the E2E job starts {$service}, which " . implode(', ', $specs) . ' need');
        }
    }

    public function testTheRunnersAreThoseOfTheStack(): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 3) . '/docker-compose.yml');
        $this->assertIsArray($compose);
        $runners = $this->runnersOfRunHelpers();
        $this->assertSame(['runner-1', 'runner-2'], $runners);
        foreach ($runners as $runner) {
            $service = $compose['services'][$runner] ?? null;
            $this->assertIsArray($service, "docker-compose.yml has the service {$runner}");
            $this->assertSame(['php', 'yii', 'runner/start'], $service['command'] ?? null);
            $this->assertContains('RUNNER_BOOTSTRAP_SECRET=${RUNNER_BOOTSTRAP_SECRET}', $service['environment'] ?? [], "{$runner} registers with the bootstrap secret of .env");
            $this->assertContains('RUNNER_GROUP=${RUNNER_GROUP:-}', $service['environment'] ?? [], "{$runner} registers into the group default unless .env names another");
            $this->assertStringContainsString("runtime/runner-{$runner}.token", implode(' ', (array)($service['healthcheck']['test'] ?? [])), "{$runner}'s health check passes once it holds its token");
        }
    }

    public function testTheStepComesAfterTheAppIsHealthyAndBeforeTheSuite(): void
    {
        $names = array_map(
            static fn (mixed $step): string => is_array($step) ? (string)($step['name'] ?? '') : '',
            $this->workflow(self::CI)['jobs']['test']['steps'] ?? []
        );
        $at = array_search(self::STEP, $names, true);
        $this->assertIsInt($at);
        $this->assertGreaterThan(array_search('Wait for app to be healthy', $names, true), $at);
        $this->assertLessThan(array_search('Run ${{ matrix.name }}', $names, true), $at);

        $env = $this->step()['env'] ?? [];
        $build = $this->stepNamed('Build and start services')['env'] ?? [];
        $this->assertSame($build, $env, 'the images of the build: the same UID and GID');
    }

    public function testTheStepWaitsUntilBothRunnersRegistered(): void
    {
        [$exit, $output, $calls] = $this->runStep('healthy');

        $this->assertSame(0, $exit, $output);
        $this->assertSame('compose up -d runner-1 runner-2 schedule-runner', $calls[1] ?? null);
        $this->assertContains('inspect --format {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}} ansilume_runner_1', $calls);
        $this->assertContains('inspect --format {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}} ansilume_runner_2', $calls);
        $this->assertStringContainsString("ansilume_runner_1 registered (healthy)\nansilume_runner_2 registered (healthy)", $output);

        $compose = Yaml::parseFile(dirname(__DIR__, 3) . '/docker-compose.yml');
        $this->assertIsArray($compose);
        $this->assertSame('ansilume_runner_1', $compose['services']['runner-1']['container_name'] ?? null, 'the container the step waits for');
        $this->assertSame('ansilume_runner_2', $compose['services']['runner-2']['container_name'] ?? null, 'the container the step waits for');
    }

    public function testRegressionTheAdminExistsBeforeTheRunnersStartAndItsPasswordIsMasked(): void
    {
        [$exit, $output, $calls] = $this->runStep('healthy');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, preg_match('/^compose exec -T -u www-data app php yii setup\/admin admin admin@example\.com ([0-9a-f]{48})$/', $calls[0] ?? '', $admin), 'setup/admin runs first, as www-data: ' . ($calls[0] ?? ''));
        $password = $admin[1] ?? '';
        $this->assertSame('compose up -d runner-1 runner-2 schedule-runner', $calls[1] ?? null, 'the runners start after it');
        $this->assertStringStartsWith("::add-mask::{$password}\n", $output, 'GitHub masks the password before anything prints it');
        $this->assertSame(1, substr_count($output, $password), 'only the mask names it');

        [, , $again] = $this->runStep('healthy');
        $this->assertNotSame($calls[0], $again[0] ?? null, 'a new password every run');
    }

    public function testAFailedSetupFailsTheStepBeforeTheRunnersStart(): void
    {
        [$exit, $output, $calls] = $this->runStep('healthy', 1);

        $this->assertNotSame(0, $exit, $output);
        $this->assertCount(1, $calls, 'nothing after setup/admin');
        $this->assertStringStartsWith('compose exec -T -u www-data app php yii setup/admin ', $calls[0] ?? '');
    }

    public function testARunnerThatDoesNotRegisterFailsTheJobAfterFiveMinutesWithItsLogs(): void
    {
        [$exit, $output, $calls] = $this->runStep('starting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('::error::ansilume_runner_1 did not register with the server within 300 s (health: starting).', $output);
        $this->assertStringContainsString('the logs of runner-1', $output);
        $this->assertContains('compose logs runner-1 runner-2 nginx', $calls);
        $this->assertCount(60, array_filter($calls, static fn (string $call): bool => $call === 'sleep 5'), '60 polls of 5 s');
        $this->assertNotContains('inspect --format {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}} ansilume_runner_2', $calls);
    }

    /**
     * The specs under tests/e2e/tests that import more from run-helpers.ts
     * than NEEDS_NO_RUNNER.
     *
     * @return list<string>
     */
    private function specsThatNeedRunners(): array
    {
        $root = dirname(__DIR__, 3);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/tests/e2e/tests', \FilesystemIterator::SKIP_DOTS));
        $specs = [];
        foreach ($iterator as $file) {
            $path = (string)$file;
            if (!str_ends_with($path, '.spec.ts')) {
                continue;
            }
            preg_match_all("/import\s*\{([^}]*)\}\s*from\s*'[.\/]*lib\/run-helpers'/", (string)file_get_contents($path), $imports);
            $names = preg_split('/[\s,]+/', implode(',', $imports[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (array_diff($names, self::NEEDS_NO_RUNNER) !== []) {
                $specs[] = substr($path, strlen($root) + 1);
            }
        }
        sort($specs);

        return $specs;
    }

    /**
     * RUNNERS of run-helpers.ts: the runners of the stack the specs wait for.
     *
     * @return list<string>
     */
    private function runnersOfRunHelpers(): array
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/' . self::RUN_HELPERS);
        $this->assertSame(1, preg_match('/export const RUNNERS = \[([^\]]*)\]/', $source, $match), self::RUN_HELPERS . ' names RUNNERS');
        preg_match_all("/'([^']+)'/", $match[1], $names);

        return $names[1];
    }

    /**
     * Runs the step as GitHub does; its exit code, output and docker and
     * sleep calls.
     *
     * @return array{0: int, 1: string, 2: list<string>}
     */
    private function runStep(string $health, int $setupExit = 0): array
    {
        $calls = $this->directory() . '/calls';
        touch($calls);
        $step = $this->step();
        $shell = $this->githubShell($this->workflow(self::CI), 'test', $step);

        [$exit, $stdout, $stderr] = $this->runScriptWithShell(
            $shell,
            (string)($step['run'] ?? ''),
            ['STUB_CALLS' => $calls, 'STUB_HEALTH' => $health, 'STUB_SETUP_EXIT' => (string)$setupExit],
            ['docker' => self::DOCKER, 'sleep' => self::SLEEP],
        );
        $lines = array_values(array_filter(explode("\n", (string)file_get_contents($calls)), static fn (string $line): bool => $line !== ''));

        return [$exit, $stdout . $stderr, $lines];
    }

    /**
     * @return array<string, mixed>
     */
    private function step(): array
    {
        return $this->stepNamed(self::STEP);
    }

    /**
     * @return array<string, mixed>
     */
    private function stepNamed(string $name): array
    {
        foreach ($this->workflow(self::CI)['jobs']['test']['steps'] ?? [] as $step) {
            if (is_array($step) && ($step['name'] ?? null) === $name) {
                /** @var array<string, mixed> $step */
                return $step;
            }
        }
        $this->fail(sprintf('The test job of %s has no step named %s.', self::CI, $name));
    }
}
