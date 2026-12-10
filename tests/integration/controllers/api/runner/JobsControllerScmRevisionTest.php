<?php

declare(strict_types=1);

namespace app\tests\integration\controllers\api\runner;

use app\controllers\api\runner\JobsController;
use app\models\Job;
use app\models\JobTask;
use app\models\JobTemplate;
use app\models\Project;
use app\models\Runner;
use app\services\JobCompletionService;
use app\services\RunnerReportNumbers;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\RestoresComponents;
use yii\log\Logger;
use yii\web\JsonParser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * scm_revision of POST /api/runner/v1/jobs/<id>/complete: the commit the
 * runner's checkout of a git project was at when the job ran, which a
 * runner of this release reports with the completion (JobRevision). It is
 * stored in job.scm_revision when it is 40 or 64 lower-case hex digits and
 * the job has none yet. Any other value, a completion without the field
 * (a runner of an older release, a manual project) and a commit reported
 * for a job of a manual project store nothing, and the job completes as it
 * would without it: the field never fails a completion. The bodies are JSON
 * texts that the request's JSON parser decodes, as config/web.php sets it
 * up.
 */
class JobsControllerScmRevisionTest extends WebControllerTestCase
{
    use RestoresComponents;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const OTHER_SHA1 = '1b2e3f4a5c6d7e8f90a1b2c3d4e5f60718293a4b';

    private const SHA256 = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private JobTemplate $template;
    private int $userId;
    private Runner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepComponent('jobCompletionService');
        $this->userId = (int)$this->createUser('runner-revision')->id;
        $group = $this->createRunnerGroup($this->userId);
        $project = $this->createProject($this->userId);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/infra.git';
        $project->save(false);
        $this->template = $this->createJobTemplate(
            (int)$project->id,
            (int)$this->createInventory($this->userId)->id,
            (int)$group->id,
            $this->userId
        );
        $this->runner = $this->createRunner((int)$group->id, $this->userId);
        $token = Runner::generateToken();
        $this->runner->token_hash = $token['hash'];
        $this->runner->save(false);
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $token['raw']);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        parent::tearDown();
    }

    /**
     * The body as a runner of this release sends it, the status the job
     * ends with and the commit stored.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function reportedCommitProvider(): array
    {
        return [
            'a success, SHA-1' => ['{"exit_code": 0, "has_changes": false, "timed_out": false, "scm_revision": "' . self::SHA1 . '"}', Job::STATUS_SUCCEEDED, self::SHA1],
            'a success, SHA-256' => ['{"exit_code": 0, "has_changes": false, "timed_out": false, "scm_revision": "' . self::SHA256 . '"}', Job::STATUS_SUCCEEDED, self::SHA256],
            'a failure of the playbook' => ['{"exit_code": 2, "has_changes": false, "timed_out": false, "scm_revision": "' . self::SHA1 . '"}', Job::STATUS_FAILED, self::SHA1],
            'a failure before the playbook ran (failJob)' => ['{"exit_code": 1, "has_changes": false, "scm_revision": "' . self::SHA1 . '"}', Job::STATUS_FAILED, self::SHA1],
            'a timeout' => ['{"exit_code": -1, "has_changes": false, "timed_out": true, "scm_revision": "' . self::SHA1 . '"}', Job::STATUS_TIMED_OUT, self::SHA1],
        ];
    }

    #[DataProvider('reportedCommitProvider')]
    public function testTheReportedCommitIsStoredWithTheCompletion(string $json, string $endsAs, string $commit): void
    {
        $job = $this->runningJob();

        [$result, $status, $problems] = $this->complete($job, $json);

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'data' => ['status' => $endsAs]], $result);
        $job->refresh();
        $this->assertSame($endsAs, $job->status);
        $this->assertSame($commit, $job->scm_revision);
        $this->assertSame([], $problems);
    }

    /**
     * Regression: a runner of an older release reports no commit; its
     * completion must end the job as before, with none stored.
     */
    public function testRegressionACompletionOfAnOlderRunnerWithoutTheFieldEndsTheJobAsBefore(): void
    {
        $job = $this->runningJob();

        [$result, $status, $problems] = $this->complete($job, '{"exit_code": 0, "has_changes": true, "timed_out": false}');

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'data' => ['status' => Job::STATUS_SUCCEEDED]], $result);
        $job->refresh();
        $this->assertSame(Job::STATUS_SUCCEEDED, $job->status);
        $this->assertSame(1, (int)$job->has_changes);
        $this->assertNull($job->scm_revision);
        $this->assertSame([], $problems);
    }

    /**
     * Regression (review of the job's commit): a commit reported for a job
     * of a manual project, which only a runner of this release leaves out,
     * was stored, and the API showed it. It is ignored, and the job
     * completes as it would without it.
     */
    public function testRegressionACommitReportedForAJobOfAManualProjectIsIgnoredAndTheJobCompletes(): void
    {
        $project = $this->template->project;
        $this->assertNotNull($project);
        $project->scm_type = Project::SCM_TYPE_MANUAL;
        $project->save(false);
        $job = $this->runningJob();

        [$result, $status, $problems] = $this->complete($job, '{"exit_code": 0, "has_changes": false, "timed_out": false, "scm_revision": "' . self::SHA1 . '"}');

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'data' => ['status' => Job::STATUS_SUCCEEDED]], $result);
        $job->refresh();
        $this->assertSame(Job::STATUS_SUCCEEDED, $job->status);
        $this->assertNull($job->scm_revision);
        $this->assertSame([], $problems);
    }

    /**
     * Values of another shape, as JSON texts: none is stored, and the job
     * ends as the exit code says, without a 422 and without a line logged
     * as a failure.
     *
     * @return array<string, array{0: string}>
     */
    public static function otherShapeProvider(): array
    {
        return [
            'null' => ['null'],
            'empty text' => ['""'],
            'upper case' => ['"' . strtoupper(self::SHA1) . '"'],
            '39 hex digits' => ['"' . substr(self::SHA1, 0, 39) . '"'],
            '41 hex digits' => ['"' . self::SHA1 . 'a"'],
            '65 hex digits' => ['"' . self::SHA256 . 'a"'],
            'a trailing line end' => ['"' . self::SHA1 . '\n"'],
            'SHA-256 with a trailing line end, too long for the column' => ['"' . self::SHA256 . '\n"'],
            'a number beyond the int range' => ['1e30'],
            'infinity' => ['1e999'],
            'a whole number' => ['40'],
            'true' => ['true'],
            'an empty list' => ['[]'],
            'a list with a commit' => ['["' . self::SHA1 . '"]'],
            'an object' => ['{}'],
            'markup' => ['"<img src=x onerror=alert(1)>"'],
        ];
    }

    #[DataProvider('otherShapeProvider')]
    public function testAValueOfAnotherShapeStoresNothingAndTheJobCompletes(string $value): void
    {
        $job = $this->runningJob();

        [$result, $status, $problems] = $this->complete($job, '{"exit_code": 0, "has_changes": false, "timed_out": false, "scm_revision": ' . $value . '}');

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'data' => ['status' => Job::STATUS_SUCCEEDED]], $result);
        $job->refresh();
        $this->assertSame(Job::STATUS_SUCCEEDED, $job->status);
        $this->assertSame(0, (int)$job->exit_code);
        $this->assertNull($job->scm_revision);
        $this->assertSame([], $problems);
    }

    /**
     * A second completion of the same job (a retry, or a forged one) changes
     * neither the job's outcome nor the commit stored with the first.
     */
    public function testASecondCompletionDoesNotChangeTheCommit(): void
    {
        $job = $this->runningJob();
        $this->complete($job, '{"exit_code": 0, "scm_revision": "' . self::SHA1 . '"}');

        [$result, $status] = $this->complete($job, '{"exit_code": 2, "scm_revision": "' . self::OTHER_SHA1 . '"}');

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'data' => ['status' => Job::STATUS_SUCCEEDED]], $result);
        $job->refresh();
        $this->assertSame(self::SHA1, $job->scm_revision);
        $this->assertSame(0, (int)$job->exit_code);
    }

    /**
     * A completion whose exit code the runner API refuses writes nothing of
     * the report (RunnerReportNumbers), the commit neither.
     */
    public function testACompletionWithARefusedExitCodeStoresNoCommit(): void
    {
        $job = $this->runningJob();

        [$result, $status] = $this->complete($job, '{"exit_code": 1e30, "scm_revision": "' . self::SHA1 . '"}');

        $this->assertSame(422, $status);
        $this->assertSame(['ok' => false, 'error' => RunnerReportNumbers::EXIT_CODE_REFUSED], $result);
        $job->refresh();
        $this->assertSame(Job::STATUS_RUNNING, $job->status);
        $this->assertNull($job->scm_revision);
    }

    /**
     * The commit is stored before the job's completion, so the job's
     * announcements (notifications, webhooks, the workflow's next step) see
     * the job with its commit.
     */
    public function testTheCommitIsStoredBeforeTheJobCompletes(): void
    {
        $job = $this->runningJob();
        $seen = new \ArrayObject();
        $this->swapComponent('jobCompletionService', new class ($seen) extends JobCompletionService {
            /** @param \ArrayObject<int, mixed> $seen */
            public function __construct(private readonly \ArrayObject $seen)
            {
                parent::__construct();
            }

            public function complete(Job $job, int $exitCode, bool $hasChanges = false): void
            {
                $this->seen->append(Job::find()->select('scm_revision')->where(['id' => $job->id])->scalar());
                parent::complete($job, $exitCode, $hasChanges);
            }
        });

        $this->complete($job, '{"exit_code": 0, "scm_revision": "' . self::SHA1 . '"}');

        $this->assertSame([self::SHA1], $seen->getArrayCopy());
    }

    // -- Helpers ------------------------------------------------------------------

    /**
     * A job this runner has claimed, launched in the template's project
     * (its launch record names it), with one task result, so a success
     * report counts as having run against a host.
     */
    private function runningJob(): Job
    {
        $job = $this->createJob((int)$this->template->id, $this->userId, Job::STATUS_RUNNING);
        $job->runner_payload = (string)json_encode(['project_id' => (int)$this->template->project_id, 'playbook' => 'site.yml']);
        $job->runner_id = $this->runner->id;
        $job->started_at = time();
        $job->save(false);
        $task = new JobTask();
        $task->job_id = $job->id;
        $task->sequence = 0;
        $task->task_name = 'ping';
        $task->task_action = 'ping';
        $task->host = 'localhost';
        $task->status = 'ok';
        $task->changed = 0;
        $task->duration_ms = 1;
        $task->created_at = time();
        $task->save(false);

        return $job;
    }

    /**
     * POST /api/runner/v1/jobs/<id>/complete of this runner with the JSON
     * body $json: what the endpoint answered, its status code, and the
     * errors and warnings logged meanwhile.
     *
     * @return array{0: array<string, mixed>, 1: int, 2: list<string>}
     */
    private function complete(Job $job, string $json): array
    {
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->parsers = ['application/json' => JsonParser::class];
        $request->headers->set('Content-Type', 'application/json');
        $request->setRawBody($json);
        $request->setBodyParams(null);
        $this->assertSame(json_decode($json, true), $request->getBodyParams(), 'the JSON parser decoded the body');
        $app = \Yii::$app;
        $this->assertNotNull($app, 'the test bootstrap creates the application');
        /** @var \yii\web\Response $response */
        $response = \Yii::$app->response;
        $response->statusCode = 200;

        $logger = new Logger();
        $logger->flushInterval = PHP_INT_MAX;
        $previous = \Yii::getLogger();
        \Yii::setLogger($logger);
        try {
            $result = (new JobsController('api/runner/v1/jobs', $app))->runAction('complete', ['id' => $job->id]);
        } finally {
            \Yii::setLogger($previous);
        }
        $this->assertIsArray($result);

        $problems = [];
        foreach ($logger->messages as $message) {
            if (in_array($message[1], [Logger::LEVEL_ERROR, Logger::LEVEL_WARNING], true)) {
                $problems[] = is_string($message[0]) ? $message[0] : get_debug_type($message[0]);
            }
        }

        return [$result, $response->statusCode, $problems];
    }
}
