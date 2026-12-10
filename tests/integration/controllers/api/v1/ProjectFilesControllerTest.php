<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFileLanguage;
use app\components\ProjectFilesNote;
use app\components\VaultValueMasker;
use app\controllers\api\v1\ProjectFilesController;
use app\controllers\ProjectController;
use app\controllers\ProjectFileController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\Project;
use app\models\TeamProject;
use app\models\User;
use app\services\ProjectFileReader;
use app\services\ProjectService;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use app\tests\unit\components\vault\TemporaryTree;
use app\tests\unit\RunsUnprivileged;
use yii\web\NotFoundHttpException;
use yii\web\UnauthorizedHttpException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The files of a project through the API, as the project page and the
 * reader page show them:
 *
 * - GET /api/v1/projects/{id}/files (project.view and view access to the
 *   project, as the project page): the branch, the commit of the checkout,
 *   when it last synced, its status, the detected playbooks, the tree and
 *   the paths the web server could not read (none while the project
 *   syncs) and the project page's note on them, computed for both by
 *   ProjectFilesListing, every name as valid UTF-8. A manual project
 *   answers the listing of its directory, as the project page shows it.
 *   Nothing is audited.
 * - GET /api/v1/projects/{id}/files/content?path= (project.read-files and
 *   view access): the file as the reader shows it (ProjectFileReader), or
 *   its refusal with the reader's status, reason and outcome
 *   ({error: {message, outcome}}). Every call is audited once, via api.
 *
 * The gate comes first (401 without a token, 403 without the permission),
 * then the project (404), then the team (403), before anything is read.
 */
class ProjectFilesControllerTest extends WebControllerTestCase
{
    use OpenApiSchemaAssertions;
    use RestoresComponents;
    use RunsUnprivileged;
    use TeamScopeFixtures;
    use TemporaryTree;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const OTHER_SHA1 = '9f2c1e0d8b7a6f5e4d3c2b1a0f9e8d7c6b5a4f3e';

    /** The commit of the spec's examples. */
    private const COMMIT_PLACEHOLDER = '<commit>';

    /** When the project last synced: 2025-11-24 16:00:00 UTC. */
    private const LAST_SYNCED = 1764000000;

    /** A playbook with markup: the API answers text, the client encodes it. */
    private const PLAYBOOK = "---\n- hosts: all\n  tasks:\n    - name: Say hello\n      debug:\n        msg: \"hello & <b>bye</b>\"\n";

    private const FORBIDDEN = ['error' => ['message' => 'Forbidden.']];

    private const FILES = '/api/v1/projects/{id}/files';

    private const CONTENT = '/api/v1/projects/{id}/files/content';

    private string $workspace;

    private string $checkout;

    private User $admin;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = $this->newTree();
        $this->swapComponent('projectCheckout', new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]));
        $this->swapComponent('projectFileReader', new ProjectFileReader());
        $this->admin = $this->createUserWithRole('files-api-admin', 'admin');
        $this->project = $this->gitProject((int)$this->admin->id);
        $this->checkout = $this->workspace . '/' . $this->project->id;
        $this->put($this->checkout, '.git/HEAD', self::SHA1 . "\n");
        $this->put($this->checkout, 'site.yml', self::PLAYBOOK);
        $this->put($this->checkout, 'playbooks/deploy.yml', "- hosts: web\n");
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        $this->removeTrees();
        parent::tearDown();
    }

    // -- GET /files: the listing --------------------------------------------------------

    /**
     * A viewer lists what the project page shows: the version of the
     * server's copy, the detected playbooks, the tree with every entry's
     * path relative to the checkout (which the content endpoint takes), and
     * no unreadable paths. A symlink is a link entry of the tree, never
     * followed; a symlinked playbook that stays inside the checkout is a
     * playbook, as on the project page. Written out, not computed, so that
     * a change of the shape fails.
     */
    public function testAViewerListsTheVersionThePlaybooksAndTheTree(): void
    {
        symlink('site.yml', $this->checkout . '/linked.yml');
        $this->authenticate($this->createUserWithRole('files-api-viewer', 'viewer'));

        $result = $this->list((int)$this->project->id);

        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertSame(['data' => [
            'branch' => 'main',
            'commit' => self::SHA1,
            'last_synced_at' => self::LAST_SYNCED,
            'status' => Project::STATUS_SYNCED,
            'playbooks' => ['linked.yml', 'playbooks/deploy.yml', 'site.yml'],
            'tree' => [
                ['name' => 'playbooks', 'rel' => 'playbooks', 'type' => 'dir', 'children' => [
                    ['name' => 'deploy.yml', 'rel' => 'playbooks/deploy.yml', 'type' => 'file', 'children' => []],
                ]],
                ['name' => 'linked.yml', 'rel' => 'linked.yml', 'type' => 'link', 'children' => []],
                ['name' => 'site.yml', 'rel' => 'site.yml', 'type' => 'file', 'children' => []],
            ],
            'unreadable' => [],
            'note' => null,
        ]], $result);
        $this->assertSame([], $this->reads(), 'a listing is not audited');
    }

    /**
     * The commit is the checkout's at the time of the request, not one
     * stored with the project.
     */
    public function testTheCommitIsReadAtTheTimeOfTheRequest(): void
    {
        $this->authenticate($this->admin);
        $this->assertSame(self::SHA1, $this->dataOf($this->list((int)$this->project->id))['commit']);

        $this->put($this->checkout, '.git/HEAD', self::OTHER_SHA1 . "\n");

        $this->assertSame(self::OTHER_SHA1, $this->dataOf($this->list((int)$this->project->id))['commit']);
    }

    /**
     * What the web server may not read is named, as on the project page,
     * except while the project syncs: a sync replaces files while the
     * listing reads them, and those are no permission problem.
     */
    public function testTheUnreadablePathsAreNamedExceptWhileTheProjectSyncs(): void
    {
        $this->put($this->checkout, 'secret.yml', "- hosts: all\n", 0600);
        $this->authenticate($this->admin);

        $data = $this->dataOf(self::unprivileged(fn (): mixed => $this->list((int)$this->project->id)));

        $this->assertSame(['secret.yml'], $data['unreadable']);
        $this->assertSame(sprintf(ProjectFilesNote::UNREADABLE_PATHS, 'secret.yml'), $data['note'], 'the note of the project page');
        $this->assertContains(['name' => 'secret.yml', 'rel' => 'secret.yml', 'type' => 'file', 'children' => []], $data['tree']);

        $this->project->status = Project::STATUS_SYNCING;
        $this->project->save(false);

        $data = $this->dataOf(self::unprivileged(fn (): mixed => $this->list((int)$this->project->id)));

        $this->assertSame([], $data['unreadable']);
        $this->assertNull($data['note']);
        $this->assertSame(Project::STATUS_SYNCING, $data['status']);
    }

    public function testAGitProjectWithoutACheckoutListsNothing(): void
    {
        self::removeTree($this->checkout);
        $this->project->status = Project::STATUS_NEW;
        $this->project->last_synced_at = null;
        $this->project->save(false);
        $this->authenticate($this->admin);

        $this->assertSame(['data' => [
            'branch' => 'main',
            'commit' => null,
            'last_synced_at' => null,
            'status' => Project::STATUS_NEW,
            'playbooks' => [],
            'tree' => [],
            'unreadable' => [],
            'note' => null,
        ]], $this->list((int)$this->project->id));
    }

    /**
     * A manual project lists its directory, as its project page does; it
     * has no branch, and the commit is that of its directory when the
     * directory is a git working copy.
     */
    public function testAManualProjectListsItsDirectory(): void
    {
        $directory = $this->newTree();
        $this->put($directory, 'site.yml', self::PLAYBOOK);
        $manual = $this->manualProject($directory);
        $this->authenticate($this->admin);

        $this->assertSame(['data' => [
            'branch' => null,
            'commit' => null,
            'last_synced_at' => null,
            'status' => Project::STATUS_NEW,
            'playbooks' => ['site.yml'],
            'tree' => [['name' => 'site.yml', 'rel' => 'site.yml', 'type' => 'file', 'children' => []]],
            'unreadable' => [],
            'note' => null,
        ]], $this->list((int)$manual->id));

        $this->put($directory, '.git/HEAD', self::OTHER_SHA1 . "\n");

        $this->assertSame(self::OTHER_SHA1, $this->dataOf($this->list((int)$manual->id))['commit']);
    }

    /**
     * A manual project whose directory is the checkout of another project
     * lists nothing of it (ProjectCheckout::root()), as its project page,
     * and says why, as the page does.
     */
    public function testAManualProjectInAnotherProjectsCheckoutListsNothingOfIt(): void
    {
        $manual = $this->manualProject($this->checkout);
        $this->authenticate($this->admin);

        $data = $this->dataOf($this->list((int)$manual->id));

        $this->assertSame([], $data['playbooks']);
        $this->assertSame([], $data['tree']);
        $this->assertNull($data['commit']);
        $this->assertSame(ProjectCheckout::OTHER_CHECKOUT, $data['note']);
        $this->assertStringNotContainsString('site.yml', (string)json_encode($data));
    }

    /**
     * Regression: a repository file whose name is no UTF-8 made the listing
     * answer 500. The API's JSON encoder cannot carry such a name
     * (Json::encode() threw "Malformed UTF-8 characters, possibly
     * incorrectly encoded"), while the project page showed the repository,
     * as Html::encode() substitutes it. Whoever may push to the repository
     * could break the listing. Every name, path and the note is now valid
     * UTF-8, each invalid byte sequence a '?' (ProjectFilesListing::
     * scrubbed()); such a rel does not name its file, so the content
     * endpoint does not read it (web/openapi.yaml says so).
     */
    public function testRegressionANameThatIsNoUtf8IsListedAsValidUtf8(): void
    {
        $this->put($this->checkout, "caf\xE9.yml", "- hosts: all\n");
        $this->put($this->checkout, "r\xF4les/main.yml", "x: 1\n");
        $this->put($this->checkout, "priv\xE9.yml", "- hosts: all\n", 0600);
        $this->authenticate($this->admin);

        $answer = self::unprivileged(fn (): mixed => $this->list((int)$this->project->id));
        $this->assertIsArray($answer);
        $decoded = json_decode($this->asSent($answer), true);

        $this->assertIsArray($decoded);
        $this->assertSame($answer, $decoded, 'the answer is sent as it is');
        $data = $this->dataOf($decoded);
        $this->assertSame(['caf?.yml', 'playbooks/deploy.yml', 'site.yml'], $data['playbooks']);
        $this->assertSame(['priv?.yml'], $data['unreadable']);
        $this->assertSame(sprintf(ProjectFilesNote::UNREADABLE_PATHS, 'priv?.yml'), $data['note']);
        $this->assertSame([
            ['name' => 'playbooks', 'rel' => 'playbooks', 'type' => 'dir', 'children' => [
                ['name' => 'deploy.yml', 'rel' => 'playbooks/deploy.yml', 'type' => 'file', 'children' => []],
            ]],
            ['name' => 'r?les', 'rel' => 'r?les', 'type' => 'dir', 'children' => [
                ['name' => 'main.yml', 'rel' => 'r?les/main.yml', 'type' => 'file', 'children' => []],
            ]],
            ['name' => 'caf?.yml', 'rel' => 'caf?.yml', 'type' => 'file', 'children' => []],
            ['name' => 'priv?.yml', 'rel' => 'priv?.yml', 'type' => 'file', 'children' => []],
            ['name' => 'site.yml', 'rel' => 'site.yml', 'type' => 'file', 'children' => []],
        ], $data['tree']);

        $refusal = $this->content((int)$this->project->id, ['path' => 'caf?.yml']);
        $this->assertIsArray($refusal);
        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $refusal['error']['outcome'] ?? null, 'such a rel does not name its file');
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function pageCaseProvider(): array
    {
        return [
            'a checkout with a symlink' => ['symlink', null],
            'a path the web server may not read' => ['unreadable', sprintf(ProjectFilesNote::UNREADABLE_PATHS, 'secret.yml')],
            'that path while the project syncs' => ['unreadable while syncing', null],
            'a git project without a checkout' => ['no checkout', null],
            'a manual project' => ['manual directory', null],
            'a manual project in the checkout of another project' => ['manual in another checkout', ProjectCheckout::OTHER_CHECKOUT],
            'a manual project in the directory of all checkouts' => ['manual in the workspace', ProjectCheckout::HOLDS_CHECKOUTS],
            'a manual project whose directory is not there' => ['manual missing', sprintf(ProjectFilesNote::UNREACHABLE_DIRECTORY, '/nonexistent/ansilume-files-api')],
        ];
    }

    /**
     * The listing is what the project page lists of the same project, as
     * web/openapi.yaml promises: the playbooks, the tree, the unreadable
     * paths and the page's note, computed by the same ProjectFilesListing.
     */
    #[DataProvider('pageCaseProvider')]
    public function testTheListingIsWhatTheProjectPageLists(string $setup, ?string $note): void
    {
        $project = $this->preparePageCase($setup);
        $this->authenticate($this->admin);

        $page = self::unprivileged(fn (): array => $this->pageOf((int)$project->id));
        $data = $this->dataOf(self::unprivileged(fn (): mixed => $this->list((int)$project->id)));

        $this->assertSame($note, $page['unreadableNote'], 'the page says this');
        $this->assertSame(
            ['playbooks' => $page['playbooks'], 'tree' => $page['tree'], 'unreadable' => $page['unreadable'], 'note' => $page['unreadableNote']],
            ['playbooks' => $data['playbooks'], 'tree' => $data['tree'], 'unreadable' => $data['unreadable'], 'note' => $data['note']]
        );
    }

    public function testTheListingOfAnotherTeamsProjectIsForbidden(): void
    {
        $this->restrictToTeamOf($this->admin, TeamProject::ROLE_OPERATOR);
        $this->authenticate($this->createUserWithRole('files-api-outsider', 'viewer'));

        $this->assertSame(self::FORBIDDEN, $this->list((int)$this->project->id), 'nothing of the checkout may leak');
        $this->assertSame(403, \Yii::$app->response->statusCode);
    }

    public function testATeamViewerLists(): void
    {
        $viewer = $this->createUserWithRole('files-api-team-viewer', 'viewer');
        $this->restrictToTeamOf($viewer, TeamProject::ROLE_VIEWER);
        $this->authenticate($viewer);

        $this->assertSame(['playbooks/deploy.yml', 'site.yml'], $this->dataOf($this->list((int)$this->project->id))['playbooks']);
    }

    public function testTheListingOfAnUnknownProjectIsNotFound(): void
    {
        $this->authenticate($this->createUserWithRole('files-api-viewer-404', 'viewer'));
        $missing = $this->missingProjectId();

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(sprintf(ProjectFileController::PROJECT_NOT_FOUND, $missing));
        $this->list($missing);
    }

    public function testATokenWithoutProjectViewIsStoppedByTheGateForTheListing(): void
    {
        $this->authenticate($this->createUser('files-api-no-role'));

        $this->assertForbiddenByTheGate($this->list((int)$this->project->id));
    }

    public function testAListingWithoutATokenIsRejected(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->list((int)$this->project->id);
    }

    // -- GET /files/content: who reads ---------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function readerRoleProvider(): array
    {
        return ['admin' => ['admin'], 'operator' => ['operator']];
    }

    /**
     * The text as the reader shows it, not encoded for HTML (the client
     * encodes it), with its version and its size; one audit entry, via api.
     */
    #[DataProvider('readerRoleProvider')]
    public function testAnAdminAndAnOperatorReadAFile(string $role): void
    {
        $user = $this->createUserWithRole("files-api-{$role}", $role);
        $this->authenticate($user);

        $result = $this->content((int)$this->project->id, ['path' => 'site.yml']);

        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertSame(['data' => [
            'path' => 'site.yml',
            'commit' => self::SHA1,
            'bytes' => strlen(self::PLAYBOOK),
            'language' => 'yaml',
            'whole_file_vault' => false,
            'masked_values' => 0,
            'content' => self::PLAYBOOK,
        ]], $result);
        $this->assertSame([[
            'user_id' => (int)$user->id,
            'metadata' => ['path' => 'site.yml', 'commit' => self::SHA1, 'bytes' => strlen(self::PLAYBOOK), 'outcome' => ProjectFile::OUTCOME_SHOWN, 'via' => ProjectFileReader::VIA_API],
        ]], $this->reads());
    }

    public function testEveryReadIsAuditedOnce(): void
    {
        $this->authenticate($this->admin);

        $this->content((int)$this->project->id, ['path' => 'site.yml']);
        $this->content((int)$this->project->id, ['path' => 'missing.yml']);

        $this->assertSame(
            [['site.yml', ProjectFile::OUTCOME_SHOWN, 'api'], ['missing.yml', ProjectFile::OUTCOME_NOT_FOUND, 'api']],
            array_map(static fn (array $read): array => [$read['metadata']['path'], $read['metadata']['outcome'], $read['metadata']['via']], $this->reads())
        );
    }

    public function testAViewerIsStoppedByTheGateAndNothingIsRead(): void
    {
        $this->authenticate($this->createUserWithRole('files-api-viewer-read', 'viewer'));

        $this->assertForbiddenByTheGate($this->content((int)$this->project->id, ['path' => 'site.yml']));
        $this->assertSame([], $this->reads());
    }

    public function testAnOperatorOfAnotherTeamIsForbiddenAndNothingIsRead(): void
    {
        $this->restrictToTeamOf($this->admin, TeamProject::ROLE_OPERATOR);
        $this->authenticate($this->createUserWithRole('files-api-op-outsider', 'operator'));

        $this->assertSame(self::FORBIDDEN, $this->content((int)$this->project->id, ['path' => 'site.yml']));
        $this->assertSame(403, \Yii::$app->response->statusCode);
        $this->assertSame([], $this->reads());
    }

    /**
     * View access is enough: an operator whose team only views the project
     * reads its files.
     */
    public function testAnOperatorWhoseTeamOnlyViewsTheProjectReadsIt(): void
    {
        $operator = $this->createUserWithRole('files-api-op-team-viewer', 'operator');
        $this->restrictToTeamOf($operator, TeamProject::ROLE_VIEWER);
        $this->authenticate($operator);

        $this->assertSame(self::PLAYBOOK, $this->dataOf($this->content((int)$this->project->id, ['path' => 'site.yml']))['content']);
    }

    public function testASuperadminWithoutRolesReads(): void
    {
        $superadmin = $this->createUser('files-api-superadmin');
        $superadmin->is_superadmin = 1;
        $superadmin->save(false);
        $this->authenticate($superadmin);

        $this->assertSame(self::PLAYBOOK, $this->dataOf($this->content((int)$this->project->id, ['path' => 'site.yml']))['content']);
    }

    /**
     * The gate comes first, then the project: a token that may read files
     * learns that a project does not exist, one that may not learns
     * nothing.
     */
    public function testAnUnknownProjectIsNotFoundAfterTheGate(): void
    {
        $missing = $this->missingProjectId();
        $this->authenticate($this->createUserWithRole('files-api-op-404', 'operator'));

        try {
            $this->content($missing, ['path' => 'site.yml']);
            $this->fail('expected NotFoundHttpException');
        } catch (NotFoundHttpException $e) {
            $this->assertSame(sprintf(ProjectFileController::PROJECT_NOT_FOUND, $missing), $e->getMessage());
        }

        $this->authenticate($this->createUserWithRole('files-api-viewer-404b', 'viewer'));
        $this->assertForbiddenByTheGate($this->content($missing, ['path' => 'site.yml']));
        $this->assertSame([], $this->readsOf($missing));
    }

    public function testAReadWithoutATokenIsRejectedAndNothingIsRead(): void
    {
        try {
            $this->content((int)$this->project->id, ['path' => 'site.yml']);
            $this->fail('expected UnauthorizedHttpException');
        } catch (UnauthorizedHttpException $e) {
            $this->assertSame('Bearer token required.', $e->getMessage());
        }
        $this->assertSame([], $this->reads());
    }

    // -- GET /files/content: what it answers ---------------------------------------------

    public function testAWholeFileVaultIsAnsweredWithoutItsContent(): void
    {
        $vault = self::fixtureContent('file-1.1.yml');
        $this->put($this->checkout, 'group_vars/all/vault.yml', $vault);
        $this->authenticate($this->admin);

        $result = $this->content((int)$this->project->id, ['path' => 'group_vars/all/vault.yml']);

        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertSame(['data' => [
            'path' => 'group_vars/all/vault.yml',
            'commit' => self::SHA1,
            'bytes' => strlen($vault),
            'language' => 'yaml',
            'whole_file_vault' => true,
            'masked_values' => 0,
            'content' => null,
        ]], $result);
        $this->assertStringNotContainsString('ANSIBLE_VAULT', (string)json_encode($result));
        $this->assertSame(ProjectFile::OUTCOME_VAULT_FILE, $this->reads()[0]['metadata']['outcome']);
    }

    /**
     * The text is the reader's: inline vault values masked and counted, the
     * credentials of a URL redacted.
     */
    public function testInlineVaultValuesAreMaskedAndTheCredentialsOfURLsRedacted(): void
    {
        $this->put($this->checkout, 'group_vars/all/inline.yml', self::fixtureContent('inline.yml') . "repo: https://deploy:s3cr3t-token@git.example.com/infra.git\n");
        $this->authenticate($this->admin);

        $data = $this->dataOf($this->content((int)$this->project->id, ['path' => 'group_vars/all/inline.yml']));

        $this->assertIsString($data['content']);
        $masked = substr_count($data['content'], VaultValueMasker::MARKER);
        $this->assertGreaterThan(1, $masked);
        $this->assertSame($masked, $data['masked_values']);
        $this->assertStringNotContainsString('$ANSIBLE_VAULT', $data['content']);
        $this->assertStringNotContainsString('s3cr3t-token', $data['content']);
        $this->assertStringContainsString('git.example.com/infra.git', $data['content']);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: int, 4: string}>
     */
    public static function refusalProvider(): array
    {
        $tooLarge = sprintf(ProjectFile::FILE_TOO_LARGE, ProjectFile::MAX_BYTES + 1, ProjectFile::MAX_BYTES);
        $binary = sprintf(ProjectFile::BINARY_FILE, ProjectFile::BINARY_PROBE_BYTES);

        return [
            'a ".." segment' => ['none', ['path' => '../x.yml'], ProjectFile::OUTCOME_INVALID_PATH, 400, ProjectFile::PATH_PARENT_SEGMENT],
            'no path' => ['none', [], ProjectFile::OUTCOME_INVALID_PATH, 400, ProjectFile::PATH_EMPTY],
            'an empty path' => ['none', ['path' => ''], ProjectFile::OUTCOME_INVALID_PATH, 400, ProjectFile::PATH_EMPTY],
            // path[]=x: the action reads the query itself, so Yii's binding never answers it.
            'a list (path[]=x)' => ['none', ['path' => ['x']], ProjectFile::OUTCOME_INVALID_PATH, 400, ProjectFile::PATH_NOT_TEXT],
            'a hidden path' => ['none', ['path' => '.git/config'], ProjectFile::OUTCOME_HIDDEN_PATH, 403, ProjectFile::HIDDEN_NAME],
            'a symlink out of the checkout' => ['symlink out', ['path' => 'passwd.yml'], ProjectFile::OUTCOME_OUTSIDE, 403, ProjectFile::LEAVES_CHECKOUT],
            'a vault password file' => ['password file', ['path' => 'vault_pass.txt'], ProjectFile::OUTCOME_PASSWORD_SOURCE, 403, ProjectFile::PASSWORD_SOURCE],
            'a missing file' => ['none', ['path' => 'missing.yml'], ProjectFile::OUTCOME_NOT_FOUND, 404, ProjectFile::FILE_NOT_FOUND],
            // %2e%2e arrives decoded once: the reader takes the rest as a name.
            'an encoded ".." taken literally' => ['none', ['path' => '%2e%2e/x.yml'], ProjectFile::OUTCOME_NOT_FOUND, 404, ProjectFile::FILE_NOT_FOUND],
            'a directory' => ['none', ['path' => 'playbooks'], ProjectFile::OUTCOME_NOT_A_FILE, 422, ProjectFile::NOT_REGULAR_FILE],
            'a file the web server may not read' => ['unreadable', ['path' => 'secret.yml'], ProjectFile::OUTCOME_UNREADABLE, 404, ProjectFile::FILE_UNREADABLE],
            'a file too large' => ['too large', ['path' => 'huge.txt'], ProjectFile::OUTCOME_TOO_LARGE, 413, $tooLarge],
            'a binary file' => ['binary', ['path' => 'logo.png'], ProjectFile::OUTCOME_BINARY, 415, $binary],
            'a project without a checkout' => ['no checkout', ['path' => 'site.yml'], ProjectFile::OUTCOME_NOT_SYNCED, 409, ProjectFile::NO_CHECKOUT],
            'a manual project' => ['manual', ['path' => 'site.yml'], ProjectFile::OUTCOME_NOT_SYNCED, 409, ProjectFile::MANUAL_PROJECT],
            'a project that syncs' => ['syncing', ['path' => 'site.yml'], ProjectFile::OUTCOME_SYNCING, 409, ProjectFile::SYNC_RUNNING],
            'an ansible.cfg that cannot be read' => ['cfg unreadable', ['path' => 'site.yml'], ProjectFile::OUTCOME_CFG_UNREADABLE, 409, ProjectFile::CFG_UNREADABLE],
        ];
    }

    /**
     * Each refusal of the reader answers its status with its reason and its
     * outcome, never an error page, and is audited once.
     *
     * @param array<string, mixed> $query
     */
    #[DataProvider('refusalProvider')]
    public function testEachRefusalAnswersItsStatusReasonAndOutcome(string $setup, array $query, string $outcome, int $status, string $reason): void
    {
        $this->prepare($setup);
        $this->authenticate($this->admin);

        $result = $setup === 'unreadable'
            ? self::unprivileged(fn (): mixed => $this->content((int)$this->project->id, $query))
            : $this->content((int)$this->project->id, $query);

        $this->assertSame(['error' => ['message' => $reason, 'outcome' => $outcome]], $result);
        $this->assertSame($status, \Yii::$app->response->statusCode);
        $this->assertSame(ProjectFile::STATUSES[$outcome], $status, 'the reader\'s status');
        $this->assertStringNotContainsString('root:x:0:0', (string)json_encode($result));
        $reads = $this->reads();
        $this->assertCount(1, $reads);
        $this->assertSame($outcome, $reads[0]['metadata']['outcome']);
        $this->assertSame(ProjectFileReader::VIA_API, $reads[0]['metadata']['via']);
    }

    /**
     * The cases above answer every refusal of the reader.
     */
    public function testTheRefusalCasesCoverEveryRefusalOfTheReader(): void
    {
        $covered = array_values(array_unique(array_column(self::refusalProvider(), 2)));
        $refusals = self::refusalOutcomes();
        sort($covered);
        sort($refusals);

        $this->assertSame($refusals, $covered);
    }

    // -- Routing ------------------------------------------------------------------------

    public function testTheUrlRulesRouteBothEndpoints(): void
    {
        $config = require \Yii::getAlias('@app') . '/config/web.php';
        $manager = new \yii\web\UrlManager([
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'enableStrictParsing' => false,
            'rules' => $config['components']['urlManager']['rules'],
            'cache' => false,
            'baseUrl' => '',
            'scriptUrl' => '/index.php',
        ]);

        $this->assertSame(['api/v1/project-files/index', ['id' => '42']], $manager->parseRequest($this->request('GET', 'api/v1/projects/42/files')));
        $this->assertSame(['api/v1/project-files/content', ['id' => '42']], $manager->parseRequest($this->request('GET', 'api/v1/projects/42/files/content')));
        foreach (['POST' => 'api/v1/projects/42/files', 'PUT' => 'api/v1/projects/42/files/content', 'DELETE' => 'api/v1/projects/42/files/content'] as $verb => $path) {
            $parsed = $manager->parseRequest($this->request($verb, $path));
            $this->assertIsArray($parsed);
            $this->assertStringStartsNotWith('api/v1/project-files/', $parsed[0], "{$verb} {$path}");
        }
        $nonNumeric = $manager->parseRequest($this->request('GET', 'api/v1/projects/abc/files'));
        $this->assertIsArray($nonNumeric);
        $this->assertStringStartsNotWith('api/v1/project-files/', $nonNumeric[0]);
        // The project routes next to the new ones still work.
        $this->assertSame(['api/v1/projects/view', ['id' => '42']], $manager->parseRequest($this->request('GET', 'api/v1/projects/42')));
        $this->assertSame(['api/v1/project-vault/view', ['id' => '42']], $manager->parseRequest($this->request('GET', 'api/v1/projects/42/vault')));
        $this->assertSame('/api/v1/projects/42/files', $manager->createUrl(['api/v1/project-files/index', 'id' => 42]));
        $this->assertSame('/api/v1/projects/42/files/content?path=site.yml', $manager->createUrl(['api/v1/project-files/content', 'id' => 42, 'path' => 'site.yml']));

        $this->assertSame(ProjectFilesController::class, $config['controllerMap']['api/v1/project-files']);
        $controller = \Yii::createObject($config['controllerMap']['api/v1/project-files'], ['api/v1/project-files', \Yii::$app]);
        $this->assertInstanceOf(ProjectFilesController::class, $controller);
        foreach (['index' => 'actionIndex', 'content' => 'actionContent'] as $actionId => $method) {
            $action = $controller->createAction($actionId);
            $this->assertInstanceOf(\yii\base\InlineAction::class, $action, $actionId);
            $this->assertSame($method, $action->actionMethod);
        }
    }

    // -- The spec -----------------------------------------------------------------------

    /**
     * The answers are the schemas of web/openapi.yaml, field for field:
     * ProjectFiles with its tree nodes, ProjectFileContent for a file and a
     * whole-file vault, ProjectFileRefusal for a refusal.
     */
    public function testTheAnswersAreTheSchemasOfTheSpec(): void
    {
        $this->put($this->checkout, 'group_vars/all/vault.yml', self::fixtureContent('file-1.1.yml'));
        $this->authenticate($this->admin);

        $listing = $this->dataOf($this->list((int)$this->project->id));
        $this->assertMatchesSchema('ProjectFiles', $listing);
        $node = $listing['tree'][0];
        $this->assertIsArray($node);
        $this->assertMatchesSchema('ProjectFileTreeNode', $node);
        $this->assertMatchesSchema('ProjectFileTreeNode', $node['children'][0]);
        $this->assertSame(['dir', 'file', 'link'], $this->properties('ProjectFileTreeNode')['type']['enum'] ?? null);
        $this->assertMatchesSchema('ProjectFiles', $this->dataOf($this->list((int)$this->manualProject($this->newTree())->id)));

        $this->assertMatchesSchema('ProjectFileContent', $this->dataOf($this->content((int)$this->project->id, ['path' => 'site.yml'])));
        $this->assertMatchesSchema('ProjectFileContent', $this->dataOf($this->content((int)$this->project->id, ['path' => 'group_vars/all/vault.yml'])));

        $refusal = $this->content((int)$this->project->id, ['path' => 'missing.yml']);
        $this->assertMatchesSchema('ProjectFileRefusal', $refusal);
        $error = $this->properties('ProjectFileRefusal')['error'] ?? null;
        $this->assertIsArray($error);
        $this->assertIsArray($error['properties'] ?? null);
        $this->assertIsArray($refusal['error']);
        $this->assertMatchesProperties($error['properties'], $refusal['error'], 'ProjectFileRefusal.error');
    }

    /**
     * The spec documents both operations with the permission each needs,
     * how the listing answers a name that is no UTF-8,
     * the data of their 200, and every status of the reader: the outcome
     * enum of a refusal is the reader's refusals, and the description of
     * the content endpoint names each of the 14 outcomes with its status.
     */
    public function testTheSpecDocumentsBothOperationsAndEveryOutcome(): void
    {
        $this->assertDocumentedData(self::FILES, 'get', '200', 'ProjectFiles');
        $this->assertDocumentedData(self::CONTENT, 'get', '200', 'ProjectFileContent');
        $listing = (string)preg_replace('/\s+/', ' ', $this->specText(['paths', self::FILES, 'get', 'description']));
        $this->assertStringContainsString('`project.view`', $listing);
        // How the listing answers a name that is no UTF-8 (ProjectFilesListing::scrubbed()).
        $this->assertStringContainsString('each invalid byte sequence is replaced by `?`', $listing);
        $this->assertStringContainsString('cannot be passed to `GET /api/v1/projects/{id}/files/content`', $listing);
        $description = (string)preg_replace('/\s+/', ' ', $this->specText(['paths', self::CONTENT, 'get', 'description']));
        $this->assertStringContainsString('`project.read-files`', $description);

        $refusals = self::refusalOutcomes();
        $enum = $this->dig($this->spec(), ['components', 'schemas', 'ProjectFileRefusal', 'properties', 'error', 'properties', 'outcome', 'enum'], 'ProjectFileRefusal.error.outcome has an enum.');
        $this->assertSame($refusals, $enum, 'the outcome enum lists the reader\'s refusals in its order');
        foreach (ProjectFile::STATUSES as $outcome => $status) {
            $this->assertStringContainsString("`{$outcome}` ({$status})", $description, "the description names {$outcome} with its status");
        }
        $responses = $this->dig($this->spec(), ['paths', self::CONTENT, 'get', 'responses'], 'the content endpoint has responses');
        $this->assertIsArray($responses);
        foreach (array_unique(ProjectFile::STATUSES) as $status) {
            $this->assertArrayHasKey((string)$status, $responses, "the content endpoint documents {$status}");
        }
        foreach (['401', '403', '404'] as $status) {
            $this->assertArrayHasKey($status, $responses, "the content endpoint documents {$status}");
            $this->assertArrayHasKey($status, (array)$this->dig($this->spec(), ['paths', self::FILES, 'get', 'responses'], 'the listing has responses'), "the listing documents {$status}");
        }
        $path = $this->dig($this->spec(), ['paths', self::CONTENT, 'get', 'parameters', 1], 'the content endpoint takes path');
        $this->assertIsArray($path);
        $this->assertSame(['name' => 'path', 'in' => 'query', 'required' => true], array_intersect_key($path, ['name' => 1, 'in' => 1, 'required' => 1]));
        // A manual project's files are listed, but the reader refuses their content.
        $this->assertStringContainsString(
            'takes for a git project; a manual project\'s files are listed, but their content is not shown (`'
                . ProjectFile::OUTCOME_NOT_SYNCED . '`, ' . ProjectFile::STATUSES[ProjectFile::OUTCOME_NOT_SYNCED] . ').',
            $listing
        );
        // A refusal body also matches ErrorResponse (403) and FrameworkError (404), which require nothing: anyOf, as
        // oneOf (exactly one) would make every documented refusal invalid for a client that validates answers.
        foreach (['403', '404'] as $status) {
            $schema = $this->dig($this->spec(), ['paths', self::CONTENT, 'get', 'responses', $status, 'content', 'application/json', 'schema'], "the {$status} of the content endpoint has a schema");
            $this->assertIsArray($schema);
            $this->assertSame(['anyOf'], array_keys($schema), $status);
        }
    }

    /**
     * The languages the spec lists are those the reader names, and none
     * (''): a change on one side fails here.
     */
    public function testTheLanguagesOfTheSpecAreTheReaders(): void
    {
        $byExtension = (new \ReflectionClassConstant(ProjectFileLanguage::class, 'BY_EXTENSION'))->getValue();
        $this->assertIsArray($byExtension);

        $this->assertSame(
            array_merge([''], array_values(array_unique($byExtension))),
            $this->properties('ProjectFileContent')['language']['enum'] ?? null
        );
        // The description names each mode with its extensions, as the reader maps them.
        $description = (string)preg_replace('/\s+/', ' ', (string)($this->properties('ProjectFileContent')['language']['description'] ?? ''));
        $this->assertStringContainsString('The CodeMirror 5 mode the reader page highlights the text with', $description);
        foreach ($byExtension as $extension => $mode) {
            $this->assertMatchesRegularExpression('/`' . preg_quote((string)$mode, '/') . '` \([^)]*\.' . preg_quote((string)$extension, '/') . '\b/', $description, ".{$extension}");
        }
    }

    /**
     * The example of the listing is what the API answers for the checkout
     * of this test, but for its commit, a placeholder: the spec holds no
     * value shaped like a token (OpenApiCodeConstantsContractTest). The
     * examples of a file match their schema, with the size of the text they
     * show.
     */
    public function testTheExamplesOfTheAnswersAreAnswersOfTheApi(): void
    {
        $this->authenticate($this->admin);

        $listing = $this->list((int)$this->project->id);
        $this->assertIsArray($listing['data'] ?? null);
        $this->assertSame(self::SHA1, $listing['data']['commit']);
        $listing['data']['commit'] = self::COMMIT_PLACEHOLDER;
        $this->assertSame(
            $this->dig($this->spec(), ['components', 'responses', 'ProjectFilesResponse', 'content', 'application/json', 'example'], 'the listing has an example'),
            $listing
        );
        $examples = $this->dig($this->spec(), ['components', 'responses', 'ProjectFileContentResponse', 'content', 'application/json', 'examples'], 'a file has examples');
        $this->assertIsArray($examples);
        $this->assertSame(['shown', 'vault'], array_keys($examples));
        foreach ($examples as $name => $example) {
            $data = $this->dig($example, ['value', 'data'], "{$name} has data");
            $this->assertIsArray($data);
            $this->assertMatchesSchema('ProjectFileContent', $data);
            if ($data['content'] !== null) {
                $this->assertSame(strlen($data['content']), $data['bytes'], $name);
            }
            $this->assertSame($data['content'] === null, $data['whole_file_vault'], $name);
            $this->assertSame(self::COMMIT_PLACEHOLDER, $data['commit'], $name);
        }
    }

    /**
     * Each example of a refusal is an answer of the API: its message is the
     * reason of its outcome, and the outcome answers the status it is
     * listed under. Every refusal has one.
     */
    public function testTheRefusalExamplesAreAnswersOfTheApi(): void
    {
        $outcomes = [];
        foreach ($this->refusalExamples() as $status => $examples) {
            foreach ($examples as $name => $example) {
                $this->assertIsArray($example, $name);
                $error = $example['error'] ?? null;
                $this->assertIsArray($error, $name);
                $outcome = $error['outcome'] ?? null;
                $this->assertIsString($outcome, $name);
                $this->assertSame(ProjectFile::STATUSES[$outcome] ?? null, $status, "{$name}: {$outcome} answers {$status}");
                $this->assertContains($error['message'] ?? null, self::reasonsOf($outcome), $name);
                $outcomes[$outcome] = true;
            }
        }
        $refusals = self::refusalOutcomes();
        $documented = array_keys($outcomes);
        sort($refusals);
        sort($documented);
        $this->assertSame($refusals, $documented, 'an example for each refusal');
    }

    // -- Helpers ------------------------------------------------------------------------

    /**
     * The outcomes of ProjectFile that refuse the file, in its order: all
     * but shown and vault_file.
     *
     * @return list<string>
     */
    private static function refusalOutcomes(): array
    {
        return array_keys(array_diff_key(ProjectFile::STATUSES, [ProjectFile::OUTCOME_SHOWN => true, ProjectFile::OUTCOME_VAULT_FILE => true]));
    }

    /**
     * @return array{data: mixed}|array{error: array<string, mixed>}|null
     */
    private function list(int $projectId): ?array
    {
        $this->setQueryParams([]);
        $result = $this->controller()->runAction('index', ['id' => (string)$projectId]);
        $this->assertTrue($result === null || is_array($result));

        return $result;
    }

    /**
     * The content endpoint as the web application calls it: the query
     * parameters, and the project ID of the route on top of them.
     *
     * @param array<string, mixed> $query
     * @return array{data: mixed}|array{error: array<string, mixed>}|null
     */
    private function content(int $projectId, array $query): ?array
    {
        $this->setQueryParams($query);
        $result = $this->controller()->runAction('content', ['id' => (string)$projectId] + $query);
        $this->assertTrue($result === null || is_array($result));

        return $result;
    }

    /**
     * The project's files as the project page lists them: the view
     * parameters of ProjectController::actionView(), for the signed-in
     * user.
     *
     * @return array<string, mixed>
     */
    private function pageOf(int $projectId): array
    {
        $controller = new class ('project', \Yii::$app) extends ProjectController {
            /** @var array<string, mixed> */
            public array $params = [];

            public function render($view, $params = []): string
            {
                /** @var array<string, mixed> $params */
                $this->params = $params;

                return '';
            }
        };
        $controller->actionView($projectId);

        return $controller->params;
    }

    /**
     * The answer as the API sends it: encoded by the application's JSON
     * response formatter.
     *
     * @param array<string, mixed> $answer
     */
    private function asSent(array $answer): string
    {
        $response = new \yii\web\Response(['format' => \yii\web\Response::FORMAT_JSON, 'data' => $answer]);
        /** @var \yii\web\ResponseFormatterInterface $formatter */
        $formatter = \Yii::createObject(\Yii::$app->response->formatters[\yii\web\Response::FORMAT_JSON]);
        $formatter->format($response);

        return (string)$response->content;
    }

    /**
     * The project of a case of testTheListingIsWhatTheProjectPageLists():
     * the test's git project, or a manual project.
     */
    private function preparePageCase(string $setup): Project
    {
        switch ($setup) {
            case 'symlink':
                symlink('site.yml', $this->checkout . '/linked.yml');
                symlink('/etc', $this->checkout . '/etc');
                break;
            case 'unreadable':
            case 'unreadable while syncing':
                $this->put($this->checkout, 'secret.yml', "- hosts: all\n", 0600);
                if ($setup === 'unreadable while syncing') {
                    $this->prepare('syncing');
                }
                break;
            case 'no checkout':
                $this->prepare('no checkout');
                break;
            case 'manual directory':
                $directory = $this->newTree();
                $this->put($directory, 'site.yml', self::PLAYBOOK);
                $this->put($directory, 'roles/web/tasks/main.yml', "- debug: msg=hi\n");

                return $this->manualProject($directory);
            case 'manual in another checkout':
                return $this->manualProject($this->checkout);
            case 'manual in the workspace':
                return $this->manualProject($this->workspace);
            case 'manual missing':
                return $this->manualProject('/nonexistent/ansilume-files-api');
        }

        return $this->project;
    }

    private function controller(): ProjectFilesController
    {
        return new ProjectFilesController('api/v1/project-files', \Yii::$app);
    }

    private function authenticate(User $user): void
    {
        ['raw' => $raw] = ApiToken::generate((int)$user->id, 'files-api-token');
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $raw);
        /** @var \yii\web\User<\yii\web\IdentityInterface> $userComponent */
        $userComponent = \Yii::$app->user;
        $userComponent->loginByAccessToken($raw);
    }

    private function gitProject(int $createdBy): Project
    {
        $project = $this->createProject($createdBy);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/infra.git';
        $project->scm_branch = 'main';
        $project->status = Project::STATUS_SYNCED;
        $project->last_synced_at = self::LAST_SYNCED;
        $project->save(false);

        return $project;
    }

    private function manualProject(string $directory): Project
    {
        $project = $this->createProject((int)$this->admin->id);
        $project->local_path = $directory;
        $project->save(false);

        return $project;
    }

    /**
     * Puts the checkout or the project into the state a refusal case needs.
     */
    private function prepare(string $setup): void
    {
        switch ($setup) {
            case 'password file':
                $this->put($this->checkout, 'vault_pass.txt', "plaintext-password\n");
                break;
            case 'symlink out':
                symlink('/etc/passwd', $this->checkout . '/passwd.yml');
                break;
            case 'unreadable':
                $this->put($this->checkout, 'secret.yml', "- hosts: all\n", 0600);
                break;
            case 'too large':
                $this->put($this->checkout, 'huge.txt', str_repeat('x', ProjectFile::MAX_BYTES + 1));
                break;
            case 'binary':
                $this->put($this->checkout, 'logo.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR");
                break;
            case 'cfg unreadable':
                mkdir($this->checkout . '/ansible.cfg');
                break;
            case 'syncing':
                $this->project->status = Project::STATUS_SYNCING;
                $this->project->save(false);
                break;
            case 'no checkout':
                self::removeTree($this->checkout);
                break;
            case 'manual':
                $this->project->scm_type = Project::SCM_TYPE_MANUAL;
                $this->project->local_path = $this->checkout;
                $this->project->save(false);
                break;
        }
    }

    private function restrictToTeamOf(User $member, string $role): void
    {
        $team = $this->createTeam((int)$this->admin->id);
        $this->addTeamMember((int)$team->id, (int)$member->id);
        $this->createTeamProject((int)$team->id, (int)$this->project->id, $role);
    }

    private function missingProjectId(): int
    {
        return (int)Project::find()->max('id') + 1000;
    }

    /**
     * The project.file-read audit entries of the test's project, oldest
     * first.
     *
     * @return list<array{user_id: int|null, metadata: array<string, mixed>}>
     */
    private function reads(): array
    {
        return $this->readsOf((int)$this->project->id);
    }

    /**
     * @return list<array{user_id: int|null, metadata: array<string, mixed>}>
     */
    private function readsOf(int $projectId): array
    {
        $entries = AuditLog::find()
            ->where(['action' => AuditLog::ACTION_PROJECT_FILE_READ, 'object_type' => 'project', 'object_id' => $projectId])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        return array_map(static function (AuditLog $entry): array {
            $metadata = json_decode((string)$entry->metadata, true);

            return ['user_id' => $entry->user_id === null ? null : (int)$entry->user_id, 'metadata' => is_array($metadata) ? $metadata : []];
        }, $entries);
    }

    /**
     * @param mixed $result
     * @return array<string, mixed>
     */
    private function dataOf($result): array
    {
        $this->assertIsArray($result);
        $this->assertArrayHasKey('data', $result, (string)json_encode($result));
        $this->assertIsArray($result['data']);

        return $result['data'];
    }

    /**
     * The gate refuses before the action runs: runAction() returns nothing
     * and the gate writes the answer to the response.
     */
    private function assertForbiddenByTheGate(mixed $result): void
    {
        $this->assertNull($result, 'the action must not run');
        $this->assertSame(403, \Yii::$app->response->statusCode);
        $this->assertSame(self::FORBIDDEN, \Yii::$app->response->data);
    }

    private function request(string $verb, string $pathInfo): \yii\web\Request
    {
        $request = new \yii\web\Request(['enableCsrfValidation' => false, 'cookieValidationKey' => 'test-key']);
        $request->setPathInfo($pathInfo);
        $request->headers->set('X-Http-Method-Override', $verb);

        return $request;
    }

    /**
     * @param list<string> $keys
     */
    private function specText(array $keys): string
    {
        $text = $this->dig($this->spec(), $keys, 'web/openapi.yaml has ' . implode('.', $keys) . '.');
        $this->assertIsString($text);

        return $text;
    }

    /**
     * The examples of the refusals of the content endpoint by status:
     * those of the named responses it refers to and its own.
     *
     * @return array<int, array<string, mixed>>
     */
    private function refusalExamples(): array
    {
        $responses = $this->dig($this->spec(), ['paths', self::CONTENT, 'get', 'responses'], 'the content endpoint has responses');
        $this->assertIsArray($responses);
        $examples = [];
        foreach (array_unique(ProjectFile::STATUSES) as $status) {
            if ($status === 200) {
                continue;
            }
            $response = $responses[(string)$status] ?? null;
            $this->assertIsArray($response, (string)$status);
            $ref = $response['$ref'] ?? null;
            if (is_string($ref)) {
                $response = $this->dig($this->spec(), ['components', 'responses', substr($ref, strlen('#/components/responses/'))], $ref);
                $this->assertIsArray($response);
            }
            $found = $response['content']['application/json']['examples'] ?? [];
            $this->assertIsArray($found);
            $refusals = [];
            foreach ($found as $name => $example) {
                $this->assertIsArray($example);
                $value = $example['value'] ?? null;
                if (is_array($value) && is_array($value['error'] ?? null) && isset($value['error']['outcome'])) {
                    $refusals["{$status} {$name}"] = $value;
                }
            }
            $this->assertNotSame([], $refusals, "the {$status} of the content endpoint has an example of a refusal");
            $examples[$status] = $refusals;
        }

        return $examples;
    }

    /**
     * The reasons the reader gives for $outcome, with the numbers it
     * names.
     *
     * @return list<string>
     */
    private static function reasonsOf(string $outcome): array
    {
        return match ($outcome) {
            ProjectFile::OUTCOME_INVALID_PATH => [
                ProjectFile::PATH_NOT_TEXT, ProjectFile::PATH_EMPTY, sprintf(ProjectFile::PATH_TOO_LONG, ProjectFile::MAX_PATH_BYTES),
                ProjectFile::PATH_CONTROL_CHARACTER, ProjectFile::PATH_PARENT_SEGMENT,
            ],
            ProjectFile::OUTCOME_HIDDEN_PATH => [ProjectFile::HIDDEN_NAME],
            ProjectFile::OUTCOME_OUTSIDE => [ProjectFile::LEAVES_CHECKOUT],
            ProjectFile::OUTCOME_PASSWORD_SOURCE => [ProjectFile::PASSWORD_SOURCE],
            ProjectFile::OUTCOME_NOT_FOUND => [ProjectFile::FILE_NOT_FOUND],
            ProjectFile::OUTCOME_NOT_A_FILE => [ProjectFile::NOT_REGULAR_FILE],
            ProjectFile::OUTCOME_UNREADABLE => [ProjectFile::FILE_UNREADABLE],
            ProjectFile::OUTCOME_TOO_LARGE => [sprintf(ProjectFile::FILE_TOO_LARGE, 2097152, ProjectFile::MAX_BYTES)],
            ProjectFile::OUTCOME_BINARY => [sprintf(ProjectFile::BINARY_FILE, ProjectFile::BINARY_PROBE_BYTES)],
            ProjectFile::OUTCOME_NOT_SYNCED => [ProjectFile::MANUAL_PROJECT, ProjectFile::NO_CHECKOUT],
            ProjectFile::OUTCOME_SYNCING => [ProjectFile::SYNC_RUNNING, ProjectFile::CHECKOUT_CHANGED],
            ProjectFile::OUTCOME_CFG_UNREADABLE => [ProjectFile::CFG_UNREADABLE],
            default => [],
        };
    }
}
