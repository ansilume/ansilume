<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\components\ProjectCheckout;
use app\controllers\InventoryController;
use app\controllers\ProjectController;
use app\controllers\ProjectVaultController;
use app\models\Inventory;
use app\models\Project;
use app\models\ProjectVaultEntry;
use app\models\TeamProject;
use app\models\User;
use app\services\AnsibleInventoryRunner;
use app\services\LintService;
use app\services\LocalPathPolicy;
use app\services\ProjectAccessChecker;
use app\services\ProjectService;
use app\tests\integration\RecordingQueue;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use yii\base\Module;
use yii\helpers\Html;
use yii\web\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The directory of a manual project (local_path) is read by the project
 * page (playbooks and tree), by Parse Inventory of its file inventories, by
 * the vault scan (Rescan, and the save of a manual project) and by lint
 * (Run Lint). It must not lie inside the checkout of another project
 * (ProjectService::localPath(), runtime/projects/<id>): that checkout
 * belongs to the teams of the other project.
 *
 * regression (the manual-project directory gap): an operator who is no
 * member of team A pointed a manual project at the checkout of team A's git
 * project and read it, the tree on the project page, the hosts of a file
 * inventory with the group_vars next to them, the vault files a rescan
 * found there and the result of ansible-lint run in it.
 */
class ManualProjectDirectoryTest extends WebControllerTestCase
{
    use RendersRealViews;
    use RestoresComponents;
    use TeamScopeFixtures;

    /** What team A's checkout keeps in group_vars/all.yml; a test value, not a secret. */
    private const MARKER = 'E2E-OTHER-TEAM-MARKER';

    /**
     * The entries of team A's checkout. hosts.yml is an inventory of one
     * host, which ansible-inventory gives the variables of the
     * group_vars/all.yml next to it: a parse of group_vars/all.yml itself
     * yields nothing ("Skipping 'secret' as this is not a valid group
     * definition"), so the parse reads the file through hosts.yml.
     */
    private const CHECKOUT_FILES = [
        'group_vars/all.yml' => 'secret: ' . self::MARKER . "\n",
        'hosts.yml' => "all:\n  hosts:\n    web1.example.com:\n",
    ];

    /** A whole-file vault in team A's checkout, which the vault scan lists by its path. */
    private const VAULT_FILE = 'team-a-vault.yml';

    /** Its content: the dummy vault of the vault tests (tests/fixtures/vault/README.md). */
    private const VAULT_FIXTURE = __DIR__ . '/../../fixtures/vault/file-1.1.yml';

    /** The checkout of team A's project, made by the test and removed after it; null: none made. */
    private ?string $checkout = null;

    /** @var list<string> directories outside the workspace that the test made, removed after it */
    private array $directories = [];

    /** The queue that Run Lint pushes to; run() runs its jobs as the queue-worker does. */
    private RecordingQueue $lintQueue;

    protected function setUp(): void
    {
        parent::setUp();
        // The lint service of config/test.php, with a queue whose jobs the test runs.
        $this->lintQueue = new RecordingQueue();
        $this->swapComponent('lintService', new LintService(['queue' => $this->lintQueue]));
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        if ($this->checkout !== null) {
            self::removeTree($this->checkout);
            $this->checkout = null;
        }
        foreach ($this->directories as $directory) {
            self::removeTree($directory);
        }
        $this->directories = [];
        parent::tearDown();
    }

    /**
     * regression: the operator's New Project form created a manual project
     * whose directory is the checkout of team A's project. Only admins set
     * the directory of a manual project (LocalPathPolicy), and the form
     * says so under the field.
     */
    public function testRegressionAnOperatorCannotPointAManualProjectAtAnotherProjectsCheckout(): void
    {
        ['operator' => $operator, 'checkout' => $checkout] = $this->otherTeamsCheckout();
        $this->loginAs($operator);
        $name = 'manual-in-other-checkout-' . uniqid('', true);

        $page = $this->postNewManualProject($name, $checkout);

        $this->assertFalse(Project::find()->where(['name' => $name])->exists(), 'no project is created in the checkout of another project');
        $this->assertFalse(Project::find()->where(['local_path' => $checkout])->exists(), 'no project has the checkout of another project as its directory');
        $this->assertStringContainsString($this->fieldError(LocalPathPolicy::REFUSED), $page, 'the form says why under the directory field');
    }

    /**
     * The rule holds for everyone: an admin, who may set the directory of a
     * manual project, sets none inside the checkout of another project.
     */
    public function testAnAdminCannotPointAManualProjectAtAnotherProjectsCheckoutEither(): void
    {
        ['checkout' => $checkout] = $this->otherTeamsCheckout();
        $this->loginAs($this->createUserWithRole('manual-dir-admin-creator', 'admin'));
        $name = 'manual-in-other-checkout-' . uniqid('', true);

        $page = $this->postNewManualProject($name, $checkout);

        $this->assertFalse(Project::find()->where(['name' => $name])->exists(), 'no project is created in the checkout of another project');
        $this->assertFalse(Project::find()->where(['local_path' => $checkout])->exists(), 'no project has the checkout of another project as its directory');
        $this->assertStringContainsString($this->fieldError(ProjectCheckout::OTHER_CHECKOUT), $page, 'the form says why under the directory field');
    }

    /**
     * regression (finding 1 of the review of the manual-directory rule): the
     * workspace itself, or a directory above it, holds every checkout, and
     * an admin's New Project form took it as a manual project's directory.
     */
    public function testRegressionNobodyPointsAManualProjectAtTheWorkspaceOrADirectoryAboveIt(): void
    {
        /** @var ProjectService $projects */
        $projects = \Yii::$app->get('projectService');
        $this->loginAs($this->createUserWithRole('manual-dir-admin-workspace', 'admin'));

        foreach ([$projects->workspace(), dirname($projects->workspace()), '@runtime'] as $directory) {
            $name = 'manual-holding-checkouts-' . uniqid('', true);

            $page = $this->postNewManualProject($name, $directory);

            $this->assertFalse(Project::find()->where(['name' => $name])->exists(), "no project is created in {$directory}");
            $this->assertStringContainsString($this->fieldError(ProjectCheckout::HOLDS_CHECKOUTS), $page, "the form says why under the directory field: {$directory}");
        }
    }

    /**
     * The directories of a manual project, stored before the fix, that hold
     * the checkout of team A's project: the workspace itself and @runtime
     * above it, each with the source path of a file inventory that reaches
     * the checkout's hosts.yml from there.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function holdingDirectoryProvider(): array
    {
        return [
            'the workspace' => ['', '%d/hosts.yml'],
            '@runtime, above it' => ['@runtime', 'projects/%d/hosts.yml'],
        ];
    }

    /**
     * regression (finding 1 of the review of the manual-directory rule): a
     * manual project whose directory held the workspace listed every
     * checkout in its tree, and Rescan scanned them all and kept the vault
     * files it found there. Its page now shows no files and says why, and
     * Rescan scans nothing.
     */
    public function testRegressionAManualProjectThatHoldsTheCheckoutsShowsAndScansNothing(): void
    {
        ['operator' => $operator, 'project' => $other] = $this->otherTeamsCheckout();
        $this->loginAs($operator);

        foreach (self::holdingDirectoryProvider() as $case => [$directory]) {
            $manual = $this->manualProjectIn($this->holdingDirectory($directory), (int)$operator->id);

            $page = $this->openProjectPage($manual);
            $shown = self::filesShown($page);
            foreach ([(string)$other->id, 'group_vars', 'hosts.yml', self::VAULT_FILE] as $entry) {
                $this->assertStringNotContainsString($entry, $shown, "{$case}: the project page shows no entry of the checkouts: {$entry}");
            }
            $this->assertStringContainsString('data-testid="project-unreadable">' . Html::encode(ProjectCheckout::HOLDS_CHECKOUTS) . '<', $page, "{$case}: the page says why it shows no files");

            $this->rescanVault($manual);
            $stored = Project::findOne($manual->id);
            $this->assertInstanceOf(Project::class, $stored);
            $this->assertSame(ProjectCheckout::HOLDS_CHECKOUTS, $stored->vault_scan_error, "{$case}: the rescan says why it scanned nothing");
            $this->assertSame([], ProjectVaultEntry::find()->select('path')->where(['project_id' => $manual->id])->column(), "{$case}: and keeps no vault file of a checkout");
        }
    }

    /**
     * regression (finding 1 of the review of the manual-directory rule):
     * Parse Inventory of a file inventory of such a project, with the source
     * path of team A's hosts.yml from there, passed the containment check
     * and answered the host with the variables of team A's group_vars.
     */
    #[DataProvider('holdingDirectoryProvider')]
    public function testRegressionParseInventoryOfAManualProjectThatHoldsTheCheckoutsReadsNothing(string $directory, string $sourcePath): void
    {
        if (!(new AnsibleInventoryRunner())->isAvailable()) {
            $this->markTestSkipped('ansible-inventory is not installed: Parse Inventory would read nothing anyway.');
        }
        ['operator' => $operator, 'project' => $other] = $this->otherTeamsCheckout();
        $manual = $this->manualProjectIn($this->holdingDirectory($directory), (int)$operator->id);
        $inventory = $this->fileInventory($manual, sprintf($sourcePath, (int)$other->id), (int)$operator->id);
        $this->loginAs($operator);

        $parsed = $this->parseInventory($inventory);

        $this->assertStringNotContainsString(self::MARKER, (string)json_encode($parsed), 'Parse Inventory answers nothing of the checkouts');
        $this->assertStringContainsString(ProjectCheckout::HOLDS_CHECKOUTS, (string)json_encode($parsed), 'and says why');
        $inventory->refresh();
        $this->assertStringNotContainsString(self::MARKER, (string)$inventory->parsed_hosts . (string)$inventory->parsed_error, 'nor keeps it for the inventory page');
    }

    /**
     * regression: the page listed the checkout of team A's project in its
     * tree, and Parse Inventory answered (and kept) the host with the
     * variables of the checkout's group_vars/all.yml.
     */
    public function testRegressionAnExistingManualProjectInsideAnotherCheckoutReadsNothing(): void
    {
        if (!(new AnsibleInventoryRunner())->isAvailable()) {
            $this->markTestSkipped('ansible-inventory is not installed: Parse Inventory would read nothing anyway.');
        }
        ['operator' => $operator, 'checkout' => $checkout] = $this->otherTeamsCheckout();
        $manual = $this->manualProjectIn($checkout, (int)$operator->id);
        $inventory = $this->fileInventory($manual, 'hosts.yml', (int)$operator->id);
        $this->loginAs($operator);

        $page = $this->openProjectPage($manual);
        $shown = self::filesShown($page);
        foreach (['group_vars', 'all.yml', 'hosts.yml', self::VAULT_FILE] as $entry) {
            $this->assertStringNotContainsString($entry, $shown, "the project page shows no entry of the other project's checkout: {$entry}");
        }
        $this->assertStringContainsString('data-testid="project-unreadable">' . Html::encode(ProjectCheckout::OTHER_CHECKOUT) . '<', $page, 'the page says why it shows no files');

        $parsed = $this->parseInventory($inventory);
        $this->assertStringNotContainsString(self::MARKER, (string)json_encode($parsed), 'Parse Inventory answers nothing of the other project\'s checkout');
        $inventory->refresh();
        $this->assertStringNotContainsString(self::MARKER, (string)$inventory->parsed_hosts . (string)$inventory->parsed_error, 'nor keeps it for the inventory page');
    }

    /**
     * The control of the test above: the same files in a directory of the
     * manual project's own are shown in its tree, so what the test reads of
     * the page (filesShown()) would show them.
     */
    public function testTheSameFilesInADirectoryOfItsOwnAreShown(): void
    {
        $operator = $this->createUserWithRole('manual-dir-control', 'operator');
        $directory = sys_get_temp_dir() . '/manual-dir-control-' . bin2hex(random_bytes(6));
        $this->directories[] = $directory;
        foreach (self::CHECKOUT_FILES as $relative => $content) {
            if (!is_dir(dirname($directory . '/' . $relative))) {
                mkdir(dirname($directory . '/' . $relative), 0o755, true);
            }
            file_put_contents($directory . '/' . $relative, $content);
        }
        file_put_contents($directory . '/site.yml', "- hosts: all\n  tasks: []\n");
        $this->loginAs($operator);

        $shown = self::filesShown($this->openProjectPage($this->manualProjectIn($directory, (int)$operator->id)));

        foreach (['group_vars', 'all.yml', 'hosts.yml', 'site.yml'] as $entry) {
            $this->assertStringContainsString($entry, $shown, $entry);
        }
    }

    /**
     * regression: Rescan on the page of such a project (POST
     * project-vault/scan) scanned team A's checkout and kept what it found
     * there on the project, which its page and the API show: how many files
     * it read and the path and fingerprint of each vault file.
     */
    public function testRegressionAVaultRescanOfAManualProjectInsideAnotherCheckoutScansNothing(): void
    {
        ['operator' => $operator, 'checkout' => $checkout] = $this->otherTeamsCheckout();
        $manual = $this->manualProjectIn($checkout, (int)$operator->id);
        $this->loginAs($operator);

        $this->rescanVault($manual);

        $stored = Project::findOne($manual->id);
        $this->assertInstanceOf(Project::class, $stored);
        $summary = json_decode((string)$stored->vault_scan_summary, true);
        $scanned = is_array($summary) ? ($summary['files_scanned'] ?? 0) : 0;
        $this->assertSame(0, $scanned, 'the rescan read no file of the other project\'s checkout: ' . (string)$stored->vault_scan_summary);
        $paths = ProjectVaultEntry::find()->select('path')->where(['project_id' => $manual->id])->column();
        $this->assertSame([], $paths, 'and keeps none of its vault files');
    }

    /**
     * regression: Run Lint on the page of such a project queued a lint run,
     * and the queue-worker ran ansible-lint in team A's checkout: it stored
     * the result on the project and wrote its cache (.ansible) into that
     * checkout.
     */
    public function testRegressionRunLintOfAManualProjectInsideAnotherCheckoutLintsNothing(): void
    {
        if (!self::hasBinary('ansible-lint')) {
            $this->markTestSkipped('ansible-lint is not installed: lint would run nowhere anyway.');
        }
        ['operator' => $operator, 'checkout' => $checkout] = $this->otherTeamsCheckout();
        $manual = $this->manualProjectIn($checkout, (int)$operator->id);
        $this->loginAs($operator);

        $this->setPost([]);
        $this->runProjectAction('lint', '/project/lint?id=' . $manual->id, ['id' => $manual->id]);
        // As the queue-worker runs the LintProjectJob that Run Lint queued.
        $this->lintQueue->run();

        $stored = Project::findOne($manual->id);
        $this->assertInstanceOf(Project::class, $stored);
        $this->assertNull($stored->lint_exit_code, 'ansible-lint did not run in the other project\'s checkout: ' . (string)$stored->lint_output);
        $this->assertDirectoryDoesNotExist($checkout . '/.ansible', 'and wrote nothing into it');
    }

    /**
     * The directory of the provider's case: the workspace itself for '',
     * else $directory as stored.
     */
    private function holdingDirectory(string $directory): string
    {
        /** @var ProjectService $projects */
        $projects = \Yii::$app->get('projectService');

        return $directory === '' ? $projects->workspace() : $directory;
    }

    /**
     * Team A's git project, with its checkout on the server, and an operator
     * who is no member of team A and so may not see that project.
     *
     * @return array{operator: User, checkout: string, project: Project}
     */
    private function otherTeamsCheckout(): array
    {
        $admin = $this->createUserWithRole('manual-dir-admin', 'admin');
        $operator = $this->createUserWithRole('manual-dir-operator', 'operator');
        $project = $this->createProject((int)$admin->id);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/team-a/playbooks.git';
        $project->status = Project::STATUS_SYNCED;
        $project->save(false);
        $teamA = $this->createTeam((int)$admin->id);
        $this->createTeamProject((int)$teamA->id, (int)$project->id, TeamProject::ROLE_OPERATOR);

        /** @var ProjectAccessChecker $checker */
        $checker = \Yii::$app->get('projectAccessChecker');
        $this->assertFalse($checker->canView((int)$operator->id, (int)$project->id), 'the operator may not see the project of team A');

        /** @var ProjectService $projects */
        $projects = \Yii::$app->get('projectService');
        $checkout = $projects->localPath($project);
        // Never remove a directory the test did not make.
        $this->assertDirectoryDoesNotExist($checkout, 'a checkout of an earlier project with this ID is left on the server');
        $this->checkout = $checkout;
        foreach (self::CHECKOUT_FILES as $relative => $content) {
            $path = $checkout . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o755, true);
            }
            file_put_contents($path, $content);
        }
        $this->assertTrue(copy(self::VAULT_FIXTURE, $checkout . '/' . self::VAULT_FILE));

        return ['operator' => $operator, 'checkout' => $checkout, 'project' => $project];
    }

    /**
     * Stored before the fix: a manual project of no team, which every
     * signed-in user may see and operate, whose directory is $checkout.
     */
    private function manualProjectIn(string $checkout, int $createdBy): Project
    {
        $manual = $this->createProject($createdBy);
        $manual->local_path = $checkout;
        $manual->save(false);

        return $manual;
    }

    private function fileInventory(Project $project, string $sourcePath, int $createdBy): Inventory
    {
        $inventory = $this->createInventory($createdBy);
        $inventory->inventory_type = Inventory::TYPE_FILE;
        $inventory->content = null;
        $inventory->source_path = $sourcePath;
        $inventory->project_id = (int)$project->id;
        $inventory->save(false);

        return $inventory;
    }

    /**
     * The New Project form for a manual project in $directory, the hidden
     * Git fields included, as the browser sends it; the page it answers ('' for
     * a redirect after a save).
     */
    private function postNewManualProject(string $name, string $directory): string
    {
        $this->setPost(['Project' => [
            'name' => $name,
            'scm_type' => Project::SCM_TYPE_MANUAL,
            'scm_url' => '',
            'scm_branch' => 'main',
            'scm_credential_id' => '',
            'local_path' => $directory,
            'vault_password_source' => Project::VAULT_SOURCE_ANSILUME,
        ]]);
        $page = $this->runProjectAction('create', '/project/create', []);

        return is_string($page) ? $page : '';
    }

    /** How the form shows $error under a field. */
    private function fieldError(string $error): string
    {
        return '<div class="help-block">' . Html::encode($error) . '</div>';
    }

    /**
     * What the project page shows of the project's files: the text of its
     * tree (data-testid="project-tree") and of its list of detected
     * playbooks (data-testid="project-playbooks"), '' where it shows
     * neither. Static text of the page around them does not count.
     */
    private static function filesShown(string $page): string
    {
        preg_match_all('#<(pre|ul)\b[^>]*data-testid="project-(?:tree|playbooks)"[^>]*>(.*?)</\1>#s', $page, $matches);

        return implode("\n", $matches[2]);
    }

    /** The project page as the signed-in user sees it, through the access filter (without the layout). */
    private function openProjectPage(Project $project): string
    {
        $page = $this->runProjectAction('view', '/project/view?id=' . $project->id, ['id' => $project->id]);
        $this->assertIsString($page);

        return $page;
    }

    /**
     * Parse Inventory (POST /inventory/parse-hosts), through the access and
     * verb filters, as the signed-in user.
     *
     * @return array<mixed>
     */
    private function parseInventory(Inventory $inventory): array
    {
        $this->setPost([]);
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $response = (new InventoryController('inventory', $app))->runAction('parse-hosts', ['id' => $inventory->id]);
        $this->assertInstanceOf(Response::class, $response);
        $this->assertIsArray($response->data);

        return $response->data;
    }

    /**
     * Rescan on the project page (POST /project-vault/scan), through the
     * access and verb filters, as the signed-in user.
     */
    private function rescanVault(Project $project): void
    {
        $this->setPost([]);
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $response = (new ProjectVaultController('project-vault', $app))->runAction('scan', ['id' => $project->id]);
        $this->assertInstanceOf(Response::class, $response);
    }

    /**
     * Runs the action of ProjectController through its filters, as the
     * signed-in user, with the real views (without the layout).
     *
     * @param array<string, mixed> $params
     */
    private function runProjectAction(string $action, string $url, array $params): mixed
    {
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $ctrl = new class ('project', $app) extends ProjectController {
            public function render($view, $params = []): string
            {
                return $this->renderPartial($view, $params);
            }
        };

        return $this->withRealViews($ctrl, $url, static fn (): mixed => $ctrl->runAction($action, $params));
    }

    private static function hasBinary(string $name): bool
    {
        foreach (explode(':', (string)getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable($dir . '/' . $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Never follows symlinks: a link is removed, not the tree it points at.
     */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            self::removeTree($path . '/' . $name);
        }
        rmdir($path);
    }
}
