<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\components\JobCommit;
use app\components\ProjectCheckout;
use app\controllers\JobController;
use app\models\Job;
use app\models\JobTemplate;
use app\models\Project;
use app\models\User;
use app\services\JobLaunchService;
use app\services\JobRevision;
use app\services\ProjectService;
use app\tests\integration\RestoresComponents;
use app\tests\integration\services\RecordingNotificationDispatcher;
use app\tests\integration\TeamScopeFixtures;
use app\tests\unit\components\vault\TemporaryTree;
use yii\base\Module;
use yii\helpers\Html;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The job page names the playbook the job was launched with (#detail-playbook)
 * and, once its runner reported it, the commit the job ran
 * (#detail-commit: short, the full one in its title; job.scm_revision). It
 * says whether the server's copy of the job's project is at the same commit
 * (JobCommit::SERVER_SAME) or at another one (JobCommit::SERVER_DIFFERS),
 * and links the playbook to the reader (JobCommit::VIEW_PLAYBOOK) for users
 * who may read project files (ProjectFileLink), in git projects. A viewer
 * sees the commit without the link. The project is the one the job was
 * launched with; a user who may not see it gets neither the comparison nor
 * the link.
 */
class JobControllerCommitTest extends WebControllerTestCase
{
    use RendersRealViews;
    use RestoresComponents;
    use TeamScopeFixtures;
    use TemporaryTree;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const OTHER_SHA1 = '1b2e3f4a5c6d7e8f90a1b2c3d4e5f60718293a4b';

    private const SHA256 = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private string $workspace;

    private User $admin;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->swapComponent('notificationDispatcher', new RecordingNotificationDispatcher());
        $this->workspace = $this->newTree();
        $this->swapComponent('projectCheckout', new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]));
        $this->admin = $this->createUserWithRole('job-commit-admin', 'admin');
        $this->project = $this->gitProject();
        $this->serverCopyAt($this->project, self::SHA1);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        $this->removeTrees();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function commitProvider(): array
    {
        return [
            'SHA-1' => [self::SHA1, 'c596442'],
            'SHA-256' => [self::SHA256, '0f1e2d3'],
        ];
    }

    #[DataProvider('commitProvider')]
    public function testTheCommitIsShownShortWithTheFullOneInItsTitle(string $commit, string $short): void
    {
        $this->serverCopyAt($this->project, $commit);
        $job = $this->ranAt($this->launch($this->template('site.yml')), $commit);
        $this->loginAs($this->admin);

        $xpath = $this->xpathOf($this->jobPage($job));

        $code = $this->only($xpath, '//dd[@id="detail-commit"]/code[@id="job-commit"]');
        $this->assertSame($short, $code->textContent);
        $this->assertSame($commit, $code->getAttribute('title'));
        $this->assertSame(JobCommit::SERVER_SAME, self::textOf($this->only($xpath, '//*[@id="job-commit-server"]')));
    }

    public function testAServerCopyAtAnotherCommitDiffers(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::OTHER_SHA1);
        $this->loginAs($this->admin);

        $xpath = $this->xpathOf($this->jobPage($job));

        $this->assertSame('1b2e3f4', $this->only($xpath, '//code[@id="job-commit"]')->textContent);
        $server = $this->only($xpath, '//*[@id="job-commit-server"]');
        $this->assertSame(sprintf(JobCommit::SERVER_DIFFERS, 'c596442'), self::textOf($server));
        $code = $this->only($xpath, '//*[@id="job-commit-server"]/code');
        $this->assertSame('c596442', $code->textContent);
        $this->assertSame(self::SHA1, $code->getAttribute('title'), 'the server\'s full commit in its title');
    }

    /**
     * Without a checkout on the server, or one whose commit cannot be read,
     * there is nothing to compare: the commit stands alone.
     */
    public function testWithoutACommitOfTheServersCopyNothingIsCompared(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->loginAs($this->admin);
        $checkout = $this->workspace . '/' . $this->project->id;
        $this->put($checkout, '.git/HEAD', "ref: refs/heads/unborn\n");

        $unreadable = $this->xpathOf($this->jobPage($job));

        $this->assertSame('c596442', $this->only($unreadable, '//code[@id="job-commit"]')->textContent);
        $this->assertSame(0, $this->matchesOf($unreadable, '//*[@id="job-commit-server"]'));

        self::removeTree($checkout);
        $none = $this->xpathOf($this->jobPage($job));

        $this->assertSame('c596442', $this->only($none, '//code[@id="job-commit"]')->textContent);
        $this->assertSame(0, $this->matchesOf($none, '//*[@id="job-commit-server"]'));
    }

    /**
     * A job whose runner reported no commit (an older runner, a manual
     * project, a job that has not run) has no Commit row; the playbook it
     * was launched with is named all the same.
     */
    public function testAJobWithoutACommitHasNoCommitRow(): void
    {
        $job = $this->launch($this->template('site.yml'));
        $this->loginAs($this->admin);

        $xpath = $this->xpathOf($this->jobPage($job));

        $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="detail-commit"]'));
        $this->assertSame(0, $this->matchesOf($xpath, '//dt[normalize-space()="Commit"]'));
        $this->assertSame('site.yml ' . JobCommit::VIEW_PLAYBOOK, self::textOf($this->only($xpath, '//dd[@id="detail-playbook"]')));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function readerRoleProvider(): array
    {
        return [
            'admin' => ['admin'],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('readerRoleProvider')]
    public function testUsersWhoMayReadProjectFilesGetTheLinkToThePlaybook(string $role): void
    {
        $job = $this->ranAt($this->launch($this->template('playbooks/deploy.yml')), self::SHA1);
        $this->loginAs($this->createUserWithRole('job-commit-' . $role, $role));

        $xpath = $this->xpathOf($this->jobPage($job));

        $cell = $this->only($xpath, '//dd[@id="detail-playbook"]');
        $this->assertSame('playbooks/deploy.yml', $this->only($xpath, '//dd[@id="detail-playbook"]/code')->textContent);
        $link = $this->only($xpath, '//dd[@id="detail-playbook"]/a[@id="job-playbook-link"]');
        $this->assertSame(JobCommit::VIEW_PLAYBOOK, $link->textContent);
        $this->assertSame('/project-file/view?id=' . $this->project->id . '&path=playbooks%2Fdeploy.yml', $link->getAttribute('href'));
        $this->assertSame(1, $cell->getElementsByTagName('a')->length);
        $this->assertSame(JobCommit::SERVER_SAME, self::textOf($this->only($xpath, '//*[@id="job-commit-server"]')));
    }

    /**
     * A viewer, who may not read project files, sees the commit and the
     * comparison, but no link to the reader.
     */
    public function testAViewerSeesTheCommitWithoutTheLink(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->loginAs($this->createUserWithRole('job-commit-viewer', 'viewer'));

        $html = $this->jobPage($job);
        $xpath = $this->xpathOf($html);

        $this->assertSame('c596442', $this->only($xpath, '//code[@id="job-commit"]')->textContent);
        $this->assertSame(JobCommit::SERVER_SAME, self::textOf($this->only($xpath, '//*[@id="job-commit-server"]')));
        $this->assertSame('site.yml', self::textOf($this->only($xpath, '//dd[@id="detail-playbook"]')));
        $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="job-playbook-link"]'));
        $this->assertStringNotContainsString('/project-file/view', $html);
    }

    /**
     * The reader shows git projects only: a manual project's job links
     * nothing and compares nothing, whatever commit was stored.
     */
    public function testAManualProjectLinksAndComparesNothing(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->project->scm_type = Project::SCM_TYPE_MANUAL;
        $this->project->local_path = $this->workspace . '/' . $this->project->id;
        $this->project->save(false);
        $this->loginAs($this->admin);

        $html = $this->jobPage($job);
        $xpath = $this->xpathOf($html);

        $this->assertSame('c596442', $this->only($xpath, '//code[@id="job-commit"]')->textContent);
        $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="job-commit-server"]'));
        $this->assertSame('site.yml', self::textOf($this->only($xpath, '//dd[@id="detail-playbook"]')));
        $this->assertStringNotContainsString('/project-file/view', $html);
    }

    /**
     * The project is the one the job was launched with, as its launch
     * record names it: the job ran there. When the job template has moved
     * to another project since, which the user may see while the job's own
     * project belongs to another team, the user sees the job and its commit,
     * but neither the server's copy of that project nor a link into it.
     */
    public function testAProjectTheUserMayNotSeeIsNeitherComparedNorLinked(): void
    {
        $template = $this->template('site.yml');
        $job = $this->ranAt($this->launch($template), self::SHA1);
        $team = $this->createTeam((int)$this->admin->id);
        $this->createTeamProject((int)$team->id, (int)$this->project->id);
        $moved = $this->gitProject();
        $this->serverCopyAt($moved, self::SHA1);
        $template->project_id = $moved->id;
        $template->save(false);
        $this->loginAs($this->createUserWithRole('job-commit-outsider', 'operator'));

        $html = $this->jobPage($job);
        $xpath = $this->xpathOf($html);

        $this->assertSame('c596442', $this->only($xpath, '//code[@id="job-commit"]')->textContent);
        $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="job-commit-server"]'));
        $this->assertSame('site.yml', self::textOf($this->only($xpath, '//dd[@id="detail-playbook"]')));
        $this->assertStringNotContainsString('/project-file/view', $html);

        $this->loginAs($this->admin);
        $link = $this->only($this->xpathOf($this->jobPage($job)), '//a[@id="job-playbook-link"]');
        $this->assertSame('/project-file/view?id=' . $this->project->id . '&path=site.yml', $link->getAttribute('href'), 'the project the job ran in, not the template\'s new one');
    }

    /**
     * A job without a launch record (the placeholder of an approval step,
     * a job created outside the launch) names no playbook.
     */
    public function testAJobWithoutALaunchRecordNamesNoPlaybook(): void
    {
        $job = $this->createJob((int)$this->template('site.yml')->id, (int)$this->admin->id, Job::STATUS_SUCCEEDED);
        $this->assertNull($job->runner_payload);
        $this->loginAs($this->admin);

        $xpath = $this->xpathOf($this->jobPage($job));

        $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="detail-playbook"]'));
        $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="detail-commit"]'));
    }

    /**
     * A launch record that names a project which no longer exists, or an ID
     * of another shape: the playbook and the commit stand alone. (The commit
     * was stored while the job's git project existed: JobRevision stores
     * none for a job whose launch names no git project.)
     */
    public function testAProjectThatIsGoneIsNeitherComparedNorLinked(): void
    {
        $this->loginAs($this->admin);
        foreach (['a project that is gone' => 987654321, 'no ID' => 'x', 'a list' => [1]] as $case => $projectId) {
            $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
            $job->runner_payload = (string)json_encode(['project_id' => $projectId, 'playbook' => 'site.yml']);
            $job->save(false);

            $html = $this->jobPage($job);
            $xpath = $this->xpathOf($html);

            $this->assertSame('c596442', $this->only($xpath, '//code[@id="job-commit"]')->textContent, $case);
            $this->assertSame(0, $this->matchesOf($xpath, '//*[@id="job-commit-server"]'), $case);
            $this->assertSame('site.yml', self::textOf($this->only($xpath, '//dd[@id="detail-playbook"]')), $case);
            $this->assertStringNotContainsString('/project-file/view', $html, $case);
        }
    }

    /**
     * Nobody signed in may view a project: JobCommit names none, and reads
     * no server copy. (The job page itself is for signed-in users only.)
     */
    public function testNobodySignedInIsNamedNoProject(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);

        $commit = JobCommit::ofJob($job, null);

        $this->assertSame([self::SHA1, 'site.yml', null, null], [$commit->revision, $commit->playbook, $commit->project, $commit->serverCommit]);
    }

    public function testAPlaybookWithMarkupIsTextAndItsLinkIsEncoded(): void
    {
        $playbook = '<img src=x onerror=alert(1)>&"x".yml';
        $job = $this->ranAt($this->launch($this->template($playbook)), self::SHA1);
        $this->loginAs($this->admin);

        $html = $this->jobPage($job);

        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('<code>' . Html::encode($playbook) . '</code>', $html);
        $this->assertStringContainsString(
            'href="/project-file/view?id=' . $this->project->id . '&amp;path=%3Cimg+src%3Dx+onerror%3Dalert%281%29%3E%26%22x%22.yml"',
            $html
        );
        $this->assertSame($playbook . ' ' . JobCommit::VIEW_PLAYBOOK, self::textOf($this->only($this->xpathOf($html), '//dd[@id="detail-playbook"]')));
    }

    /**
     * The controller hands the view what JobCommit read for the signed-in
     * user.
     */
    public function testTheControllerHandsTheViewTheJobsCommit(): void
    {
        $job = $this->ranAt($this->launch($this->template('site.yml')), self::SHA1);
        $this->loginAs($this->admin);
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $ctrl = new class ('job', $app) extends JobController {
            /** @var array<string, mixed> */
            public array $capturedParams = [];

            public function render($view, $params = []): string
            {
                /** @var array<string, mixed> $params */
                $this->capturedParams = $params;

                return '';
            }
        };

        $ctrl->actionView((int)$job->id);

        $commit = $ctrl->capturedParams['commit'] ?? null;
        $this->assertInstanceOf(JobCommit::class, $commit);
        $this->assertSame([self::SHA1, self::SHA1, 'site.yml', (int)$this->project->id, true], [
            $commit->revision,
            $commit->serverCommit,
            $commit->playbook,
            (int)$commit->project?->id,
            $commit->sameAsServer(),
        ]);
    }

    // -- Helpers ------------------------------------------------------------------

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

    /** The job page as the signed-in user sees it, through the access filter (without the layout). */
    private function jobPage(Job $job): string
    {
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $ctrl = new JobController('job', $app);
        $ctrl->layout = false;
        $page = $this->withRealViews($ctrl, '/job/view?id=' . $job->id, static fn (): mixed => $ctrl->runAction('view', ['id' => (string)$job->id]));
        $this->assertIsString($page);

        return $page;
    }

    private function xpathOf(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    /** The one element $query finds. */
    private function only(\DOMXPath $xpath, string $query): \DOMElement
    {
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        $this->assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }

    private function matchesOf(\DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    /** The text of $node as a reader sees it: whitespace runs as one space. */
    private static function textOf(\DOMNode $node): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', (string)$node->textContent));
    }
}
