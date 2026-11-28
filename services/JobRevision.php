<?php

declare(strict_types=1);

namespace app\services;

use app\components\SubmittedId;
use app\models\Job;
use app\models\Project;

/**
 * The commit a job ran (job.scm_revision), as its runner reports it with the
 * job's completion (scm_revision of POST /api/runner/v1/jobs/<id>/complete):
 * a runner of this release reads it from its checkout of a git project
 * after its sync (RunnerController), and sends it with every completion
 * that follows that sync. A runner of an older release, a manual project
 * and a failed sync send none.
 *
 * The runner API stores it before it completes the job, so that what the
 * completion announces sees it. A value of another shape is ignored, never
 * refused: the completion of a job must not fail over the commit it names.
 * So is a commit reported for a job of no git project: only a git project's
 * job has a commit, also when a runner reports one for another job.
 */
final class JobRevision
{
    /**
     * The runner's completion body field, and the job's column and API
     * field.
     */
    public const FIELD = 'scm_revision';

    /**
     * A commit as git names it, in full: 40 (SHA-1) or 64 (SHA-256)
     * lower-case hex digits and nothing else; D, as "$" would also match
     * before a final line end.
     */
    public const PATTERN = '/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/D';

    /**
     * Stores $reported as the commit $job ran when it is a commit (PATTERN),
     * the job ran in a git project (ranInAGitProject()) and the job has none
     * yet: one conditional UPDATE, so that a second report, also one that
     * arrives at the same time, changes nothing. Any other value (none,
     * null, another shape, a list, a number), and any value for a job of no
     * git project, stores nothing. $job shows what this call stored.
     */
    public static function record(Job $job, mixed $reported): void
    {
        if (!is_string($reported) || preg_match(self::PATTERN, $reported) !== 1 || !self::ranInAGitProject($job)) {
            return;
        }
        $stored = Job::updateAll([self::FIELD => $reported], ['id' => $job->id, self::FIELD => null]);
        if ($stored > 0) {
            $job->setAttribute(self::FIELD, $reported);
            $job->setOldAttribute(self::FIELD, $reported);
        }
    }

    /**
     * Whether the project $job was launched in (project_id of its launch
     * record, where the claim runs it) is a git project now, whose checkout
     * a runner syncs. A manual project, a project that is gone and a launch
     * record that names none, or no ID, are not: the claim hands their jobs
     * to the runner as jobs of a manual project
     * (JobClaimService::resolveProjectScm()), which report no commit.
     */
    private static function ranInAGitProject(Job $job): bool
    {
        $projectId = SubmittedId::of($job->decodedRunnerPayload()['project_id'] ?? null);

        return $projectId !== null
            && Project::find()->where(['id' => $projectId, 'scm_type' => Project::SCM_TYPE_GIT])->exists();
    }
}
