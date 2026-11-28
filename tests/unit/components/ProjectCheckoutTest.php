<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\ProjectCheckout;
use app\models\Project;
use app\services\ProjectService;
use app\tests\integration\RestoresComponents;
use app\tests\unit\components\vault\TemporaryTree;
use PHPUnit\Framework\TestCase;

/**
 * ProjectCheckout: where the files of a project are, for every reader of
 * them (the project page, Parse Inventory, lint, the vault scan), and where
 * a runner runs its jobs: the checkout of a git project, the directory of a
 * manual one; never a directory inside the checkout of another project, nor
 * the workspace or a directory above it, which holds every checkout.
 */
class ProjectCheckoutTest extends TestCase
{
    use RestoresComponents;
    use TemporaryTree;

    /** The alias the tests define for a manual project's directory. */
    private const ALIAS = '@projectCheckoutTest';

    /** The directory that holds the tests' checkouts, <workspace>/<project ID>. */
    private string $workspace;

    private ProjectCheckout $checkout;

    /** The working directory before a test changed it. */
    private string $workingDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workingDirectory = (string)getcwd();
        $this->workspace = $this->newTree() . '/projects';
        mkdir($this->workspace);
        $this->checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        chdir($this->workingDirectory);
        \Yii::setAlias(self::ALIAS, null);
        $this->removeTrees();
        parent::tearDown();
    }

    public function testTheRootOfAGitProjectIsItsCheckout(): void
    {
        mkdir($this->workspace . '/7');

        $this->assertSame($this->workspace . '/7', $this->checkout->root($this->project(7, Project::SCM_TYPE_GIT)));
    }

    /**
     * Before its first sync a git project has no checkout; an unsaved one
     * has none either, and never the workspace that holds the checkouts of
     * every project.
     */
    public function testAGitProjectWithoutItsCheckoutHasNoRoot(): void
    {
        $this->assertNull($this->checkout->root($this->project(8, Project::SCM_TYPE_GIT)));
        $this->assertNull($this->checkout->root($this->project(null, Project::SCM_TYPE_GIT)));
    }

    /**
     * A git project reads its checkout whatever its stored local_path says:
     * a sync sets that to the checkout, and a stale one does not count.
     */
    public function testAGitProjectIgnoresItsStoredDirectory(): void
    {
        $elsewhere = $this->newTree();
        mkdir($this->workspace . '/9');

        $this->assertSame($this->workspace . '/9', $this->checkout->root($this->project(9, Project::SCM_TYPE_GIT, $elsewhere)));
    }

    public function testTheRootOfAManualProjectIsItsDirectory(): void
    {
        $directory = $this->newTree();

        $this->assertSame($directory, $this->checkout->root($this->project(5, Project::SCM_TYPE_MANUAL, $directory)));
        $this->assertNull($this->checkout->refusalOf($this->project(5, Project::SCM_TYPE_MANUAL, $directory)));
    }

    public function testAManualDirectoryMayBeAYiiAlias(): void
    {
        $base = $this->newTree();
        mkdir($base . '/playbooks');
        \Yii::setAlias(self::ALIAS, $base);

        $root = $this->checkout->root($this->project(5, Project::SCM_TYPE_MANUAL, self::ALIAS . '/playbooks'));

        $this->assertSame($base . '/playbooks', $root);
    }

    /**
     * Older records hold a path relative to the application's base path,
     * which git created literally (/var/www/@runtime/...); it is found there
     * whatever the working directory of the process.
     */
    public function testAManualDirectoryMayBeRelativeToTheApplicationsBasePath(): void
    {
        $relative = 'runtime/project-checkout-test-' . bin2hex(random_bytes(6));
        $absolute = \Yii::$app->basePath . '/' . $relative;
        mkdir($absolute);
        $this->trees[] = $absolute;
        chdir($this->newTree());

        $this->assertSame($absolute, $this->checkout->root($this->project(5, Project::SCM_TYPE_MANUAL, $relative)));
    }

    public function testAManualProjectWithoutADirectoryHasNoRoot(): void
    {
        foreach ([null, '', $this->newTree() . '/missing', self::ALIAS . '/undefined'] as $stored) {
            $project = $this->project(5, Project::SCM_TYPE_MANUAL, $stored);
            $this->assertNull($this->checkout->root($project), var_export($stored, true));
            $this->assertNull($this->checkout->refusalOf($project), var_export($stored, true));
        }
    }

    /**
     * regression (the manual-project directory gap): a manual project whose
     * directory is the checkout of another project, or a directory in it,
     * read that project's files.
     */
    public function testRegressionAManualDirectoryInsideTheCheckoutOfAnotherProjectIsRefused(): void
    {
        mkdir($this->workspace . '/3/roles', 0o755, true);

        foreach ([$this->workspace . '/3', $this->workspace . '/3/roles', $this->workspace . '/3/roles/../roles'] as $stored) {
            $project = $this->project(5, Project::SCM_TYPE_MANUAL, $stored);
            $this->assertNull($this->checkout->root($project), $stored);
            $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout->refusalOf($project), $stored);
        }
    }

    public function testAManualDirectoryInsideItsOwnCheckoutIsKept(): void
    {
        mkdir($this->workspace . '/3/roles', 0o755, true);
        $project = $this->project(3, Project::SCM_TYPE_MANUAL, $this->workspace . '/3/roles');

        $this->assertSame($this->workspace . '/3/roles', $this->checkout->root($project));
        $this->assertNull($this->checkout->refusalOf($project));
    }

    /**
     * regression: the rule reads where a directory really is, so a symlink
     * that leads into another checkout, or an alias that names one, does
     * not get past it.
     */
    public function testRegressionALinkOrAnAliasIntoAnotherCheckoutIsRefused(): void
    {
        mkdir($this->workspace . '/3/roles', 0o755, true);
        $link = $this->newTree() . '/link';
        symlink($this->workspace . '/3', $link);
        \Yii::setAlias(self::ALIAS, $this->workspace);

        foreach ([$link, $link . '/roles', self::ALIAS . '/3/roles'] as $stored) {
            $this->assertNull($this->checkout->root($this->project(5, Project::SCM_TYPE_MANUAL, $stored)), $stored);
        }
    }

    /**
     * Also a symlinked workspace: the checkouts are found where they really
     * are.
     */
    public function testAWorkspaceReachedThroughALinkStillHoldsTheCheckouts(): void
    {
        mkdir($this->workspace . '/3');
        $linkedWorkspace = $this->newTree() . '/linked-projects';
        symlink($this->workspace, $linkedWorkspace);
        $checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $linkedWorkspace])]);

        $this->assertTrue($checkout->isInsideAnotherCheckout(5, $this->workspace . '/3'));
    }

    /**
     * A new project has no checkout of its own: every checkout is another
     * project's.
     */
    public function testForANewProjectEveryCheckoutIsAnotherProjects(): void
    {
        mkdir($this->workspace . '/3/roles', 0o755, true);

        $this->assertTrue($this->checkout->isInsideAnotherCheckout(null, $this->workspace . '/3'));
        $this->assertTrue($this->checkout->isInsideAnotherCheckout(null, $this->workspace . '/3/roles'));
        $this->assertTrue($this->checkout->isInsideAnotherCheckout(4, $this->workspace . '/3/roles'));
        $this->assertFalse($this->checkout->isInsideAnotherCheckout(3, $this->workspace . '/3/roles'));
        $this->assertFalse($this->checkout->isInsideAnotherCheckout(null, $this->newTree()));
    }

    /**
     * regression (final review: a non-numeric directory under the workspace
     * got a false OTHER_CHECKOUT): a checkout is always <workspace>/<ID>, a
     * number, so a directory under the workspace whose first name is no
     * number is nobody's checkout and is allowed, for a new project and for
     * any other; one whose first name is all digits but not the project's
     * ID as text (07 for project 7) is another project's.
     */
    public function testRegressionANonNumericDirectoryUnderTheWorkspaceIsNoCheckout(): void
    {
        mkdir($this->workspace . '/shared', 0o755, true);
        mkdir($this->workspace . '/playbooks/x', 0o755, true);

        foreach ([$this->workspace . '/shared', $this->workspace . '/playbooks/x', $this->workspace . '/7-old', $this->workspace . '/x7'] as $stored) {
            foreach ([null, 7] as $projectId) {
                $this->assertNull($this->checkout->refusal($projectId, $stored), $stored . ' for ' . var_export($projectId, true));
                $this->assertFalse($this->checkout->isInsideAnotherCheckout($projectId, $stored), $stored . ' for ' . var_export($projectId, true));
            }
        }
        $this->assertSame($this->workspace . '/shared', $this->checkout->root($this->project(7, Project::SCM_TYPE_MANUAL, $this->workspace . '/shared')));
        $this->assertSame($this->workspace . '/playbooks/x', $this->checkout->root($this->project(7, Project::SCM_TYPE_MANUAL, $this->workspace . '/playbooks/x')));

        foreach ([7, null] as $projectId) {
            $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout->refusal($projectId, $this->workspace . '/07'), 'not the ID\'s text: ' . var_export($projectId, true));
        }
        $this->assertNull($this->checkout->refusal(7, $this->workspace . '/7/roles'), 'its own checkout');
        $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout->refusal(7, $this->workspace . "/3\0x"), 'a name ends at a NUL byte, as for the system');
        $this->assertSame(ProjectCheckout::HOLDS_CHECKOUTS, $this->checkout->refusal(7, $this->workspace . "\0/shared"), 'a name ends at a NUL byte, as for the system');
    }

    /**
     * regression (final review): a non-numeric name under the workspace that
     * is a symlink into the checkout of another project is still refused,
     * where it really is.
     */
    public function testRegressionANonNumericLinkUnderTheWorkspaceIntoAnotherCheckoutIsRefused(): void
    {
        mkdir($this->workspace . '/5/roles', 0o755, true);
        symlink($this->workspace . '/5', $this->workspace . '/shared');

        foreach ([null, 7] as $projectId) {
            foreach ([$this->workspace . '/shared', $this->workspace . '/shared/roles'] as $stored) {
                $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout->refusal($projectId, $stored), $stored);
            }
        }
        $this->assertNull($this->checkout->root($this->project(7, Project::SCM_TYPE_MANUAL, $this->workspace . '/shared')));
        $this->assertNull($this->checkout->refusal(5, $this->workspace . '/shared'), 'it leads into its own checkout');
    }

    /**
     * A directory beside the workspace whose name starts with the
     * workspace's (projects-old next to projects) is no checkout.
     */
    public function testADirectoryBesideTheWorkspaceIsNoCheckout(): void
    {
        $beside = $this->workspace . '-old/3';
        mkdir($beside, 0o755, true);
        $this->trees[] = $this->workspace . '-old';

        $this->assertFalse($this->checkout->isInsideAnotherCheckout(5, $beside));
        $this->assertSame($beside, $this->checkout->root($this->project(5, Project::SCM_TYPE_MANUAL, $beside)));
    }

    /**
     * Before the first sync of any project the workspace does not exist:
     * a directory beside it lies in no checkout, and one above it holds
     * the checkouts all the same, which the workspace will be made in.
     */
    public function testWithoutAWorkspaceADirectoryAboveItStillHoldsTheCheckouts(): void
    {
        $directory = $this->newTree();
        mkdir($directory . '/playbooks');
        $checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $directory . '/no-projects'])]);

        $this->assertNull($checkout->refusal(null, $directory . '/playbooks'));
        $this->assertFalse($checkout->isInsideAnotherCheckout(null, $directory));
        $this->assertSame(ProjectCheckout::HOLDS_CHECKOUTS, $checkout->refusal(null, $directory));
    }

    /**
     * regression (a runner's checkouts): a runner has a filesystem of its
     * own, where a checkout of another project may be that the server does
     * not have, so a directory that does not exist on the server is refused
     * by its name, "." and ".." resolved. A NUL byte in it is refused too,
     * and never reaches the filesystem.
     */
    public function testRegressionADirectoryThatDoesNotExistIsRefusedByItsName(): void
    {
        $other = $this->workspace . '/3';
        $this->assertDirectoryDoesNotExist($other);

        foreach ([$other, $other . '/roles', $this->newTree() . '/../../' . $other, "{$other}\0"] as $stored) {
            $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout->refusal(5, $stored), $stored);
            $this->assertTrue($this->checkout->isInsideAnotherCheckout(5, $stored), $stored);
            $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $this->checkout->refusalOf($this->project(5, Project::SCM_TYPE_MANUAL, $stored)), $stored);
        }
        $this->assertNull($this->checkout->refusal(3, $other . '/roles'), 'its own checkout');
        $this->assertNull($this->checkout->refusal(5, $this->workspace . '/3/../../elsewhere'), 'a name that leads out of the workspace');
    }

    /**
     * regression (finding 1 of the review of the manual-directory rule):
     * the workspace itself, or a directory above it, holds the checkout of
     * every project; its tree, Parse Inventory (source_path
     * projects/<n>/hosts.yml), lint and the vault scan read them all. So it
     * is refused as it is named, through an alias or a symlink, and where
     * it really is.
     */
    public function testRegressionTheWorkspaceOrADirectoryAboveItIsRefused(): void
    {
        mkdir($this->workspace . '/3/roles', 0o755, true);
        $above = dirname($this->workspace);
        $links = $this->newTree();
        symlink($this->workspace, $links . '/to-workspace');
        symlink($above, $links . '/to-above');
        \Yii::setAlias(self::ALIAS, $above);

        $refused = [$this->workspace, $this->workspace . '/', $this->workspace . '/3/..', $above, '/', self::ALIAS, self::ALIAS . '/projects', $links . '/to-workspace', $links . '/to-above'];
        foreach ($refused as $stored) {
            $project = $this->project(5, Project::SCM_TYPE_MANUAL, $stored);
            $this->assertNull($this->checkout->root($project), $stored);
            $this->assertSame(ProjectCheckout::HOLDS_CHECKOUTS, $this->checkout->refusalOf($project), $stored);
            $this->assertSame(ProjectCheckout::HOLDS_CHECKOUTS, $this->checkout->refusal(null, $stored), $stored);
            $this->assertFalse($this->checkout->isInsideAnotherCheckout(5, $stored), 'it holds the checkouts, it is in none: ' . $stored);
        }
    }

    /**
     * The workspace of the installation, @runtime/projects under the
     * application's base path: @runtime, a path relative to the base path
     * (runtime, .) and the base path itself hold it.
     */
    public function testTheDirectoriesAboveTheInstallationsWorkspaceAreRefused(): void
    {
        $base = \Yii::$app->basePath;
        $checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => '@runtime/projects'])]);
        $this->assertSame($base . '/runtime/projects', (string)\Yii::getAlias('@runtime/projects'), 'the runtime directory is under the base path');

        foreach (['@runtime', '@runtime/projects', 'runtime', 'runtime/projects', '.', $base, $base . '/runtime'] as $stored) {
            $this->assertSame(ProjectCheckout::HOLDS_CHECKOUTS, $checkout->refusal(5, $stored), $stored);
        }
        foreach (['@runtime/projects/3', 'runtime/projects/3/roles'] as $stored) {
            $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $checkout->refusal(5, $stored), $stored);
        }
        foreach (['@runtime/e2e-project', 'ansible/selftest', $base . '/ansible/selftest', '@runtime/projects-old'] as $stored) {
            $this->assertNull($checkout->refusal(5, $stored), $stored);
        }
    }

    /**
     * Where a runner runs a project's jobs: a git project's checkout, which
     * a runner clones whether or not the server has it, whatever its stored
     * local_path says (a crafted one included); a manual project's directory
     * as stored, which may exist on the runners only.
     */
    public function testTheJobDirectoryOfAGitProjectIsItsCheckoutAndOfAManualOneItsDirectory(): void
    {
        $this->assertDirectoryDoesNotExist($this->workspace . '/7');
        $this->assertSame($this->workspace . '/7', $this->checkout->jobDirectory($this->project(7, Project::SCM_TYPE_GIT)));
        $this->assertSame($this->workspace . '/7', $this->checkout->jobDirectory($this->project(7, Project::SCM_TYPE_GIT, $this->workspace . '/3')));

        foreach (['/opt/playbooks/web', '@runtime/e2e-project', '', null] as $stored) {
            $this->assertSame($stored, $this->checkout->jobDirectory($this->project(5, Project::SCM_TYPE_MANUAL, $stored)), var_export($stored, true));
        }
    }

    /**
     * A git project's directory is never refused: its files are its
     * checkout, whatever its stored local_path says.
     */
    public function testAGitProjectIsNeverRefused(): void
    {
        $this->assertNull($this->checkout->refusalOf($this->project(7, Project::SCM_TYPE_GIT, $this->workspace . '/3')));
        $this->assertNull($this->checkout->refusalOf($this->project(7, Project::SCM_TYPE_GIT, $this->workspace)));
    }

    public function testTheCommitIsTheHeadOfTheCheckout(): void
    {
        $root = $this->newTree();
        $sha = str_repeat('0123456789', 4);
        $this->put($root, '.git/HEAD', $sha . "\n");

        $this->assertSame($sha, $this->checkout->commit($root));
        $this->assertNull($this->checkout->commit($this->newTree()), 'no commit without .git');
    }

    /**
     * The component of the application reads the application's
     * projectService at each call, so it follows a service that a test or
     * a configuration replaces.
     */
    public function testWithoutAServiceOfItsOwnItReadsTheApplicationsProjectService(): void
    {
        mkdir($this->workspace . '/7');
        $this->swapComponent('projectService', new ProjectService(['workspacePath' => $this->workspace]));

        $checkout = \Yii::$app->get('projectCheckout');

        $this->assertInstanceOf(ProjectCheckout::class, $checkout);
        $this->assertSame($this->workspace . '/7', $checkout->root($this->project(7, Project::SCM_TYPE_GIT)));
    }

    private function project(?int $id, string $scmType, ?string $localPath = null): Project
    {
        $project = new Project();
        $project->setAttribute('id', $id);
        $project->scm_type = $scmType;
        $project->local_path = $localPath;

        return $project;
    }
}
