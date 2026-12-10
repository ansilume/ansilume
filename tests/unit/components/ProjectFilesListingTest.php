<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\ProjectCheckout;
use app\components\ProjectFilesListing;
use app\components\ProjectFilesNote;
use app\models\Project;
use app\services\ProjectService;
use app\tests\unit\components\vault\TemporaryTree;
use app\tests\unit\RunsUnprivileged;
use PHPUnit\Framework\TestCase;
use yii\helpers\Json;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ProjectFilesListing: what the project page and GET
 * /api/v1/projects/{id}/files list of a project's files, in one place: the
 * directory (ProjectCheckout::root()), the detected playbooks, the tree,
 * the paths the web server could not read (none while the project syncs)
 * and the page's note; and the same as valid UTF-8 for the API
 * (scrubbed()), as JSON cannot carry a name that is no UTF-8.
 */
class ProjectFilesListingTest extends TestCase
{
    use RunsUnprivileged;
    use TemporaryTree;

    private const PROJECT_ID = 7;

    /** The directory that holds the tests' checkouts, <workspace>/<project ID>. */
    private string $workspace;

    private string $root;

    private ProjectCheckout $checkout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = $this->newTree();
        $this->root = $this->workspace . '/' . self::PROJECT_ID;
        $this->put($this->root, 'site.yml', "- hosts: all\n");
        $this->put($this->root, 'playbooks/deploy.yml', "- hosts: web\n");
        $this->put($this->root, 'roles/web/tasks/main.yml', "- debug: msg=hi\n");
        $this->checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]);
    }

    protected function tearDown(): void
    {
        $this->removeTrees();
        parent::tearDown();
    }

    /**
     * A git project lists its checkout: the playbooks the page detects
     * (root and playbooks/, not roles/), the tree with a symlink as a link
     * entry, nothing unreadable and no note.
     */
    public function testAGitProjectListsItsCheckout(): void
    {
        symlink('/etc', $this->root . '/etc-link');

        $files = ProjectFilesListing::of($this->project(Project::SCM_TYPE_GIT, Project::STATUS_SYNCED), $this->checkout);

        $this->assertSame($this->root, $files->root);
        $this->assertSame(['playbooks/deploy.yml', 'site.yml'], $files->playbooks);
        $this->assertSame([
            ['name' => 'playbooks', 'rel' => 'playbooks', 'type' => 'dir', 'children' => [
                ['name' => 'deploy.yml', 'rel' => 'playbooks/deploy.yml', 'type' => 'file', 'children' => []],
            ]],
            ['name' => 'roles', 'rel' => 'roles', 'type' => 'dir', 'children' => [
                ['name' => 'web', 'rel' => 'roles/web', 'type' => 'dir', 'children' => [
                    ['name' => 'tasks', 'rel' => 'roles/web/tasks', 'type' => 'dir', 'children' => [
                        ['name' => 'main.yml', 'rel' => 'roles/web/tasks/main.yml', 'type' => 'file', 'children' => []],
                    ]],
                ]],
            ]],
            ['name' => 'etc-link', 'rel' => 'etc-link', 'type' => 'link', 'children' => []],
            ['name' => 'site.yml', 'rel' => 'site.yml', 'type' => 'file', 'children' => []],
        ], $files->tree);
        $this->assertSame([], $files->unreadable);
        $this->assertNull($files->note);
    }

    /**
     * @return array<string, array{0: string, 1: callable(self): string|null, 2: callable(self): string|null}>
     */
    public static function withoutDirectoryProvider(): array
    {
        return [
            'a git project before its first sync' => [Project::SCM_TYPE_GIT, static fn (): ?string => null, static fn (): ?string => null],
            'a manual project whose directory is not there' => [
                Project::SCM_TYPE_MANUAL,
                static fn (): string => '/nonexistent/ansilume-listing',
                static fn (): string => sprintf(ProjectFilesNote::UNREACHABLE_DIRECTORY, '/nonexistent/ansilume-listing'),
            ],
            'a manual project in the checkout of another project' => [
                Project::SCM_TYPE_MANUAL,
                static fn (self $test): string => $test->root,
                static fn (): string => ProjectCheckout::OTHER_CHECKOUT,
            ],
            'a manual project in the directory of all checkouts' => [
                Project::SCM_TYPE_MANUAL,
                static fn (self $test): string => $test->workspace,
                static fn (): string => ProjectCheckout::HOLDS_CHECKOUTS,
            ],
        ];
    }

    /**
     * Without a directory it may read, a project lists nothing, and the
     * note says why where the page does: a manual directory that is not
     * there, or that ProjectCheckout refuses.
     *
     * @param callable(self): (string|null) $directory
     * @param callable(self): (string|null) $note
     */
    #[DataProvider('withoutDirectoryProvider')]
    public function testAProjectWithoutADirectoryListsNothingAndTheNoteSaysWhy(string $scmType, callable $directory, callable $note): void
    {
        $project = $this->project($scmType, Project::STATUS_NEW, self::PROJECT_ID + 1);
        $project->local_path = $directory($this);

        $files = ProjectFilesListing::of($project, $this->checkout);

        $this->assertNull($files->root);
        $this->assertSame([], $files->playbooks);
        $this->assertSame([], $files->tree);
        $this->assertSame([], $files->unreadable);
        $this->assertSame($note($this), $files->note);
    }

    /**
     * What the web server may not read is named, and the note names it,
     * except while the project syncs: a sync replaces files while they are
     * read, and those are no permission problem.
     */
    public function testTheUnreadablePathsAreNamedExceptWhileTheProjectSyncs(): void
    {
        $this->put($this->root, 'secret.yml', "- hosts: all\n", 0600);

        $files = self::unprivileged(fn (): ProjectFilesListing => ProjectFilesListing::of($this->project(Project::SCM_TYPE_GIT, Project::STATUS_SYNCED), $this->checkout));

        $this->assertSame(['secret.yml'], $files->unreadable);
        $this->assertSame(sprintf(ProjectFilesNote::UNREADABLE_PATHS, 'secret.yml'), $files->note);
        $this->assertNotContains('secret.yml', $files->playbooks);

        $syncing = self::unprivileged(fn (): ProjectFilesListing => ProjectFilesListing::of($this->project(Project::SCM_TYPE_GIT, Project::STATUS_SYNCING), $this->checkout));

        $this->assertSame([], $syncing->unreadable);
        $this->assertNull($syncing->note);
        $this->assertSame(['playbooks/deploy.yml', 'site.yml'], $syncing->playbooks);
    }

    /**
     * Regression: a repository file whose name is no UTF-8 made GET
     * /api/v1/projects/{id}/files answer 500, as JSON cannot carry it
     * (Json::encode() threw "Malformed UTF-8 characters"). of() keeps the
     * bytes, which the page encodes itself; scrubbed() makes every name,
     * path and the note valid UTF-8, each invalid byte sequence a '?', and
     * leaves valid names and the root as they are.
     */
    public function testRegressionScrubbedMakesANameThatIsNoUtf8ValidUtf8(): void
    {
        $this->put($this->root, "caf\xE9.yml", "- hosts: all\n");
        $this->put($this->root, "r\xF4les/main.yml", "x: 1\n");
        $this->put($this->root, "priv\xE9.yml", "- hosts: all\n", 0600);

        $files = self::unprivileged(fn (): ProjectFilesListing => ProjectFilesListing::of($this->project(Project::SCM_TYPE_GIT, Project::STATUS_SYNCED), $this->checkout));

        $this->assertSame(["caf\xE9.yml", 'playbooks/deploy.yml', 'site.yml'], $files->playbooks, 'the page gets the bytes');
        $this->assertSame(["priv\xE9.yml"], $files->unreadable);

        $scrubbed = $files->scrubbed();

        $this->assertSame($this->root, $scrubbed->root);
        $this->assertSame(['caf?.yml', 'playbooks/deploy.yml', 'site.yml'], $scrubbed->playbooks);
        $this->assertSame(['priv?.yml'], $scrubbed->unreadable);
        $this->assertSame(sprintf(ProjectFilesNote::UNREADABLE_PATHS, 'priv?.yml'), $scrubbed->note);
        $this->assertSame(
            ['name' => 'r?les', 'rel' => 'r?les', 'type' => 'dir', 'children' => [
                ['name' => 'main.yml', 'rel' => 'r?les/main.yml', 'type' => 'file', 'children' => []],
            ]],
            $scrubbed->tree[2]
        );
        $this->assertSame(
            ['caf?.yml', 'priv?.yml', 'site.yml'],
            array_column(array_filter($scrubbed->tree, static fn (array $node): bool => $node['type'] === 'file'), 'rel')
        );
        $this->assertSame($files->tree[0], $scrubbed->tree[0], 'valid names stay as they are');
        $this->assertStringContainsString('"caf?.yml"', Json::encode([$scrubbed->playbooks, $scrubbed->tree, $scrubbed->unreadable, $scrubbed->note]));
    }

    /**
     * A scrubbed listing without a directory is the same listing.
     */
    public function testScrubbedKeepsAListingOfNothing(): void
    {
        $files = ProjectFilesListing::of($this->project(Project::SCM_TYPE_GIT, Project::STATUS_NEW, self::PROJECT_ID + 1), $this->checkout);

        $this->assertEquals($files, $files->scrubbed());
    }

    private function project(string $scmType, string $status, int $id = self::PROJECT_ID): Project
    {
        $project = new Project();
        $project->setAttribute('id', $id);
        $project->scm_type = $scmType;
        $project->status = $status;

        return $project;
    }
}
