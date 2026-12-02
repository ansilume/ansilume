<?php

declare(strict_types=1);

namespace app\commands;

use app\models\Job;

/**
 * Seeds a finished job of e2e-template that was launched with the limit
 * "@/etc/passwd", as 2.16.0 and older took it, for the re-launch regression
 * of jobs/cancel-relaunch.spec.ts: the Re-launch button of its page is
 * refused with AnsiblePathRules::LIMIT_FILE (RelaunchService,
 * JobLaunchInput::check()) and launches no job.
 *
 * The job record's rule refuses such a limit on a new record, so the seeder
 * saves it without validation, as such a record stands in the database after
 * the update. It succeeded two days ago, as it did on 2.16.0 (Ansible read
 * the file as host patterns, matched no host and skipped the play): a
 * finished job, which no runner claims, outside the dashboard's last 24
 * hours. It is launched by e2e-admin, so the teardown removes it with the
 * jobs of the e2e users. Idempotent: seeding again keeps the job and stores
 * its limit, status and times again.
 */
class E2eRefusedLimitJobSeeder
{
    /** The job's execution command, by which the spec finds it (lib/jobs.ts, seededJobId()). */
    public const JOB = 'e2e-refused-limit-job';

    /** The limit it was launched with: Ansible reads a pattern that starts with "@" as a file on the runner. */
    public const LIMIT = '@/etc/passwd';

    /** How long ago it finished, in seconds: two days. */
    public const FINISHED_AGO = 172800;

    /** What the seed prints; sprintf(): the job's ID and LIMIT. */
    public const SEEDED = "  Seeded job #%d of e2e-template, launched with the limit %s before the rule.\n";

    /** How long it ran, in seconds. */
    private const RAN_FOR = 30;

    /** @var callable(string): void */
    private $logger;

    /** @param callable(string): void $logger */
    public function __construct(callable $logger)
    {
        $this->logger = $logger;
    }

    public function seed(int $userId, int $templateId): void
    {
        $job = Job::findOne(['job_template_id' => $templateId, 'execution_command' => self::JOB]) ?? new Job();
        $finishedAt = time() - self::FINISHED_AGO;
        $job->job_template_id = $templateId;
        $job->launched_by = $userId;
        $job->status = Job::STATUS_SUCCEEDED;
        $job->exit_code = 0;
        $job->limit = self::LIMIT;
        $job->execution_command = self::JOB;
        $job->timeout_minutes = 120;
        $job->has_changes = 0;
        $job->queued_at = $finishedAt - self::RAN_FOR - 5;
        $job->started_at = $finishedAt - self::RAN_FOR;
        $job->finished_at = $finishedAt;
        $job->save(false);
        // After the save, whose TimestampBehavior stamps the record with the time of the seed.
        $job->updateAttributes(['created_at' => $job->queued_at, 'updated_at' => $finishedAt]);

        ($this->logger)(sprintf(self::SEEDED, $job->id, self::LIMIT));
    }
}
