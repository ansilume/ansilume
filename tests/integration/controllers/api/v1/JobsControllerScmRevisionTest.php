<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\controllers\api\v1\JobsController;
use app\models\Job;
use app\models\JobTemplate;
use app\models\Project;
use app\models\User;
use app\services\JobRevision;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\TeamScopeFixtures;

/**
 * scm_revision of GET /api/v1/jobs and GET /api/v1/jobs/{id}: the commit the
 * job ran, as its runner reported it with the job's completion
 * (job.scm_revision, JobRevision): 40 or 64 lower-case hex digits, the full
 * commit. null for a job whose runner reported none: a runner of an older
 * release, a job of a manual project, a job that has not run.
 */
class JobsControllerScmRevisionTest extends WebControllerTestCase
{
    use TeamScopeFixtures;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const SHA256 = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private User $admin;

    private JobTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUserWithRole('jobs-revision-admin', 'admin');
        $userId = (int)$this->admin->id;
        $project = $this->createProject($userId);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/infra.git';
        $project->save(false);
        $this->template = $this->createJobTemplate(
            (int)$project->id,
            (int)$this->createInventory($userId)->id,
            (int)$this->createRunnerGroup($userId)->id,
            $userId
        );
        $this->loginAs($this->admin);
    }

    public function testTheDetailAndTheListNameTheCommitTheJobRan(): void
    {
        $sha1 = $this->jobThatRanAt(self::SHA1);
        $sha256 = $this->jobThatRanAt(self::SHA256);
        $none = $this->createJob((int)$this->template->id, (int)$this->admin->id, Job::STATUS_SUCCEEDED);
        $expected = [(int)$none->id => null, (int)$sha256->id => self::SHA256, (int)$sha1->id => self::SHA1];

        $this->assertSame($expected, $this->revisionsOfTheList(), 'the list, newest first');
        foreach ($expected as $id => $commit) {
            $detail = $this->controller()->actionView($id);
            $this->assertIsArray($detail['data'] ?? null);
            $this->assertArrayHasKey('scm_revision', $detail['data'], 'job #' . $id);
            $this->assertSame($commit, $detail['data']['scm_revision'], 'job #' . $id);
        }
    }

    /**
     * The field follows exit_code and recovered_by_job_id, among the fields
     * of the job's outcome.
     */
    public function testTheFieldFollowsTheOutcomeOfTheJob(): void
    {
        $job = $this->jobThatRanAt(self::SHA1);

        $data = $this->controller()->actionView((int)$job->id)['data'] ?? null;

        $this->assertIsArray($data);
        $keys = array_keys($data);
        $at = array_search('recovered_by_job_id', $keys, true);
        $this->assertIsInt($at);
        $this->assertSame('scm_revision', $keys[$at + 1] ?? null);
    }

    /** A job launched in the template's git project, whose runner reported $commit. */
    private function jobThatRanAt(string $commit): Job
    {
        $job = $this->createJob((int)$this->template->id, (int)$this->admin->id, Job::STATUS_SUCCEEDED);
        $job->runner_payload = (string)json_encode(['project_id' => (int)$this->template->project_id, 'playbook' => 'site.yml']);
        $job->save(false);
        JobRevision::record($job, $commit);
        $this->assertSame($commit, $job->scm_revision);

        return $job;
    }

    /**
     * scm_revision of every job of the list, by job ID, as listed.
     *
     * @return array<int, mixed>
     */
    private function revisionsOfTheList(): array
    {
        $this->setQueryParams(['template_id' => (string)$this->template->id]);
        $listed = [];
        foreach ($this->controller()->actionIndex()['data'] as $job) {
            $this->assertIsArray($job);
            $this->assertArrayHasKey('scm_revision', $job);
            $listed[(int)$job['id']] = $job['scm_revision'];
        }

        return $listed;
    }

    private function controller(): JobsController
    {
        return new JobsController('api/v1/jobs', \Yii::$app);
    }
}
