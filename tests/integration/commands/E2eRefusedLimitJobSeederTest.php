<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\E2eRefusedLimitJobSeeder;
use app\components\AnsiblePathRules;
use app\models\Job;
use app\services\JobLaunchRejectedException;
use app\services\RelaunchService;
use app\tests\integration\DbTestCase;

/**
 * The fixture of the re-launch regression of jobs/cancel-relaunch.spec.ts: a
 * finished job of a job template, launched with the limit "@/etc/passwd"
 * before the job record's rule refused it. The rollback removes it.
 */
class E2eRefusedLimitJobSeederTest extends DbTestCase
{
    /** A day, in seconds: the dashboard's window. */
    private const DAY = 86400;

    /** @var list<string> */
    private array $log = [];

    private ?int $userId = null;

    private ?int $templateId = null;

    public function testSeedsAFinishedJobLaunchedWithALimitTheRuleRefuses(): void
    {
        $before = time();
        $job = $this->seed();

        $this->assertSame(E2eRefusedLimitJobSeeder::LIMIT, $job->limit);
        $this->assertSame(
            AnsiblePathRules::LIMIT_FILE,
            AnsiblePathRules::limitRefusal((string)$job->limit),
            'a limit the rule refuses'
        );
        $this->assertSame(Job::STATUS_SUCCEEDED, $job->status);
        $this->assertTrue($job->isFinished(), 'finished: no runner claims it, and its page offers Re-launch');
        $this->assertSame($this->userId, (int)$job->launched_by, 'by the e2e user: the teardown removes it');
        $this->assertSame($this->templateId, (int)$job->job_template_id);
        $this->assertSame([sprintf(E2eRefusedLimitJobSeeder::SEEDED, $job->id, '@/etc/passwd')], $this->log);
        // Outside the dashboard's last 24 hours (Jobs Today counts by
        // created_at), not stamped with the time of the seed.
        $finishedAt = (int)$job->finished_at;
        $this->assertLessThanOrEqual(time() - E2eRefusedLimitJobSeeder::FINISHED_AGO, $finishedAt);
        $this->assertGreaterThanOrEqual($before - E2eRefusedLimitJobSeeder::FINISHED_AGO, $finishedAt);
        $this->assertLessThan(time() - self::DAY, (int)$job->created_at);
        $this->assertLessThan(time() - self::DAY, (int)$job->updated_at);
        $this->assertLessThan((int)$job->started_at, (int)$job->queued_at);
        $this->assertLessThan((int)$job->finished_at, (int)$job->started_at);
    }

    /**
     * What the spec expects: its re-launch is refused with the rule's
     * message, and no job is written.
     */
    public function testItsRelaunchIsRefusedWithTheRulesMessage(): void
    {
        $job = $this->seed();
        $jobs = (int)Job::find()->where(['job_template_id' => $this->templateId])->count();

        try {
            (new RelaunchService())->relaunch($job, (int)$this->userId);
            $this->fail('The re-launch was not refused.');
        } catch (JobLaunchRejectedException $e) {
            $this->assertSame(AnsiblePathRules::LIMIT_FILE, $e->getMessage());
        }

        $this->assertSame($jobs, (int)Job::find()->where(['job_template_id' => $this->templateId])->count());
    }

    public function testSeedingAgainKeepsTheJobAndStoresItsLimitStatusAndTimesAgain(): void
    {
        $job = $this->seed();
        $job->updateAttributes([
            'limit' => 'web',
            'status' => Job::STATUS_RUNNING,
            'finished_at' => null,
            'created_at' => time(),
        ]);

        $again = $this->seed();

        $this->assertSame((int)$job->id, (int)$again->id);
        $this->assertSame(1, (int)Job::find()->where(['execution_command' => E2eRefusedLimitJobSeeder::JOB])->count());
        $this->assertSame(E2eRefusedLimitJobSeeder::LIMIT, $again->limit);
        $this->assertSame(Job::STATUS_SUCCEEDED, $again->status);
        $this->assertNotNull($again->finished_at);
        $this->assertLessThan(time() - self::DAY, (int)$again->created_at);
    }

    /**
     * Seeds the job; every seed of a test uses the same user and job
     * template.
     */
    private function seed(): Job
    {
        if ($this->templateId === null) {
            $user = $this->createUser();
            $project = $this->createProject($user->id);
            $inventory = $this->createInventory($user->id);
            $group = $this->createRunnerGroup($user->id);
            $this->userId = (int)$user->id;
            $this->templateId = (int)$this->createJobTemplate($project->id, $inventory->id, $group->id, $user->id)->id;
        }
        $seeder = new E2eRefusedLimitJobSeeder(function (string $line): void {
            $this->log[] = $line;
        });
        $seeder->seed((int)$this->userId, $this->templateId);

        $job = Job::findOne([
            'job_template_id' => $this->templateId,
            'execution_command' => E2eRefusedLimitJobSeeder::JOB,
        ]);
        $this->assertInstanceOf(Job::class, $job);

        return $job;
    }
}
