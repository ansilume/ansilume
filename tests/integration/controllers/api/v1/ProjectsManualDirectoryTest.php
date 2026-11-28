<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\v1;

use app\components\ProjectCheckout;
use app\controllers\api\v1\ProjectsController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\Project;
use app\models\User;
use app\services\ProjectService;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use yii\base\Module;
use yii\web\Request;

/**
 * PUT /api/v1/projects/{id} of a manual project whose directory, stored
 * before the rule, lies inside the checkout of another project
 * (ProjectCheckout::OTHER_CHECKOUT) or holds the checkouts of all projects
 * (ProjectCheckout::HOLDS_CHECKOUTS): every save validates the directory
 * (Project's rule of local_path), so the API answers 422 with the reason, a
 * rename included, and saves and audits nothing, whoever calls it; the
 * API sets no directory, so an administrator sets another one in the web
 * UI first. The spec names the case under the PUT, with an example.
 *
 * regression (finding 3 of the review of the manual-directory rule): the
 * rule added this 422 to the API, and neither the spec nor a test named it.
 */
class ProjectsManualDirectoryTest extends WebControllerTestCase
{
    use OpenApiSchemaAssertions;
    use OpenApiWorkflowAssertions;
    use RestoresComponents;
    use TeamScopeFixtures;

    private const PROJECT = '/api/v1/projects/{id}';

    protected function setUp(): void
    {
        parent::setUp();
        // A saved git project would queue a sync: not here.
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

    /**
     * regression: a rename of a manual project whose directory is the
     * checkout of another project answers the rule's 422, for an operator
     * and for an admin alike; nothing is saved or audited.
     */
    public function testRegressionARenameOfAManualProjectInsideAnotherCheckoutAnswers422(): void
    {
        $other = $this->createProject((int)$this->createUser('manual-api-other')->id);
        $manual = $this->manualProject($this->projects()->localPath($other) . '/roles');

        foreach (['operator', 'admin'] as $role) {
            $this->authenticate($this->createUserWithRole('manual-api-' . $role, $role));
            $this->setBody(['name' => 'renamed-by-' . $role]);

            $answer = $this->callApi('update', ['id' => $manual->id]);

            $this->assertSame(422, \Yii::$app->response->statusCode, $role);
            $this->assertSame(['error' => ['message' => ProjectCheckout::OTHER_CHECKOUT]], $answer, $role);
        }
        $this->assertNothingSaved($manual);
    }

    /**
     * regression (finding 1): so does a manual project whose directory is
     * the workspace or a directory above it.
     */
    public function testRegressionARenameOfAManualProjectThatHoldsTheCheckoutsAnswers422(): void
    {
        $this->authenticate($this->createUserWithRole('manual-api-holder', 'admin'));
        foreach ([$this->projects()->workspace(), '@runtime', '/'] as $directory) {
            $manual = $this->manualProject($directory);
            $this->setBody(['name' => 'renamed-holder', 'description' => 'changed']);

            $answer = $this->callApi('update', ['id' => $manual->id]);

            $this->assertSame(422, \Yii::$app->response->statusCode, $directory);
            $this->assertSame(['error' => ['message' => ProjectCheckout::HOLDS_CHECKOUTS]], $answer, $directory);
            $this->assertNothingSaved($manual);
        }
    }

    /**
     * An admin who makes a git project manual keeps its stored directory as
     * the manual project's: one inside the checkout of another project,
     * which a crafted form stored before the fix, answers the 422, and the
     * project stays a git project.
     */
    public function testMakingAGitProjectWithAnotherCheckoutAsItsDirectoryManualAnswers422(): void
    {
        $other = $this->createProject((int)$this->createUser('manual-api-git-other')->id);
        $git = $this->createProject((int)$this->createUser('manual-api-git-owner')->id);
        $git->scm_type = Project::SCM_TYPE_GIT;
        $git->scm_url = 'https://git.example.com/org/playbooks.git';
        $git->local_path = $this->projects()->localPath($other);
        $git->save(false);
        $this->authenticate($this->createUserWithRole('manual-api-git-admin', 'admin'));
        $this->setBody(['scm_type' => Project::SCM_TYPE_MANUAL]);

        $answer = $this->callApi('update', ['id' => $git->id]);

        $this->assertSame(422, \Yii::$app->response->statusCode);
        $this->assertSame(['error' => ['message' => ProjectCheckout::OTHER_CHECKOUT]], $answer);
        $stored = Project::findOne($git->id);
        $this->assertInstanceOf(Project::class, $stored);
        $this->assertSame(Project::SCM_TYPE_GIT, $stored->scm_type, 'nothing is saved');
    }

    /**
     * The control: a manual project of its own directory is renamed.
     */
    public function testARenameOfAManualProjectElsewhereIsSaved(): void
    {
        $manual = $this->manualProject('/opt/playbooks/manual-api-elsewhere');
        $this->authenticate($this->createUserWithRole('manual-api-renamer', 'operator'));
        $this->setBody(['name' => 'renamed-elsewhere']);

        $this->callApi('update', ['id' => $manual->id]);

        $this->assertSame(200, \Yii::$app->response->statusCode);
        $stored = Project::findOne($manual->id);
        $this->assertInstanceOf(Project::class, $stored);
        $this->assertSame('renamed-elsewhere', $stored->name);
    }

    /**
     * The PUT of the spec names the 422 of such a directory, both reasons
     * and an example; its 422 is ProjectRejected.
     */
    public function testTheSpecNamesThe422OfTheDirectory(): void
    {
        $put = $this->specText(['paths', self::PROJECT, 'put', 'description']);

        $this->assertStringContainsString('is refused on every `PUT`, a rename included, with 422 and nothing saved', $put);
        $this->assertStringContainsString('`' . ProjectCheckout::OTHER_CHECKOUT . '`', $put);
        $this->assertStringContainsString('`' . ProjectCheckout::HOLDS_CHECKOUTS . '`', $put);
        $this->assertStringContainsString(
            '`{"name": "web"}` for a manual project whose directory is `/var/www/runtime/projects/3`, the checkout of project 3, answers '
            . '`{"error": {"message": "' . ProjectCheckout::OTHER_CHECKOUT . '"}}`.',
            $put
        );
        $this->assertSame('#/components/responses/ProjectRejected', $this->specAt(['paths', self::PROJECT, 'put', 'responses', '422', '$ref']));
    }

    /**
     * A manual project of no team whose directory is $directory, stored as
     * a save before the rule stored it.
     */
    private function manualProject(string $directory): Project
    {
        $project = $this->createProject((int)$this->createUser('manual-api-owner')->id);
        $project->local_path = $directory;
        $project->save(false);

        return $project;
    }

    private function assertNothingSaved(Project $project): void
    {
        $stored = Project::findOne($project->id);
        $this->assertInstanceOf(Project::class, $stored);
        $this->assertSame($project->name, $stored->name, 'nothing is saved');
        $this->assertSame($project->description, $stored->description, 'nothing is saved');
        $this->assertSame($project->local_path, $stored->local_path);
        $this->assertFalse(AuditLog::find()->where(['action' => AuditLog::ACTION_PROJECT_UPDATED, 'object_id' => $project->id])->exists(), 'nothing is audited');
    }

    private function projects(): ProjectService
    {
        /** @var ProjectService $projects */
        $projects = \Yii::$app->get('projectService');

        return $projects;
    }

    private function authenticate(User $user): void
    {
        ['raw' => $raw] = ApiToken::generate((int)$user->id, 'manual-api-token');
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $raw);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function setBody(array $body): void
    {
        $request = \Yii::$app->request;
        $this->assertInstanceOf(Request::class, $request);
        $request->setBodyParams($body);
    }

    /**
     * The action of the API controller, through its filters, as the caller
     * of the bearer token.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    private function callApi(string $action, array $params = []): array
    {
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);
        \Yii::$app->response->statusCode = 200;
        $result = (new ProjectsController('api/v1/projects', $app))->runAction($action, $params);
        $this->assertIsArray($result);

        return $result;
    }
}
