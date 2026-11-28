<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\controllers\api\v1\ProjectsController;
use app\controllers\ProjectController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\Project;
use app\models\User;
use app\services\LocalPathPolicy;
use app\services\ProjectService;
use app\tests\integration\controllers\RendersRealViews;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use yii\base\Module;
use yii\helpers\Html;

/**
 * Only users with project.local-path (the admin role, and superadmins) set
 * the server directory of a manual project: they make a project manual, or
 * change the directory of any project. Everyone else who may change the
 * project keeps changing the rest of it. The web form disables the field
 * for them and shows the refusal as the field's error; the API answers 403.
 *
 * regression (the manual-project directory gap): an operator created a
 * manual project, which no team has and so every signed-in user may see,
 * whose directory was the checkout of another team's project, and read that
 * checkout through the project page and Parse Inventory.
 */
class LocalPathPolicyTest extends WebControllerTestCase
{
    use RendersRealViews;
    use RestoresComponents;
    use TeamScopeFixtures;

    private const DIRECTORY = '/opt/playbooks/local-path-policy';

    private const OTHER_DIRECTORY = '/opt/playbooks/local-path-policy-other';

    /** @var array<string, mixed> the params of the view the last web action rendered */
    private array $rendered = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A saved git project queues a sync: not here.
        $this->swapComponent('projectService', new class () extends ProjectService {
            public function queueSync(Project $project): void
            {
            }
        });
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        parent::tearDown();
    }

    public function testMakingAGitProjectManualIsRefused(): void
    {
        $project = $this->storedProject(Project::SCM_TYPE_GIT, '/var/www/runtime/projects/1');
        $project->scm_type = Project::SCM_TYPE_MANUAL;

        $this->assertSame(LocalPathPolicy::REFUSED, (new LocalPathPolicy())->refusal($project, false));
        $this->assertNull((new LocalPathPolicy())->refusal($project, true));
    }

    public function testCreatingAManualProjectIsRefused(): void
    {
        foreach ([null, self::DIRECTORY] as $directory) {
            $project = new Project(['name' => 'new-manual', 'scm_type' => Project::SCM_TYPE_MANUAL, 'local_path' => $directory]);

            $this->assertSame(LocalPathPolicy::REFUSED, (new LocalPathPolicy())->refusal($project, false), var_export($directory, true));
            $this->assertNull((new LocalPathPolicy())->refusal($project, true), var_export($directory, true));
        }
    }

    public function testChangingTheDirectoryOfAManualProjectIsRefused(): void
    {
        // A list, as a crafted form sends Project[local_path][]=..., is never the stored directory.
        foreach ([self::OTHER_DIRECTORY, null, [self::DIRECTORY]] as $directory) {
            $project = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
            $project->setAttribute('local_path', $directory);

            $this->assertSame(LocalPathPolicy::REFUSED, (new LocalPathPolicy())->refusal($project, false), var_export($directory, true));
            $this->assertNull((new LocalPathPolicy())->refusal($project, true), var_export($directory, true));
        }
    }

    /**
     * The directory sent as stored is no change; neither is '' for none.
     */
    public function testSavingAManualProjectsNameOnlyIsNotRefused(): void
    {
        $project = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
        $project->name = 'renamed';
        $project->local_path = self::DIRECTORY;
        $this->assertNull((new LocalPathPolicy())->refusal($project, false));

        $none = $this->storedProject(Project::SCM_TYPE_MANUAL, null);
        $none->local_path = '';
        $this->assertNull((new LocalPathPolicy())->refusal($none, false));
    }

    /**
     * Git projects read their checkout, never a directory of their own:
     * creating one without a directory, making a manual project a git
     * project and saving one as stored is no matter of the rule.
     */
    public function testGitProjectsAreNotRefused(): void
    {
        $new = new Project(['name' => 'new-git', 'scm_type' => Project::SCM_TYPE_GIT]);
        $this->assertNull((new LocalPathPolicy())->refusal($new, false));

        $manual = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
        $manual->scm_type = Project::SCM_TYPE_GIT;
        $this->assertNull((new LocalPathPolicy())->refusal($manual, false), 'a manual project made a git project');

        $synced = $this->storedProject(Project::SCM_TYPE_GIT, '/var/www/runtime/projects/1');
        $synced->name = 'renamed-git';
        $this->assertNull((new LocalPathPolicy())->refusal($synced, false), 'a git project saved with the directory its sync set');
    }

    /**
     * regression (finding 2 of the review of the manual-directory rule): the
     * rule read the directory of manual projects only, so a crafted
     * Project[local_path] of a git project, which the disabled field does
     * not send, was saved. A git project made manual later keeps it as its
     * directory, and runners ran the project's jobs in it. Only users with
     * project.local-path change the directory of any project.
     */
    public function testRegressionTheDirectoryOfAGitProjectIsChangedOnlyWithThePermission(): void
    {
        $crafted = '/var/www/runtime/projects/3';
        $new = new Project(['name' => 'new-git', 'scm_type' => Project::SCM_TYPE_GIT, 'local_path' => $crafted]);
        $synced = $this->storedProject(Project::SCM_TYPE_GIT, '/var/www/runtime/projects/1');
        $synced->local_path = $crafted;
        $unsynced = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $unsynced->local_path = $crafted;

        foreach (['a new git project' => $new, 'a synced one' => $synced, 'one never synced' => $unsynced] as $case => $project) {
            $this->assertSame(LocalPathPolicy::REFUSED, (new LocalPathPolicy())->refusal($project, false), $case);
            $this->assertNull((new LocalPathPolicy())->refusal($project, true), $case);
        }
    }

    /**
     * regression: the edit form of a git project, crafted by an operator
     * with a directory the disabled field does not send, saved it.
     */
    public function testRegressionTheFormRefusesAnOperatorsDirectoryForAGitProject(): void
    {
        $git = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $this->loginAs($this->createUserWithRole('local-path-git-crafter', 'operator'));
        $this->setPost(['Project' => [
            'name' => 'git-with-a-directory',
            'scm_type' => Project::SCM_TYPE_GIT,
            'scm_url' => 'https://git.example.com/org/playbooks.git',
            'scm_branch' => 'main',
            'local_path' => '/var/www/runtime/projects/3',
        ]]);

        $this->runWeb('update', '/project/update?id=' . $git->id, ['id' => $git->id]);

        $model = $this->rendered['model'] ?? null;
        $this->assertInstanceOf(Project::class, $model, 'the form is shown again');
        $this->assertSame([LocalPathPolicy::REFUSED], $model->getErrors('local_path'));
        $stored = $this->reload($git);
        $this->assertNull($stored->local_path, 'nothing was saved');
        $this->assertNotSame('git-with-a-directory', $stored->name);
        $this->assertFalse(AuditLog::find()->where(['action' => AuditLog::ACTION_PROJECT_UPDATED, 'object_id' => $git->id])->exists());
    }

    public function testTheApiRefusesAnOperatorWhoMakesAProjectManual(): void
    {
        $operator = $this->createUserWithRole('local-path-api-operator', 'operator');
        $project = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $this->authenticate($operator);
        $this->setBody(['scm_type' => Project::SCM_TYPE_MANUAL]);

        $answer = $this->callApi('update', ['id' => $project->id]);

        $this->assertSame(403, \Yii::$app->response->statusCode);
        $this->assertSame(['error' => ['message' => LocalPathPolicy::REFUSED]], $answer);
        $this->assertSame(Project::SCM_TYPE_GIT, $this->reload($project)->scm_type);
        $this->assertFalse(AuditLog::find()->where(['action' => AuditLog::ACTION_PROJECT_UPDATED, 'object_id' => $project->id])->exists());
    }

    public function testTheApiRefusesAnOperatorsNewManualProject(): void
    {
        $this->authenticate($this->createUserWithRole('local-path-api-creator', 'operator'));
        $name = 'local-path-api-manual-' . uniqid('', true);
        $this->setBody(['name' => $name, 'scm_type' => Project::SCM_TYPE_MANUAL]);

        $answer = $this->callApi('create');

        $this->assertSame(403, \Yii::$app->response->statusCode);
        $this->assertSame(['error' => ['message' => LocalPathPolicy::REFUSED]], $answer);
        $this->assertFalse(Project::find()->where(['name' => $name])->exists());
    }

    public function testTheApiLetsAnOperatorRenameAManualProjectAndAnAdminMakeOne(): void
    {
        $project = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
        $this->authenticate($this->createUserWithRole('local-path-api-renamer', 'operator'));
        $this->setBody(['name' => 'renamed-by-an-operator']);
        $this->callApi('update', ['id' => $project->id]);
        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertSame('renamed-by-an-operator', $this->reload($project)->name);

        $git = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $this->authenticate($this->createUserWithRole('local-path-api-admin', 'admin'));
        $this->setBody(['scm_type' => Project::SCM_TYPE_MANUAL]);
        $this->callApi('update', ['id' => $git->id]);
        $this->assertSame(200, \Yii::$app->response->statusCode);
        $this->assertSame(Project::SCM_TYPE_MANUAL, $this->reload($git)->scm_type);
    }

    /**
     * The form disables the directory field, which the browser then does
     * not send, for users without project.local-path, and says why.
     */
    public function testTheFormDisablesTheDirectoryForWhoMayNotSetIt(): void
    {
        $this->loginAs($this->createUserWithRole('local-path-form-operator', 'operator'));
        $page = $this->runWeb('create', '/project/create', []);
        $this->assertMatchesRegularExpression('/<input[^>]*id="project-local_path"[^>]*disabled/', $page);
        $this->assertStringContainsString('<div class="hint-block">' . Html::encode(LocalPathPolicy::REFUSED) . '</div>', $page);
        $this->assertFalse($this->rendered['maySetDirectory']);

        $this->loginAs($this->createUserWithRole('local-path-form-admin', 'admin'));
        $page = $this->runWeb('create', '/project/create', []);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="project-local_path"[^>]*disabled/', $page);
        $this->assertStringNotContainsString(Html::encode(LocalPathPolicy::REFUSED), $page);
        $this->assertTrue($this->rendered['maySetDirectory']);
    }

    /**
     * regression (final review: the form offered Manual (no SCM) to users
     * who may not set a directory, a choice always refused after the
     * submit): without project.local-path the Type select has no Manual,
     * but the edit form of an existing manual project keeps it, so its save
     * keeps its type; admins and superadmins get it, with the rule of the
     * directory as the field's hint.
     */
    public function testRegressionTheFormOffersManualOnlyToWhoMaySetTheDirectory(): void
    {
        $manual = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
        $git = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $superadmin = $this->createUser('local-path-options-superadmin');
        $superadmin->is_superadmin = true;
        $superadmin->save(false);
        $both = [Project::SCM_TYPE_GIT => false, Project::SCM_TYPE_MANUAL => false];

        $this->loginAs($this->createUserWithRole('local-path-options-operator', 'operator'));
        $this->assertSame([Project::SCM_TYPE_GIT => true], self::typeOptions($this->runWeb('create', '/project/create', [])), 'operator, new project');
        $this->assertSame([Project::SCM_TYPE_GIT => true], self::typeOptions($this->runWeb('update', '/project/update?id=' . $git->id, ['id' => $git->id])), 'operator, git project');
        $page = $this->runWeb('update', '/project/update?id=' . $manual->id, ['id' => $manual->id]);
        $this->assertSame([Project::SCM_TYPE_GIT => false, Project::SCM_TYPE_MANUAL => true], self::typeOptions($page), 'operator, manual project');
        $this->assertStringNotContainsString(Html::encode(ProjectController::LOCAL_PATH_HINT), $page);

        foreach (['admin' => $this->createUserWithRole('local-path-options-admin', 'admin'), 'superadmin' => $superadmin] as $who => $user) {
            $this->loginAs($user);
            $page = $this->runWeb('create', '/project/create', []);
            $this->assertSame([Project::SCM_TYPE_GIT => true] + $both, self::typeOptions($page), "{$who}, new project");
            $this->assertStringContainsString('<div class="hint-block">' . Html::encode(ProjectController::LOCAL_PATH_HINT) . '</div>', $page, $who);
            $this->assertSame([Project::SCM_TYPE_GIT => true] + $both, self::typeOptions($this->runWeb('update', '/project/update?id=' . $git->id, ['id' => $git->id])), "{$who}, git project");
        }
        $this->assertStringContainsString('outside the checkouts of other projects (runtime/projects/<ID>)', ProjectController::LOCAL_PATH_HINT);
        $this->assertStringContainsString('mounted into the app and the queue-worker', ProjectController::LOCAL_PATH_HINT);
    }

    /**
     * The edit form of a manual project, sent by an operator: the disabled
     * directory field is not sent, so the directory stays, and the rest is
     * saved.
     */
    public function testAnOperatorRenamesAManualProjectInTheForm(): void
    {
        $project = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
        $this->loginAs($this->createUserWithRole('local-path-form-renamer', 'operator'));
        $this->setPost(['Project' => ['name' => 'renamed-in-the-form', 'scm_type' => Project::SCM_TYPE_MANUAL]]);

        $this->runWeb('update', '/project/update?id=' . $project->id, ['id' => $project->id]);

        $stored = $this->reload($project);
        $this->assertSame('renamed-in-the-form', $stored->name);
        $this->assertSame(self::DIRECTORY, $stored->local_path);
    }

    /**
     * regression: the form took the directory an operator sent, and a
     * switch to Manual (no SCM).
     */
    public function testRegressionTheFormRefusesAnOperatorsDirectoryAsTheFieldsError(): void
    {
        $manual = $this->storedProject(Project::SCM_TYPE_MANUAL, self::DIRECTORY);
        $git = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $this->loginAs($this->createUserWithRole('local-path-form-changer', 'operator'));
        $posts = [
            [$manual, ['name' => 'moved', 'scm_type' => Project::SCM_TYPE_MANUAL, 'local_path' => self::OTHER_DIRECTORY]],
            [$git, ['name' => 'made-manual', 'scm_type' => Project::SCM_TYPE_MANUAL]],
        ];

        foreach ($posts as [$project, $fields]) {
            $this->setPost(['Project' => $fields]);
            $page = $this->runWeb('update', '/project/update?id=' . $project->id, ['id' => $project->id]);

            $model = $this->rendered['model'];
            $this->assertInstanceOf(Project::class, $model);
            $this->assertSame([LocalPathPolicy::REFUSED], $model->getErrors('local_path'), $fields['name']);
            $this->assertMatchesRegularExpression('/<input[^>]*id="project-local_path"[^>]*aria-invalid="true"/', $page, $fields['name']);
            $this->assertStringContainsString('<div class="help-block">' . Html::encode(LocalPathPolicy::REFUSED) . '</div>', $page, $fields['name']);
            $stored = $this->reload($project);
            $this->assertNotSame($fields['name'], $stored->name, 'nothing was saved: ' . $fields['name']);
        }
        $this->assertSame(self::DIRECTORY, $this->reload($manual)->local_path);
        $this->assertSame(Project::SCM_TYPE_GIT, $this->reload($git)->scm_type);
    }

    /**
     * A superadmin holds every permission, project.local-path included,
     * without a role.
     */
    public function testASuperadminSetsTheDirectoryInTheForm(): void
    {
        $superadmin = $this->createUser('local-path-superadmin');
        $superadmin->is_superadmin = true;
        $superadmin->save(false);
        $project = $this->storedProject(Project::SCM_TYPE_GIT, null);
        $this->loginAs($superadmin);
        $this->setPost(['Project' => ['name' => 'made-manual-by-a-superadmin', 'scm_type' => Project::SCM_TYPE_MANUAL, 'local_path' => self::DIRECTORY]]);

        $this->runWeb('update', '/project/update?id=' . $project->id, ['id' => $project->id]);

        $stored = $this->reload($project);
        $this->assertSame(Project::SCM_TYPE_MANUAL, $stored->scm_type);
        $this->assertSame(self::DIRECTORY, $stored->local_path);
    }

    /**
     * The API spec names the permission and the refusal of POST and PUT.
     */
    public function testTheApiSpecNamesTheRefusal(): void
    {
        $spec = (string)file_get_contents(dirname(__DIR__, 3) . '/web/openapi.yaml');

        $this->assertStringContainsString('`project.local-path`', $spec);
        $this->assertStringContainsString(LocalPathPolicy::REFUSED, $spec);
    }

    private function storedProject(string $scmType, ?string $directory): Project
    {
        $project = $this->createProject((int)$this->createUser('local-path-owner')->id);
        $project->scm_type = $scmType;
        $project->scm_url = $scmType === Project::SCM_TYPE_GIT ? 'https://git.example.com/org/playbooks.git' : null;
        $project->local_path = $directory;
        $project->save(false);

        return $this->reload($project);
    }

    private function reload(Project $project): Project
    {
        $stored = Project::findOne($project->id);
        $this->assertInstanceOf(Project::class, $stored);

        return $stored;
    }

    private function authenticate(User $user): void
    {
        ['raw' => $raw] = ApiToken::generate((int)$user->id, 'local-path-token');
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $raw);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function setBody(array $body): void
    {
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->setBodyParams($body);
    }

    /**
     * Runs the API action through its authentication and access rules.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    private function callApi(string $action, array $params = []): array
    {
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $result = (new ProjectsController('api/v1/projects', $app))->runAction($action, $params);
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * The options of the form's Type select, by value, each with whether it
     * is selected.
     *
     * @return array<string, bool>
     */
    private static function typeOptions(string $page): array
    {
        self::assertSame(1, preg_match('/<select[^>]*id="project-scm_type"[^>]*>(.*?)<\/select>/s', $page, $select), 'the form has the Type select');
        preg_match_all('/<option value="([^"]*)"( selected)?>/', $select[1] ?? '', $options, PREG_SET_ORDER);
        $types = [];
        foreach ($options as $option) {
            $types[$option[1]] = ($option[2] ?? '') !== '';
        }

        return $types;
    }

    /**
     * Runs the action of ProjectController through its filters, as the
     * signed-in user, with the real views (without the layout); keeps the
     * params of the view it rendered. A redirect (a save) answers ''.
     *
     * @param array<string, mixed> $params
     */
    private function runWeb(string $action, string $url, array $params): string
    {
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        $ctrl = new class ('project', $app) extends ProjectController {
            /** @var array<string, mixed> */
            public array $params = [];

            public function render($view, $params = []): string
            {
                $this->params = $params;

                return $this->renderPartial($view, $params);
            }
        };
        $result = $this->withRealViews($ctrl, $url, static fn (): mixed => $ctrl->runAction($action, $params));
        $this->rendered = $ctrl->params;

        return is_string($result) ? $result : '';
    }
}
