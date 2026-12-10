<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\E2eProjectFilesSeeder;
use app\commands\E2eTeardownHelper;
use app\components\JobCommit;
use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFileDisplay;
use app\components\ProjectFilesListing;
use app\components\VaultValueMasker;
use app\components\vault\GitHeadReader;
use app\models\Job;
use app\models\JobTemplate;
use app\models\Project;
use app\models\Team;
use app\models\TeamMember;
use app\models\TeamProject;
use app\models\User;
use app\services\ProjectFileReader;
use app\services\ProjectService;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\unit\RunsUnprivileged;
use yii\helpers\FileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * The fixtures of the project file reader's E2E specs
 * (tests/e2e/tests/projects/file-reader.spec.ts and the rbac, jobs and team
 * scoping specs): git projects whose checkouts the reader reads, a job that
 * ran their commit, a manual project in another project's checkout and an
 * operator in no team.
 *
 * The workspace of the checkouts is a scratch directory of the test (the
 * test configuration's projectService would write into the real runtime
 * directory), and so is the runtime directory for teardownAll(). The test
 * database holds no "e2e-" rows outside a test, and the rollback removes
 * them.
 */
#[RequiresPhpExtension('posix')]
class E2eProjectFilesSeederTest extends DbTestCase
{
    use RestoresComponents;
    use RunsUnprivileged;

    private string $scratch;

    private string $workspace;

    /** @var list<string> */
    private array $log = [];

    private int $userId;

    private ?string $runtimeAlias = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = sys_get_temp_dir() . '/ansilume-e2e-files-' . bin2hex(random_bytes(6));
        $this->workspace = $this->scratch . '/projects';
        $this->swapComponent('projectService', ['class' => ProjectService::class, 'workspacePath' => $this->workspace]);
        $this->swapComponent('projectCheckout', ['class' => ProjectCheckout::class]);
        $this->userId = (int)$this->createUser('files')->id;
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        if ($this->runtimeAlias !== null) {
            \Yii::setAlias('@runtime', $this->runtimeAlias);
        }
        FileHelper::removeDirectory($this->scratch);
        parent::tearDown();
    }

    public function testSeedProjectsRestoresTheThreeProjectsAndWritesNothing(): void
    {
        $this->seeder()->seedProjects($this->userId);

        $project = $this->project(E2eProjectFilesSeeder::PROJECT);
        $teamProject = $this->project(E2eProjectFilesSeeder::TEAM_PROJECT);
        $refused = $this->project(E2eProjectFilesSeeder::REFUSED_PROJECT);
        foreach ([$project, $teamProject] as $git) {
            $this->assertSame(Project::SCM_TYPE_GIT, $git->scm_type);
            $this->assertSame(E2eProjectFilesSeeder::SCM_URL, $git->scm_url);
            $this->assertSame(E2eProjectFilesSeeder::BRANCH, $git->scm_branch);
            $this->assertSame(Project::STATUS_SYNCED, $git->status);
            $this->assertNotNull($git->last_synced_at);
            $this->assertSame($this->workspace . '/' . $git->id, $git->local_path, 'as its sync sets it');
        }
        $this->assertSame(Project::SCM_TYPE_MANUAL, $refused->scm_type);
        $this->assertSame($this->workspace . '/' . $project->id, $refused->local_path, 'the checkout of another project');
        $this->assertFalse(TeamProject::find()->where(['project_id' => [$project->id, $teamProject->id, $refused->id]])->exists());
        $this->assertDirectoryDoesNotExist($this->workspace, 'nothing on disk yet');
        $this->assertSame([
            sprintf(E2eProjectFilesSeeder::PROJECTS_RESTORED, $project->id, $teamProject->id, $refused->id),
        ], $this->log);
    }

    public function testSeedWritesTheCheckoutsGivesTheTeamProjectToTeamAlphaAndRestoresTheTemplateTheJobAndTheOutsider(): void
    {
        [$team, $inventoryId, $runnerGroupId] = $this->seedAll();

        $project = $this->project(E2eProjectFilesSeeder::PROJECT);
        $checkout = $this->workspace . '/' . $project->id;
        foreach (E2eProjectFilesSeeder::files() as $relative => $content) {
            $this->assertSame($content, file_get_contents($checkout . '/' . $relative), $relative);
            $this->assertSame(0o644, fileperms($checkout . '/' . $relative) & 0o777, $relative);
        }
        $owner = posix_geteuid() === 0 ? fileowner((string)\Yii::getAlias('@runtime')) : posix_geteuid();
        $this->assertSame($owner, fileowner($checkout . '/site.yml'), 'the owner of the runtime directory');
        $this->assertSame($owner, fileowner($this->workspace));
        $this->assertSame($owner, $this->linkOwner($checkout . '/' . E2eProjectFilesSeeder::LINK_OUT));
        $this->assertSame(0, fileowner('/etc/passwd'), 'the link itself, never what it points at');
        $this->assertSame('/etc/passwd', readlink($checkout . '/' . E2eProjectFilesSeeder::LINK_OUT));
        $this->assertSame('site.yml', readlink($checkout . '/' . E2eProjectFilesSeeder::LINK_IN));
        $this->assertSame(E2eProjectFilesSeeder::COMMIT, GitHeadReader::sha($checkout));
        $this->assertSame(E2eProjectFilesSeeder::BIG_BYTES, filesize($checkout . '/big.txt'));
        $this->assertGreaterThan(ProjectFile::MAX_BYTES, E2eProjectFilesSeeder::BIG_BYTES);
        $minified = (string)file_get_contents($checkout . '/minified.json');
        $this->assertSame(E2eProjectFilesSeeder::MINIFIED_BYTES, strlen($minified));
        $this->assertStringNotContainsString("\n", $minified);
        $this->assertIsArray(json_decode($minified, true));

        $teamProject = $this->project(E2eProjectFilesSeeder::TEAM_PROJECT);
        $teamCheckout = $this->workspace . '/' . $teamProject->id;
        $this->assertSame(['.git', 'site.yml'], array_values(array_diff((array)scandir($teamCheckout), ['.', '..'])));
        $this->assertSame(E2eProjectFilesSeeder::COMMIT, GitHeadReader::sha($teamCheckout));
        $this->assertSame([[(int)$team->id, TeamProject::ROLE_OPERATOR]], $this->teamsOf($teamProject));
        $this->assertSame([], $this->teamsOf($project), 'every role sees the project');

        $template = JobTemplate::findOne(['name' => E2eProjectFilesSeeder::TEMPLATE]);
        $this->assertInstanceOf(JobTemplate::class, $template);
        $this->assertSame([(int)$project->id, $inventoryId, $runnerGroupId, 'site.yml'], [
            (int)$template->project_id,
            (int)$template->inventory_id,
            (int)$template->runner_group_id,
            $template->playbook,
        ]);
        $job = $this->onlyJobOf($template);
        $this->assertSame(Job::STATUS_SUCCEEDED, $job->status);
        $this->assertSame(E2eProjectFilesSeeder::COMMIT, $job->scm_revision);
        $this->assertSame(E2eProjectFilesSeeder::JOB_COMMAND, $job->execution_command);
        $commit = JobCommit::ofJob($job, $this->userId);
        $this->assertSame('site.yml', $commit->playbook);
        $this->assertSame((int)$project->id, (int)$commit->project?->id);
        $this->assertTrue($commit->sameAsServer(), 'the server has the commit the job ran');

        $this->assertOutsider();
        $this->assertSame(sprintf(E2eProjectFilesSeeder::RESTORED, $checkout, $job->id), end($this->log));
    }

    /**
     * What the specs expect of the reader page and the project page, read
     * as the web server's user would: each file shown, masked or refused
     * with its reason.
     */
    public function testTheReaderAnswersEachFileAsTheSpecsExpect(): void
    {
        $this->seedAll();
        $project = $this->project(E2eProjectFilesSeeder::PROJECT);
        /** @var ProjectFileReader $reader */
        $reader = \Yii::$app->get('projectFileReader');

        $paths = [
            'site.yml', 'roles/web/tasks/main.yml', 'templates/app.conf.j2', 'group_vars/all.yml', 'secrets.yml',
            'vault_pass.txt', '.hidden.yml', 'link-out', 'link-in', 'logo.png', 'big.txt', 'minified.json',
            E2eProjectFilesSeeder::MARKUP_NAME,
        ];

        /** @var array<string, ProjectFile> $files */
        $files = self::unprivileged(static function () use ($reader, $project, $paths): array {
            $files = [];
            foreach ($paths as $path) {
                $files[$path] = $reader->read($project, $path);
            }

            return $files;
        });

        $outcomes = array_map(static fn (ProjectFile $file): string => $file->outcome, $files);
        $this->assertSame([
            'site.yml' => ProjectFile::OUTCOME_SHOWN,
            'roles/web/tasks/main.yml' => ProjectFile::OUTCOME_SHOWN,
            'templates/app.conf.j2' => ProjectFile::OUTCOME_SHOWN,
            'group_vars/all.yml' => ProjectFile::OUTCOME_SHOWN,
            'secrets.yml' => ProjectFile::OUTCOME_VAULT_FILE,
            'vault_pass.txt' => ProjectFile::OUTCOME_PASSWORD_SOURCE,
            '.hidden.yml' => ProjectFile::OUTCOME_HIDDEN_PATH,
            'link-out' => ProjectFile::OUTCOME_OUTSIDE,
            'link-in' => ProjectFile::OUTCOME_SHOWN,
            'logo.png' => ProjectFile::OUTCOME_BINARY,
            'big.txt' => ProjectFile::OUTCOME_TOO_LARGE,
            'minified.json' => ProjectFile::OUTCOME_SHOWN,
            E2eProjectFilesSeeder::MARKUP_NAME => ProjectFile::OUTCOME_SHOWN,
        ], $outcomes);
        foreach ($files as $path => $file) {
            $this->assertSame(E2eProjectFilesSeeder::COMMIT, $file->commit, $path);
        }
        $vars = $files['group_vars/all.yml'];
        $this->assertSame(1, $vars->maskedValues);
        $this->assertStringContainsString("db_password: !vault |\n  " . VaultValueMasker::MARKER, (string)$vars->content);
        $this->assertStringContainsString('e2e_plain_value: ' . E2eProjectFilesSeeder::PLAIN_MARKER, (string)$vars->content);
        $this->assertStringNotContainsString('$ANSIBLE_VAULT', (string)$vars->content);
        $this->assertSame(E2eProjectFilesSeeder::files()['site.yml'], $files['link-in']->content);
        $this->assertSame('jinja2', $files['templates/app.conf.j2']->language);
        $this->assertSame(sprintf(ProjectFile::FILE_TOO_LARGE, E2eProjectFilesSeeder::BIG_BYTES, ProjectFile::MAX_BYTES), $files['big.txt']->reason);
        $minified = (string)$files['minified.json']->content;
        $this->assertFalse(ProjectFileDisplay::highlights($files['minified.json']->language, strlen($minified), 1));
        $this->assertTrue(ProjectFileDisplay::highlights('yaml', strlen((string)$files['site.yml']->content), 6));

        $listing = ProjectFilesListing::of($project, $this->checkout());
        $this->assertSame([E2eProjectFilesSeeder::MARKUP_NAME, 'site.yml'], $listing->playbooks);
        $refused = $this->project(E2eProjectFilesSeeder::REFUSED_PROJECT);
        $this->assertNull($this->checkout()->root($refused));
        $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout()->refusalOf($refused));
    }

    /**
     * A second seed keeps the rows and their IDs, writes the checkouts anew
     * and replaces the job, also when a spec or a test left another one.
     */
    public function testSeedingAgainKeepsTheRowsAndWritesTheCheckoutsAnew(): void
    {
        $this->seedAll();
        $project = $this->project(E2eProjectFilesSeeder::PROJECT);
        $checkout = $this->workspace . '/' . $project->id;
        file_put_contents($checkout . '/extra.yml', "- hosts: all\n");
        unlink($checkout . '/site.yml');
        $template = JobTemplate::findOne(['name' => E2eProjectFilesSeeder::TEMPLATE]);
        $this->assertInstanceOf(JobTemplate::class, $template);
        $this->createJob((int)$template->id, $this->userId);

        $this->seedAll();

        foreach ([E2eProjectFilesSeeder::PROJECT, E2eProjectFilesSeeder::TEAM_PROJECT, E2eProjectFilesSeeder::REFUSED_PROJECT] as $name) {
            $this->assertSame(1, (int)Project::find()->where(['name' => $name])->count(), $name);
        }
        $this->assertSame((int)$project->id, (int)$this->project(E2eProjectFilesSeeder::PROJECT)->id);
        $this->assertFileDoesNotExist($checkout . '/extra.yml');
        $this->assertFileExists($checkout . '/site.yml');
        $this->onlyJobOf($template);
        $this->assertCount(1, TeamProject::find()->where(['project_id' => $this->project(E2eProjectFilesSeeder::TEAM_PROJECT)->id])->all());
        $this->assertSame(1, (int)User::find()->where(['username' => E2eProjectFilesSeeder::OUTSIDER])->count());
        $this->assertOutsider();
    }

    public function testSeedSkipsWithoutItsProjectsOrTheTeam(): void
    {
        $this->seeder()->seed($this->userId, 1, 1);

        $this->assertSame([sprintf(
            E2eProjectFilesSeeder::SKIPPED,
            E2eProjectFilesSeeder::PROJECT . ', ' . E2eProjectFilesSeeder::TEAM_PROJECT . ', ' . E2eProjectFilesSeeder::TEAM
        )], $this->log);

        $this->log = [];
        $this->seeder()->seedProjects($this->userId);
        $this->seeder()->seed($this->userId, 1, 1);

        $this->assertSame(sprintf(E2eProjectFilesSeeder::SKIPPED, E2eProjectFilesSeeder::TEAM), end($this->log));
        $this->assertDirectoryDoesNotExist($this->workspace, 'nothing written');
        $this->assertNull(JobTemplate::findOne(['name' => E2eProjectFilesSeeder::TEMPLATE]));
        $this->assertNull(User::findOne(['username' => E2eProjectFilesSeeder::OUTSIDER]));
    }

    /**
     * teardown() removes both checkouts, the symlink out of the checkout as
     * a link: what it points at stays. A second teardown, or one after the
     * projects are gone, finds nothing to remove.
     */
    public function testTeardownRemovesBothCheckoutsWithoutFollowingASymlink(): void
    {
        $this->seedAll();
        $checkouts = $this->checkouts();
        $this->log = [];

        $this->seeder()->teardown();
        $this->seeder()->teardown();

        foreach ($checkouts as $checkout) {
            $this->assertDirectoryDoesNotExist($checkout);
        }
        $this->assertFileExists('/etc/passwd');
        $this->assertDirectoryExists($this->workspace, 'the workspace stays');
        $this->assertSame(array_map(static fn (string $checkout): string => sprintf(E2eProjectFilesSeeder::DELETED, $checkout), $checkouts), $this->log);

        foreach ([E2eProjectFilesSeeder::PROJECT, E2eProjectFilesSeeder::TEAM_PROJECT] as $name) {
            Project::updateAll(['name' => 'gone-' . $name], ['name' => $name]);
        }
        $this->seeder()->teardown();
        $this->assertCount(2, $this->log, 'no projects, nothing to remove');
    }

    /**
     * A directory at a project's checkout path that is not at COMMIT, such
     * as a real checkout of a project of another database with the same
     * ID, is no fixture: teardown() keeps it and says so.
     *
     * regression (final review): teardown() stopped at the first checkout
     * it kept, so the fixture checkout of TEAM_PROJECT stayed behind under
     * an ID that the database part of the teardown then deleted; it goes on
     * with the next checkout and names every one it kept, once.
     */
    public function testTeardownKeepsACheckoutThatIsNotAtTheFixturesCommitAndRemovesTheOthers(): void
    {
        $this->seedAll();
        [$checkout, $teamCheckout] = $this->checkouts();
        file_put_contents($checkout . '/.git/refs/heads/main', str_repeat('a', 40) . "\n");
        $this->log = [];

        try {
            $this->seeder()->teardown();
            $this->fail('A checkout at another commit was removed.');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(E2eProjectFilesSeeder::NOT_A_FIXTURE, $checkout), $e->getMessage());
        }

        $this->assertFileExists($checkout . '/site.yml');
        $this->assertDirectoryDoesNotExist($teamCheckout, 'it goes on with the next checkout');
        $this->assertSame([sprintf(E2eProjectFilesSeeder::DELETED, $teamCheckout)], $this->log);
    }

    /**
     * Both checkouts no fixtures: both are kept, and the one exception
     * names both.
     */
    public function testTeardownNamesEveryCheckoutItKept(): void
    {
        $this->seedAll();
        [$checkout, $teamCheckout] = $this->checkouts();
        file_put_contents($checkout . '/.git/refs/heads/main', str_repeat('a', 40) . "\n");
        rename($teamCheckout, $this->scratch . '/elsewhere');
        symlink($this->scratch . '/elsewhere', $teamCheckout);
        $this->log = [];

        try {
            $this->seeder()->teardown();
            $this->fail('A checkout that is no fixture was removed.');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                sprintf(E2eProjectFilesSeeder::NOT_A_FIXTURE, $checkout) . ' ' . sprintf(E2eProjectFilesSeeder::NOT_A_FIXTURE, $teamCheckout),
                $e->getMessage()
            );
        }

        $this->assertFileExists($checkout . '/site.yml');
        $this->assertTrue(is_link($teamCheckout));
        $this->assertFileExists($this->scratch . '/elsewhere/site.yml');
        $this->assertSame([], $this->log, 'nothing removed');
    }

    /**
     * regression (final review): a seed removed whatever was at a
     * project's checkout path, where teardown() keeps a symlink or a
     * checkout at another commit, such as the real checkout of a project of
     * another database with the same ID. It refuses the seed with the
     * reason and removes nothing.
     *
     * @return array<string, array{0: string}>
     */
    public static function notAFixtureProvider(): array
    {
        return ['a checkout at another commit' => ['commit'], 'a symlink' => ['link'], 'a directory without .git' => ['plain']];
    }

    #[DataProvider('notAFixtureProvider')]
    public function testRegressionSeedingAgainRefusesACheckoutThatIsNoFixtureAndRemovesNothing(string $kind): void
    {
        $this->seedAll();
        [$checkout] = $this->checkouts();
        $kept = $checkout;
        if ($kind === 'commit') {
            file_put_contents($checkout . '/.git/refs/heads/main', str_repeat('a', 40) . "\n");
        } elseif ($kind === 'link') {
            rename($checkout, $this->scratch . '/elsewhere');
            symlink($this->scratch . '/elsewhere', $checkout);
            $kept = $this->scratch . '/elsewhere';
        } else {
            FileHelper::removeDirectory($checkout . '/.git');
        }
        file_put_contents($kept . '/not-a-fixture.yml', "- hosts: all\n");

        try {
            $this->seedAll();
            $this->fail('A seed removed a checkout that is no fixture.');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(E2eProjectFilesSeeder::NOT_A_FIXTURE, $checkout), $e->getMessage());
        }

        $this->assertFileExists($kept . '/not-a-fixture.yml', 'nothing removed');
        $this->assertSame($kind === 'link', is_link($checkout));
    }

    /**
     * A symlink at a project's checkout path is no checkout this seeder
     * wrote: teardown() keeps it, and what it points at.
     */
    public function testTeardownKeepsASymlinkAtTheCheckoutPath(): void
    {
        $this->seedAll();
        [$checkout] = $this->checkouts();
        rename($checkout, $this->scratch . '/elsewhere');
        symlink($this->scratch . '/elsewhere', $checkout);

        try {
            $this->seeder()->teardown();
            $this->fail('A symlink at the checkout path was removed.');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(E2eProjectFilesSeeder::NOT_A_FIXTURE, $checkout), $e->getMessage());
        }

        $this->assertTrue(is_link($checkout));
        $this->assertFileExists($this->scratch . '/elsewhere/site.yml');
    }

    /**
     * Run as another user than root, the seeder gives nothing away: the
     * workspace and the checkouts keep its owner.
     */
    public function testWithoutTheOwnerOfTheRuntimeDirectoryTheCheckoutsKeepTheSeedersOwner(): void
    {
        $this->seedAll(new class (function (string $line): void {
            $this->log[] = $line;
        }) extends E2eProjectFilesSeeder {
            protected function runtimeOwner(): ?array
            {
                return null;
            }
        });
        [$checkout] = $this->checkouts();

        $this->assertSame(posix_geteuid(), fileowner($this->workspace));
        $this->assertSame(posix_geteuid(), fileowner($checkout . '/site.yml'));
        $this->assertSame(posix_geteuid(), $this->linkOwner($checkout . '/' . E2eProjectFilesSeeder::LINK_OUT));
    }

    /**
     * teardownAll() removes the checkouts first, while the projects whose
     * IDs name them still exist: the database part deletes those.
     */
    public function testTeardownAllRemovesTheCheckoutsBeforeTheDatabasePart(): void
    {
        $this->seedAll();
        $checkouts = $this->checkouts();
        $prefix = 'e2ef' . bin2hex(random_bytes(4)) . '-';
        $user = $this->createUser('prefixed');
        $user->username = $prefix . 'user';
        $user->save(false);
        $this->runtimeAlias = (string)\Yii::getAlias('@runtime');
        \Yii::setAlias('@runtime', $this->scratch . '/runtime');
        $this->log = [];

        $problems = (new E2eTeardownHelper($prefix, function (string $line): void {
            $this->log[] = $line;
        }))->teardownAll();

        $this->assertSame([], $problems);
        foreach ($checkouts as $checkout) {
            $this->assertDirectoryDoesNotExist($checkout);
        }
        $this->assertSame([
            sprintf(E2eProjectFilesSeeder::DELETED, $checkouts[0]),
            sprintf(E2eProjectFilesSeeder::DELETED, $checkouts[1]),
            "  Deleted user '{$user->username}'.\n",
        ], array_slice($this->log, 0, 3));
    }

    /**
     * The team, inventory and runner group seed() takes, then both steps of
     * the seed, by $seeder or the seeder of this test.
     *
     * @return array{0: Team, 1: int, 2: int}
     */
    private function seedAll(?E2eProjectFilesSeeder $seeder = null): array
    {
        $team = Team::findOne(['name' => E2eProjectFilesSeeder::TEAM]) ?? $this->createTeam($this->userId);
        $team->name = E2eProjectFilesSeeder::TEAM;
        $team->save(false);
        $inventoryId = (int)$this->createInventory($this->userId)->id;
        $runnerGroupId = (int)$this->createRunnerGroup($this->userId)->id;
        $seeder ??= $this->seeder();
        $seeder->seedProjects($this->userId);
        $seeder->seed($this->userId, $inventoryId, $runnerGroupId);

        return [0 => $team, 1 => $inventoryId, 2 => $runnerGroupId];
    }

    private function seeder(): E2eProjectFilesSeeder
    {
        return new E2eProjectFilesSeeder(function (string $line): void {
            $this->log[] = $line;
        });
    }

    private function project(string $name): Project
    {
        $project = Project::findOne(['name' => $name]);
        $this->assertInstanceOf(Project::class, $project, $name);

        return $project;
    }

    /**
     * The checkouts of PROJECT and TEAM_PROJECT.
     *
     * @return array{0: string, 1: string}
     */
    private function checkouts(): array
    {
        return [
            0 => $this->workspace . '/' . $this->project(E2eProjectFilesSeeder::PROJECT)->id,
            1 => $this->workspace . '/' . $this->project(E2eProjectFilesSeeder::TEAM_PROJECT)->id,
        ];
    }

    /**
     * @return list<array{0: int, 1: string}> the teams of $project with their role
     */
    private function teamsOf(Project $project): array
    {
        return array_map(
            static fn (TeamProject $access): array => [(int)$access->team_id, (string)$access->role],
            TeamProject::find()->where(['project_id' => $project->id])->all()
        );
    }

    private function onlyJobOf(JobTemplate $template): Job
    {
        $jobs = Job::find()->where(['job_template_id' => $template->id])->all();
        $this->assertCount(1, $jobs);

        return $jobs[0];
    }

    private function assertOutsider(): void
    {
        $outsider = User::findOne(['username' => E2eProjectFilesSeeder::OUTSIDER]);
        $this->assertInstanceOf(User::class, $outsider);
        $this->assertSame(User::STATUS_ACTIVE, (int)$outsider->status);
        $this->assertFalse((bool)$outsider->is_superadmin);
        $this->assertTrue($outsider->validatePassword(E2eProjectFilesSeeder::OUTSIDER_PASSWORD));
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);
        $this->assertSame(['operator'], array_keys($auth->getAssignments((int)$outsider->id)));
        $this->assertTrue($auth->checkAccess((int)$outsider->id, 'project.read-files'));
        $this->assertFalse(TeamMember::find()->where(['user_id' => $outsider->id])->exists(), 'in no team');
    }

    /** The owner of the symlink at $path itself. */
    private function linkOwner(string $path): int
    {
        $stat = lstat($path);
        $this->assertIsArray($stat, $path);

        return $stat['uid'];
    }

    private function checkout(): ProjectCheckout
    {
        /** @var ProjectCheckout $checkout */
        $checkout = \Yii::$app->get('projectCheckout');

        return $checkout;
    }
}
