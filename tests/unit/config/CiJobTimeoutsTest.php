<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every job of the CI workflow has a time limit with room above its
 * longest runs.
 *
 * Regression: the PHPUnit job had 20 minutes. It took 19 for 2.17.0 and 18
 * for 0dd1ea9, and GitHub canceled it after 20 for eb3a48d, during the
 * integration tests ("The operation was canceled."), which left main red
 * without a failing test. The E2E job took 25 of its 30 minutes for 2.17.0,
 * and 26 for 2.18.0 without runners, whose specs then failed at once; with
 * runner-1, runner-2 and the schedule-runner (CiE2eRunnersTest) the specs
 * whose jobs they run add their waits, so it has 55.
 * Each suite grows with its tests: raise a limit before a job's runs come
 * near it.
 */
final class CiJobTimeoutsTest extends TestCase
{
    /** The least time limit of each suite, in minutes: about one and a half times its longest run. */
    private const LEAST_MINUTES = [
        'lint' => 15,
        'style' => 15,
        'phpstan' => 15,
        'phpunit' => 30,
        'e2e' => 55,
    ];

    public function testRegressionEverySuiteHasRoomAboveItsLongestRuns(): void
    {
        $workflow = Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/ci.yaml');
        $this->assertIsArray($workflow);
        $job = $workflow['jobs']['test'] ?? null;
        $this->assertIsArray($job);
        $this->assertSame('${{ matrix.timeout }}', $job['timeout-minutes'] ?? null, 'the job takes its limit from the matrix');

        $limits = [];
        foreach ($job['strategy']['matrix']['include'] ?? [] as $entry) {
            $limits[(string)($entry['suite'] ?? '')] = (int)($entry['timeout'] ?? 0);
        }

        $this->assertSame(array_keys(self::LEAST_MINUTES), array_keys($limits), 'every suite of bin/tests-*.sh is a job');
        foreach (self::LEAST_MINUTES as $suite => $least) {
            $this->assertGreaterThanOrEqual($least, $limits[$suite], "the {$suite} job's time limit");
        }
    }
}
