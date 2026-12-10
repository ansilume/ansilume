<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\models\Job;
use app\models\Project;
use app\services\JobRevision;
use app\tests\integration\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * JobRevision::record(): the commit a runner reports with a job's
 * completion is stored in job.scm_revision when it is 40 (SHA-1) or 64
 * (SHA-256) lower-case hex digits and the job has none yet. Any other value
 * (none, null, another shape, a list, a number) stores nothing and throws
 * nothing, so that it never fails the completion; a second report does not
 * change the first. Only a job of a git project has a commit: the project
 * its launch recorded (runner_payload project_id), where the claim runs the
 * job, as it is when the job completes.
 */
class JobRevisionTest extends DbTestCase
{
    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const OTHER_SHA1 = '1b2e3f4a5c6d7e8f90a1b2c3d4e5f60718293a4b';

    private const SHA256 = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    /**
     * @return array<string, array{0: string}>
     */
    public static function commitProvider(): array
    {
        return [
            'SHA-1, 40 hex digits' => [self::SHA1],
            'SHA-256, 64 hex digits' => [self::SHA256],
        ];
    }

    #[DataProvider('commitProvider')]
    public function testACommitIsStored(string $commit): void
    {
        $job = $this->runningJob();

        JobRevision::record($job, $commit);

        $this->assertSame($commit, $job->scm_revision, 'the model shows what was stored');
        $this->assertSame([], $job->getDirtyAttributes(['scm_revision']), 'and holds it as stored');
        $this->assertSame($commit, $this->storedRevisionOf($job));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function otherShapeProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'upper case' => [strtoupper(self::SHA1)],
            'mixed case' => ['C59644280db0b2ea2792d572f8ba1843ff8c625f'],
            '39 hex digits' => [substr(self::SHA1, 0, 39)],
            '41 hex digits' => [self::SHA1 . 'a'],
            '63 hex digits' => [substr(self::SHA256, 0, 63)],
            '65 hex digits' => [self::SHA256 . 'a'],
            'an abbreviated commit' => ['c596442'],
            'a character that is no hex digit' => ['g' . substr(self::SHA1, 1)],
            'leading space' => [' ' . self::SHA1],
            'trailing space' => [self::SHA1 . ' '],
            // Regression: "$" of a PCRE pattern also matches before a final
            // line end, which would have stored the line end with the commit.
            'trailing line end' => [self::SHA1 . "\n"],
            // ...and 65 characters would not fit the column: the completion would fail.
            'SHA-256 with a trailing line end' => [self::SHA256 . "\n"],
            'a ref name' => ['refs/heads/main'],
            'markup' => ['<img src=x onerror=alert(1)>'],
            'an integer' => [1234567],
            'a float beyond the int range' => [1.0E+30],
            'infinity' => [INF],
            'true' => [true],
            'false' => [false],
            'an empty list' => [[]],
            'a list with a commit' => [[self::SHA1]],
            'an object with a commit' => [['sha' => self::SHA1]],
        ];
    }

    #[DataProvider('otherShapeProvider')]
    public function testAValueOfAnotherShapeStoresNothing(mixed $reported): void
    {
        $job = $this->runningJob();

        JobRevision::record($job, $reported);

        $this->assertNull($job->scm_revision);
        $this->assertNull($this->storedRevisionOf($job));
    }

    public function testASecondReportDoesNotChangeTheFirst(): void
    {
        $job = $this->runningJob();
        JobRevision::record($job, self::SHA1);

        JobRevision::record($job, self::OTHER_SHA1);
        $copy = Job::findOne($job->id);
        $this->assertNotNull($copy);
        JobRevision::record($copy, self::SHA256);

        $this->assertSame(self::SHA1, $job->scm_revision);
        $this->assertSame(self::SHA1, $copy->scm_revision, 'a copy loaded before the report keeps what the row has');
        $this->assertSame(self::SHA1, $this->storedRevisionOf($job));
    }

    /**
     * The update is conditional: a report through a copy of the job loaded
     * before another report was stored (two requests at once) changes
     * nothing.
     */
    public function testAReportThroughAStaleCopyDoesNotOverwrite(): void
    {
        $job = $this->runningJob();
        $stale = Job::findOne($job->id);
        $this->assertNotNull($stale);
        JobRevision::record($job, self::SHA1);

        JobRevision::record($stale, self::OTHER_SHA1);

        $this->assertSame(self::SHA1, $this->storedRevisionOf($job));
        $this->assertNull($stale->scm_revision, 'the stale copy is not told otherwise');
    }

    public function testOnlyTheReportedJobIsChanged(): void
    {
        $job = $this->runningJob();
        $other = $this->runningJob();

        JobRevision::record($job, self::SHA1);

        $this->assertNull($this->storedRevisionOf($other));
    }

    /**
     * Regression (review of the job's commit): the server stored a commit
     * reported for a job of a manual project, which only the runners of this
     * release leave out, so that the API showed a commit for a manual
     * project once a runner sent one.
     */
    public function testRegressionACommitOfAJobOfAManualProjectIsNotStored(): void
    {
        $userId = (int)$this->createUser('job-revision-manual')->id;
        $job = $this->runningJob($this->createProject($userId));

        JobRevision::record($job, self::SHA1);

        $this->assertNull($job->scm_revision);
        $this->assertNull($this->storedRevisionOf($job));
    }

    /**
     * A launch record that names no project the claim would sync: the claim
     * hands such a job to the runner as one of a manual project
     * (JobClaimService::resolveProjectScm()). The closure gives the job's
     * runner_payload for the ID of a git project.
     *
     * @return array<string, array{0: \Closure(int): ?string}>
     */
    public static function noGitProjectProvider(): array
    {
        return [
            'no launch record' => [static fn (int $gitId): ?string => null],
            'a launch record that is no JSON object' => [static fn (int $gitId): string => '"' . $gitId . '"'],
            'a launch record without a project' => [static fn (int $gitId): string => (string)json_encode(['playbook' => 'site.yml'])],
            'a project that is gone' => [static fn (int $gitId): string => (string)json_encode(['project_id' => $gitId + 987654])],
            'an ID of another shape' => [static fn (int $gitId): string => (string)json_encode(['project_id' => 'x' . $gitId])],
            'a list with the ID of the git project' => [static fn (int $gitId): string => (string)json_encode(['project_id' => [$gitId]])],
            'a fraction' => [static fn (int $gitId): string => (string)json_encode(['project_id' => $gitId + 0.5])],
        ];
    }

    /**
     * @param \Closure(int): ?string $payload
     */
    #[DataProvider('noGitProjectProvider')]
    public function testACommitOfAJobWhoseLaunchNamesNoGitProjectIsNotStored(\Closure $payload): void
    {
        $job = $this->runningJob();
        $gitId = (int)$this->launchedProjectIdOf($job);
        $job->runner_payload = $payload($gitId);
        $job->save(false);

        JobRevision::record($job, self::SHA1);

        $this->assertNull($job->scm_revision);
        $this->assertNull($this->storedRevisionOf($job));
    }

    /**
     * The project is the one the launch recorded, where the job ran, not the
     * one its job template uses now: a job launched in a git project keeps
     * its commit after the template moved to a manual project, and a job
     * launched in a manual project gets none after the template moved to a
     * git project.
     */
    public function testTheProjectIsTheOneTheLaunchRecorded(): void
    {
        $userId = (int)$this->createUser('job-revision-moved')->id;
        $inGit = $this->runningJob();
        $this->moveTemplateOf($inGit, $this->createProject($userId));
        $inManual = $this->runningJob($this->createProject($userId));
        $this->moveTemplateOf($inManual, $this->gitProject($userId));

        JobRevision::record($inGit, self::SHA1);
        JobRevision::record($inManual, self::OTHER_SHA1);

        $this->assertSame(self::SHA1, $this->storedRevisionOf($inGit));
        $this->assertNull($this->storedRevisionOf($inManual));
    }

    /**
     * The project as it is when the job completes: one that became manual
     * while the job ran has no checkout a runner syncs.
     */
    public function testAProjectThatBecameManualWhileTheJobRanGetsNoCommit(): void
    {
        $job = $this->runningJob();
        $project = Project::findOne($this->launchedProjectIdOf($job));
        $this->assertNotNull($project);
        $project->scm_type = Project::SCM_TYPE_MANUAL;
        $project->save(false);

        JobRevision::record($job, self::SHA1);

        $this->assertNull($this->storedRevisionOf($job));
    }

    /**
     * A job its runner runs, launched in $project (none: a new git project),
     * with the launch record (runner_payload) the launch service writes:
     * the project and the playbook.
     */
    private function runningJob(?Project $project = null): Job
    {
        $userId = (int)$this->createUser('job-revision')->id;
        $project ??= $this->gitProject($userId);
        $group = $this->createRunnerGroup($userId);
        $template = $this->createJobTemplate(
            (int)$project->id,
            (int)$this->createInventory($userId)->id,
            (int)$group->id,
            $userId
        );
        $job = $this->createJob((int)$template->id, $userId, Job::STATUS_RUNNING);
        $job->runner_payload = (string)json_encode(['project_id' => (int)$project->id, 'playbook' => 'site.yml']);
        $job->save(false);

        return $job;
    }

    private function gitProject(int $userId): Project
    {
        $project = $this->createProject($userId);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/infra.git';
        $project->save(false);

        return $project;
    }

    private function launchedProjectIdOf(Job $job): int
    {
        $projectId = $job->decodedRunnerPayload()['project_id'] ?? null;
        $this->assertIsInt($projectId);

        return $projectId;
    }

    /** $job's template now uses $project. */
    private function moveTemplateOf(Job $job, Project $project): void
    {
        $template = $job->jobTemplate;
        $this->assertNotNull($template);
        $template->project_id = $project->id;
        $template->save(false);
    }

    private function storedRevisionOf(Job $job): ?string
    {
        $value = Job::find()->select('scm_revision')->where(['id' => $job->id])->scalar();
        $this->assertNotFalse($value, 'the job exists');

        return $value === null ? null : (string)$value;
    }
}
