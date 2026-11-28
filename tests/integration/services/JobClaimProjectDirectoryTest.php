<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\components\ProjectCheckout;
use app\components\SurveyDefinition;
use app\models\Credential;
use app\models\Job;
use app\models\Project;
use app\services\JobClaimRefusedException;
use app\services\JobClaimService;
use app\services\ProjectService;
use app\tests\integration\DbTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Where a runner runs a job (the claim's project_path,
 * JobClaimService::resolveProjectPath()): a git project's checkout, whatever
 * its stored local_path says; a manual project's directory as stored, unless
 * it lies inside the checkout of another project or holds the checkouts of
 * all projects (ProjectCheckout::refusalOf()): then the job fails before
 * execution, before any credential is decrypted.
 *
 * regression (finding 2 of the review of the manual-directory rule): the
 * claim sent the stored local_path to the runner as it was, for manual and
 * git projects alike. A manual project stored inside the checkout of another
 * team's project ran its jobs there, with that checkout's playbooks and
 * group_vars, on every runner that had the checkout; and a crafted
 * local_path of a git project made the runner run git and the playbook in
 * that directory until the next sync of the project reset it.
 */
class JobClaimProjectDirectoryTest extends DbTestCase
{
    use JobClaimFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpClaimFixtures();
    }

    protected function tearDown(): void
    {
        $this->restoreClaimServices();
        parent::tearDown();
    }

    /**
     * regression: the job of a manual project whose directory is the
     * checkout of another project, or a directory in it, ran there. The
     * runner's checkout may be one the server does not have, so the name
     * alone refuses it.
     */
    public function testRegressionAJobOfAManualProjectInsideAnotherCheckoutIsRefusedBeforeAnyCredential(): void
    {
        $other = $this->otherProject();
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-directory-token-4711']);
        $resolver = $this->spyCredentialResolver();

        foreach ([$this->projects()->localPath($other), $this->projects()->localPath($other) . '/roles'] as $directory) {
            $manual = $this->templateProject(Project::SCM_TYPE_MANUAL, $directory, 'web "eu"');
            $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['credential_id' => (int)$credential->id]);

            $payload = $this->claimNext();

            $this->assertNull($payload, "the runner gets no job: {$directory}");
            $this->assertSame([], $resolver->resolved, 'no credential was resolved, so none was decrypted');
            $job = $this->reloadJob($job);
            $this->assertSame(Job::STATUS_FAILED, $job->status);
            $this->assertNull($job->execution_command);
            $this->assertSame(
                [sprintf(JobClaimRefusedException::PROJECT_DIRECTORY_REFUSED, (int)$manual->id, SurveyDefinition::quote('web "eu"'), ProjectCheckout::OTHER_CHECKOUT)],
                $this->logLinesOf($job)
            );
            $this->assertSame(
                ['claim_refusal' => JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED, 'project_id' => (int)$manual->id],
                array_slice($this->auditContextOf($job), 3)
            );
        }
    }

    /**
     * regression (finding 1): a manual project whose directory is the
     * workspace or a directory above it ran its jobs with every checkout
     * below them.
     */
    public function testAJobOfAManualProjectThatHoldsTheCheckoutsIsRefused(): void
    {
        foreach ([$this->projects()->workspace(), '@runtime'] as $directory) {
            $manual = $this->templateProject(Project::SCM_TYPE_MANUAL, $directory);
            $job = $this->launchedJob($this->template);

            $this->assertNull($this->claimNext(), $directory);

            $job = $this->reloadJob($job);
            $this->assertSame(Job::STATUS_FAILED, $job->status);
            $this->assertSame(
                [sprintf(JobClaimRefusedException::PROJECT_DIRECTORY_REFUSED, (int)$manual->id, SurveyDefinition::quote((string)$manual->name), ProjectCheckout::HOLDS_CHECKOUTS)],
                $this->logLinesOf($job),
                $directory
            );
        }
    }

    /**
     * A manual project anywhere else runs its jobs in its directory as
     * stored, as before: it may exist on the runners only, and a runner of
     * an older release reads the same payload. Without a directory the
     * payload names NO_PROJECT_PATH, as before.
     */
    public function testAJobOfAManualProjectElsewhereRunsInItsDirectoryAsStored(): void
    {
        $cases = ['/opt/playbooks/web' => '/opt/playbooks/web', '/var/www/ansible/selftest' => '/var/www/ansible/selftest', '' => JobClaimService::NO_PROJECT_PATH];
        foreach ($cases as $directory => $expected) {
            $this->templateProject(Project::SCM_TYPE_MANUAL, $directory === '' ? null : (string)$directory);
            $job = $this->launchedJob($this->template);

            $payload = $this->claimNext();

            $this->assertIsArray($payload, (string)$directory);
            $this->assertSame((int)$job->id, $payload['job_id']);
            $this->assertSame($expected, $payload['project_path'], (string)$directory);
            $this->assertSame($expected . '/site.yml', $payload['playbook_path'], (string)$directory);
        }
    }

    /**
     * regression: a git project's job ran in its stored local_path, which a
     * crafted form had set to the checkout of another project, and before
     * its first sync in NO_PROJECT_PATH, which every such project shared. It
     * runs in its own checkout, which the runner clones.
     */
    public function testRegressionAJobOfAGitProjectRunsInItsOwnCheckout(): void
    {
        $other = $this->otherProject();
        foreach (['crafted' => $this->projects()->localPath($other), 'never synced' => null] as $case => $directory) {
            $git = $this->templateProject(Project::SCM_TYPE_GIT, $directory);
            $this->launchedJob($this->template);

            $payload = $this->claimNext();

            $this->assertIsArray($payload, $case);
            $this->assertSame($this->projects()->localPath($git), $payload['project_path'], $case);
            $this->assertSame($this->projects()->localPath($git) . '/site.yml', $payload['playbook_path'], $case);
            $this->assertSame(Project::SCM_TYPE_GIT, $payload['scm_type'], $case);
        }
    }

    /**
     * A job whose project is gone runs in NO_PROJECT_PATH, as before.
     */
    public function testAJobWhoseProjectIsGoneKeepsTheOldPath(): void
    {
        $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['project_id' => 0]);

        $payload = $this->claimNext();

        $this->assertIsArray($payload);
        $this->assertSame((int)$job->id, $payload['job_id']);
        $this->assertSame(JobClaimService::NO_PROJECT_PATH, $payload['project_path']);
    }

    /**
     * The Jobs tag of the API spec names the reason that job.finished
     * records, besides those of the approval and the inventory.
     */
    public function testTheApiSpecNamesTheRefusal(): void
    {
        $spec = Yaml::parseFile(dirname(__DIR__, 3) . '/web/openapi.yaml');
        $this->assertIsArray($spec);
        $jobs = array_values(array_filter($spec['tags'] ?? [], static fn (mixed $tag): bool => is_array($tag) && ($tag['name'] ?? null) === 'Jobs'));
        $this->assertCount(1, $jobs);
        $text = (string)preg_replace('/\s+/', ' ', (string)($jobs[0]['description'] ?? ''));

        $this->assertStringContainsString(
            'A job of a manual project whose directory lies inside the checkout of another project, or holds the checkouts of all projects, fails the same way, with `'
            . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED . '`',
            $text
        );
    }

    /**
     * The project of the fixtures' template, made a $scmType project with
     * the stored directory $directory (and $name, when given), as a save
     * before the fix stored it.
     */
    private function templateProject(string $scmType, ?string $directory, ?string $name = null): Project
    {
        $project = Project::findOne($this->template->project_id);
        $this->assertInstanceOf(Project::class, $project);
        $project->scm_type = $scmType;
        $project->scm_url = $scmType === Project::SCM_TYPE_GIT ? 'https://git.example.com/org/playbooks.git' : null;
        $project->local_path = $directory;
        if ($name !== null) {
            $project->name = $name;
        }
        $project->save(false);

        return $project;
    }

    /**
     * Another team's git project, whose checkout the runners keep.
     */
    private function otherProject(): Project
    {
        $other = $this->createProject((int)$this->launcher->id);
        $other->scm_type = Project::SCM_TYPE_GIT;
        $other->scm_url = 'https://git.example.com/team-a/playbooks.git';
        $other->save(false);

        return $other;
    }

    private function projects(): ProjectService
    {
        /** @var ProjectService $projects */
        $projects = \Yii::$app->get('projectService');

        return $projects;
    }
}
