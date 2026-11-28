<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\components\ProjectCheckout;
use app\controllers\api\v1\JobsController;
use app\models\Job;
use app\models\JobTemplate;
use app\models\Project;
use app\models\User;
use app\services\JobLaunchService;
use app\services\JobRevision;
use app\services\ProjectService;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\integration\services\RecordingNotificationDispatcher;
use app\tests\integration\TeamScopeFixtures;
use app\tests\unit\components\vault\TemporaryTree;

/**
 * What GET /api/v1/jobs/{id} (a JobDetail, as the launch and the cancel
 * answer it) says about the version a job ran, as the job page does
 * (JobCommit): the playbook and the project the job was launched with, as
 * its launch recorded them (playbook, project_id), and the commit the
 * server's copy of that project is at (server_commit), so that a client can
 * compare it with the commit the job ran (scm_revision) as the job page
 * does. The project is named only to a caller who may view it; the server's
 * copy is read only for a git project and a job whose commit is known.
 *
 * Regression (review of the job's commit): the job page compared the
 * server's copy of the launched project with the job's commit, while the
 * API answered only scm_revision, so that no API client could do the same
 * once the job template had moved to another project.
 */
class JobsControllerCommitTest extends WebControllerTestCase
{
    use RestoresComponents;
    use TeamScopeFixtures;
    use TemporaryTree;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const OTHER_SHA1 = '1b2e3f4a5c6d7e8f90a1b2c3d4e5f60718293a4b';

    private string $workspace;

    private User $admin;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->swapComponent('notificationDispatcher', new RecordingNotificationDispatcher());
        $this->workspace = $this->newTree();
        $this->swapComponent('projectCheckout', new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]));
        $this->admin = $this->createUserWithRole('jobs-commit-admin', 'admin');
        $this->project = $this->gitProject();
        $this->serverCopyAt($this->project, self::SHA1);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        $this->removeTrees();
        parent::tearDown();
    }

    public function testTheDetailNamesThePlaybookTheProjectAndTheCommitOfTheServersCopy(): void
    {
        $job = $this->ranAt($this->launch($this->template('deploy/site.yml')), self::SHA1);
        $this->loginAs($this->admin);

        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'deploy/site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => self::SHA1],
            $this->versionOf($job)
        );
    }

    public function testAServerCopyAtAnotherCommitIsNamed(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->serverCopyAt($this->project, self::OTHER_SHA1);
        $this->loginAs($this->admin);

        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => self::OTHER_SHA1],
            $this->versionOf($job)
        );
    }

    /**
     * The server's copy is read only to compare it with the job's commit: a
     * job whose runner reported none (it has not run, or an older runner ran
     * it) names the playbook and the project, but no commit of the copy.
     */
    public function testAJobWithoutACommitNamesNoCommitOfTheServersCopy(): void
    {
        $job = $this->launch($this->template('site.yml'));
        $this->loginAs($this->admin);

        $this->assertSame(
            ['scm_revision' => null, 'playbook' => 'site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => null],
            $this->versionOf($job)
        );
    }

    /**
     * A server's copy without a commit that can be read (not synced yet, or
     * removed) is named as none.
     */
    public function testAServerCopyWithoutACommitIsNamedAsNone(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        self::removeTree($this->workspace . '/' . $this->project->id);
        $this->loginAs($this->admin);

        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => null],
            $this->versionOf($job)
        );
    }

    /**
     * A manual project has no server's copy that the reader shows: none is
     * read, whatever commit was stored while the project was a git one.
     */
    public function testAManualProjectNamesNoCommitOfTheServersCopy(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->project->scm_type = Project::SCM_TYPE_MANUAL;
        $this->project->local_path = $this->workspace . '/' . $this->project->id;
        $this->project->save(false);
        $this->loginAs($this->admin);

        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => null],
            $this->versionOf($job)
        );
    }

    /**
     * A viewer sees what the job page shows a viewer: the project and the
     * commit of its server's copy, as the page's comparison (the reader
     * itself needs project.read-files).
     */
    public function testAViewerGetsTheProjectAndTheCommitOfTheServersCopy(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->loginAs($this->createUserWithRole('jobs-commit-viewer', 'viewer'));

        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => self::SHA1],
            $this->versionOf($job)
        );
    }

    /**
     * The project is the one the launch recorded, where the job ran. When
     * the job template has moved to another project since, which the caller
     * may see while the job's own project belongs to another team, the
     * caller gets the job, its playbook and its commit, but neither that
     * project nor its server's copy; the admin gets the job's own project,
     * not the template's new one.
     */
    public function testAProjectTheCallerMayNotSeeIsNotNamed(): void
    {
        $template = $this->template('site.yml');
        $job = $this->ranAt($this->launch($template), self::SHA1);
        $team = $this->createTeam((int)$this->admin->id);
        $this->createTeamProject((int)$team->id, (int)$this->project->id);
        $moved = $this->gitProject();
        $this->serverCopyAt($moved, self::OTHER_SHA1);
        $template->project_id = $moved->id;
        $template->save(false);

        $this->loginAs($this->createUserWithRole('jobs-commit-outsider', 'operator'));
        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'site.yml', 'project_id' => null, 'server_commit' => null],
            $this->versionOf($job)
        );

        $this->loginAs($this->admin);
        $this->assertSame(
            ['scm_revision' => self::SHA1, 'playbook' => 'site.yml', 'project_id' => (int)$this->project->id, 'server_commit' => self::SHA1],
            $this->versionOf($job)
        );
    }

    /**
     * A job without a launch record (the placeholder of a workflow approval
     * step, a job created outside the launch) names neither.
     */
    public function testAJobWithoutALaunchRecordNamesNeitherPlaybookNorProject(): void
    {
        $job = $this->createJob((int)$this->template('site.yml')->id, (int)$this->admin->id, Job::STATUS_SUCCEEDED);
        $this->assertNull($job->runner_payload);
        $this->loginAs($this->admin);

        $this->assertSame(
            ['scm_revision' => null, 'playbook' => null, 'project_id' => null, 'server_commit' => null],
            $this->versionOf($job)
        );
    }

    /**
     * The list leaves them out: they are the detail's, which reads the
     * caller's access to the project and the server's copy of one job.
     */
    public function testTheListLeavesThemOut(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->loginAs($this->admin);
        $this->setQueryParams(['template_id' => (string)$job->job_template_id]);

        $items = $this->controller()->actionIndex()['data'];

        $this->assertCount(1, $items);
        $this->assertIsArray($items[0]);
        $this->assertSame(self::SHA1, $items[0]['scm_revision'] ?? null);
        $this->assertSame([], array_intersect_key($items[0], array_flip(['playbook', 'project_id', 'server_commit'])));
    }

    // -- Helpers ------------------------------------------------------------------

    /**
     * What GET /api/v1/jobs/{id} answers about the version $job ran.
     *
     * @return array<string, mixed>
     */
    private function versionOf(Job $job): array
    {
        $data = $this->controller()->actionView((int)$job->id)['data'] ?? null;
        $this->assertIsArray($data);
        $fields = ['scm_revision', 'playbook', 'project_id', 'server_commit'];
        foreach ($fields as $field) {
            $this->assertArrayHasKey($field, $data);
        }

        return array_intersect_key(array_merge(array_flip($fields), $data), array_flip($fields));
    }

    private function gitProject(): Project
    {
        $project = $this->createProject((int)$this->admin->id);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/infra.git';
        $project->scm_branch = 'main';
        $project->status = Project::STATUS_SYNCED;
        $project->save(false);

        return $project;
    }

    /** The server's checkout of $project, at $commit (a detached HEAD). */
    private function serverCopyAt(Project $project, string $commit): void
    {
        $this->put($this->workspace . '/' . $project->id, '.git/HEAD', $commit . "\n");
    }

    private function template(string $playbook): JobTemplate
    {
        $userId = (int)$this->admin->id;
        $template = $this->createJobTemplate(
            (int)$this->project->id,
            (int)$this->createInventory($userId)->id,
            (int)$this->createRunnerGroup($userId)->id,
            $userId
        );
        $template->playbook = $playbook;
        $template->save(false);

        return $template;
    }

    /**
     * A launch of $template by the real launch service, which records the
     * project and the playbook in the job's runner payload.
     */
    private function launch(JobTemplate $template): Job
    {
        /** @var JobLaunchService $launcher */
        $launcher = \Yii::$app->get('jobLaunchService');
        $job = $launcher->launch($template, (int)$this->admin->id);
        $this->assertSame(Job::STATUS_QUEUED, $job->status, 'an ungated launch queues its job');

        return $job;
    }

    /** $job, finished, with the commit its runner reported. */
    private function ranAt(Job $job, string $commit): Job
    {
        Job::updateAll(['status' => Job::STATUS_SUCCEEDED, 'exit_code' => 0, 'finished_at' => time()], ['id' => $job->id]);
        $job->refresh();
        JobRevision::record($job, $commit);
        $this->assertSame($commit, $job->scm_revision);

        return $job;
    }

    private function controller(): JobsController
    {
        $app = \Yii::$app;
        $this->assertNotNull($app, 'the test bootstrap creates the application');

        return new JobsController('api/v1/jobs', $app);
    }
}
