<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\GitSyncDiagnostics;
use app\components\ProjectCheckout;
use app\components\ProjectFilesListing;
use app\components\WorkerHeartbeat;
use app\controllers\traits\LintCardTrait;
use app\helpers\AppVersion;
use app\models\AuditLog;
use app\models\Credential;
use app\models\Project;
use app\models\ProjectSyncLog;
use app\models\User;
use app\services\LocalPathPolicy;
use app\services\ProjectAccessChecker;
use app\services\ProjectDeletionService;
use app\services\ProjectService;
use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class ProjectController extends BaseController
{
    use LintCardTrait;

    /**
     * The note of the project page's sync output once its poll
     * (actionSyncStatus) was refused: 401 or 403 (signed out, or no access
     * any more) or 404 (the project is gone). The page stops polling.
     */
    public const SYNC_LIVE_STOPPED = 'Live updates stopped. Reload the page to keep following the sync.';

    /** The flash of Run Lint, which queues a lint run of the project; sprintf(): its name. */
    public const FLASH_LINT_QUEUED = 'Lint queued for "%s".';

    /**
     * What the sync output and the lint card of a queued run say when no
     * queue worker beats (WorkerHeartbeat::all(): the notification-worker
     * does not count), followed by START_QUEUE_WORKER.
     */
    public const NO_QUEUE_WORKER = 'No queue worker is running. Start one with:';

    /** The command that starts the queue worker, after NO_QUEUE_WORKER. */
    public const START_QUEUE_WORKER = 'docker compose up -d queue-worker';

    /**
     * The hint of the form's Local Path field for users who set it
     * (LocalPathPolicy::PERMISSION): the rule of a manual project's
     * directory (ProjectCheckout::refusal()) and where it must exist.
     * Users who may not set it get LocalPathPolicy::REFUSED instead.
     */
    public const LOCAL_PATH_HINT = 'Absolute path on the host where playbooks and roles are located, outside the checkouts'
        . ' of other projects (runtime/projects/<ID>) and mounted into the app and the queue-worker, which must have read'
        . ' access to it.';

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function accessRules(): array
    {
        return [
            ['actions' => ['index', 'view', 'sync-status', 'lint-status'], 'allow' => true, 'roles' => ['project.view']],
            ['actions' => ['create'], 'allow' => true, 'roles' => ['project.create']],
            ['actions' => ['update', 'sync', 'lint'], 'allow' => true, 'roles' => ['project.update']],
            ['actions' => ['delete'], 'allow' => true, 'roles' => ['project.delete']],
        ];
    }

    /**
     * @return array<string, string[]>
     */
    protected function verbRules(): array
    {
        return ['delete' => ['POST'], 'sync' => ['POST'], 'lint' => ['POST']];
    }

    public function actionIndex(): string
    {
        /** @var ProjectAccessChecker $checker */
        $checker = \Yii::$app->get('projectAccessChecker');
        $query = Project::find()->with('creator')->orderBy(['id' => SORT_DESC]);

        $filter = $checker->buildProjectFilter(\Yii::$app->user->isGuest ? null : (int)\Yii::$app->user->id);
        if ($filter !== null) {
            $query->andWhere($filter);
        }

        $dataProvider = new ActiveDataProvider([
            'query' => $query,
            'pagination' => ['pageSize' => 20],
        ]);
        return $this->render('index', ['dataProvider' => $dataProvider]);
    }

    public function actionView(int $id): string
    {
        $model = $this->findModel($id);
        /** @var ProjectAccessChecker $checker */
        $checker = \Yii::$app->get('projectAccessChecker');
        if (!$checker->canView((int)\Yii::$app->user->id, $model->id)) {
            throw new \yii\web\ForbiddenHttpException('You do not have access to this project.');
        }
        // What GET /api/v1/projects/{id}/files lists too.
        /** @var ProjectCheckout $checkout */
        $checkout = \Yii::$app->get('projectCheckout');
        $files = ProjectFilesListing::of($model, $checkout);
        /** @var \app\services\VaultOverviewService $vaultOverview */
        $vaultOverview = \Yii::$app->get('vaultOverviewService');
        $identity = \Yii::$app->user->identity;
        $superadmin = $identity instanceof User && (bool)$identity->is_superadmin;
        return $this->render('view', [
            'model' => $model,
            'playbooks' => $files->playbooks,
            'tree' => $files->tree,
            'unreadableNote' => $files->note,
            'unreadable' => $files->unreadable,
            'vault' => $vaultOverview->forProject($model, static fn (string $permission): bool => $superadmin || \Yii::$app->user->can($permission)),
        ] + $this->lintCard($model));
    }

    /** The project of the lint card's poll (LintCardTrait), with the page's 404 and 403. */
    protected function findLintRecord(int $id): Project
    {
        $model = $this->findModel($id);
        $this->requireAccess($model, false);

        return $model;
    }

    public function actionCreate(): Response|string
    {
        $model = new Project();
        $model->scm_type = Project::SCM_TYPE_GIT;
        $model->scm_branch = 'main';
        $model->status = Project::STATUS_NEW;

        if ($model->load((array)\Yii::$app->request->post())) {
            $model->created_by = (int)\Yii::$app->user->id;
            if ($this->saveUnlessRefused($model)) {
                \Yii::$app->get('auditService')->log(AuditLog::ACTION_PROJECT_CREATED, 'project', $model->id, null, ['name' => $model->name]);
                /** @var \app\services\VaultScanService $vaultScan */
                $vaultScan = \Yii::$app->get('vaultScanService');
                $vaultScan->afterProjectSave($model, null);
                if ($model->scm_type === Project::SCM_TYPE_GIT && $model->scm_url) {
                    /** @var ProjectService $svc */
                    $svc = \Yii::$app->get('projectService');
                    $svc->queueSync($model);
                    $this->session()->setFlash('success', "Project \"{$model->name}\" created. Sync queued.");
                } else {
                    $this->session()->setFlash('success', "Project \"{$model->name}\" created.");
                }
                return $this->redirect(['view', 'id' => $model->id]);
            }
        }
        return $this->renderForm($model);
    }

    public function actionUpdate(int $id): Response|string
    {
        $model = $this->findModel($id);
        $this->requireAccess($model, true);
        $previousSource = (string)$model->vault_password_source;
        if ($model->load((array)\Yii::$app->request->post()) && $this->saveUnlessRefused($model)) {
            \Yii::$app->get('auditService')->log(AuditLog::ACTION_PROJECT_UPDATED, 'project', $model->id, null, ['name' => $model->name]);
            /** @var \app\services\VaultScanService $vaultScan */
            $vaultScan = \Yii::$app->get('vaultScanService');
            $vaultScan->afterProjectSave($model, $previousSource);
            if ($model->scm_type === Project::SCM_TYPE_GIT && $model->scm_url) {
                /** @var ProjectService $svc */
                $svc = \Yii::$app->get('projectService');
                $svc->queueSync($model);
                $this->session()->setFlash('success', "Project \"{$model->name}\" updated. Sync queued.");
            } else {
                $this->session()->setFlash('success', "Project \"{$model->name}\" updated.");
            }
            return $this->redirect(['view', 'id' => $model->id]);
        }
        return $this->renderForm($model);
    }

    public function actionDelete(int $id): Response
    {
        $model = $this->findModel($id);
        $this->requireAccess($model, true);

        /** @var ProjectDeletionService $deletion */
        $deletion = \Yii::$app->get('projectDeletionService');
        $name = $model->name;
        // Refused while active job templates reference the project, also
        // when one was created while the delete ran.
        $refusal = $deletion->delete($model);
        if ($refusal !== null) {
            $this->session()->setFlash('danger', $refusal);
            return $this->redirect(['view', 'id' => $id]);
        }
        \Yii::$app->get('auditService')->log(AuditLog::ACTION_PROJECT_DELETED, 'project', $id, null, ['name' => $name]);
        $this->session()->setFlash('success', "Project \"{$name}\" deleted.");
        return $this->redirect(['index']);
    }

    /**
     * Run Lint: queues a lint run of the whole project, which the
     * queue-worker makes (LintCardTrait::queueLint()); the page shows "Lint
     * queued" until its result is stored. Audited as project.linted: the
     * request, also when the queue could not be reached.
     */
    public function actionLint(int $id): Response
    {
        $model = $this->findModel($id);
        $this->requireAccess($model, true);
        $queued = $this->queueLint($model);
        \Yii::$app->get('auditService')->log(AuditLog::ACTION_PROJECT_LINTED, 'project', $model->id, null, ['name' => $model->name]);
        if ($queued) {
            $this->session()->setFlash('success', sprintf(self::FLASH_LINT_QUEUED, $model->name));
        }
        return $this->redirect(['view', 'id' => $id]);
    }

    public function actionSync(int $id): Response
    {
        $model = $this->findModel($id);
        $this->requireAccess($model, true);
        if ($model->scm_type !== Project::SCM_TYPE_GIT) {
            $this->session()->setFlash('warning', 'This project has no SCM configured.');
            return $this->redirect(['view', 'id' => $id]);
        }
        /** @var ProjectService $svc */
        $svc = \Yii::$app->get('projectService');
        $svc->queueSync($model);
        \Yii::$app->get('auditService')->log(AuditLog::ACTION_PROJECT_SYNCED, 'project', $model->id, null, ['name' => $model->name]);
        $this->session()->setFlash('success', "Sync queued for \"{$model->name}\".");
        return $this->redirect(['view', 'id' => $id]);
    }

    /**
     * GET /project/sync-status?id=N&since=SEQ
     *
     * JSON snapshot for the live-polling sync log on /project/view. Returns
     * the project's current sync status plus any project_sync_log rows the
     * client has not yet seen, so the panel can append them in place
     * without reloading the page. Caller passes the highest sequence it
     * has rendered as `since`; the server sends only newer rows.
     *
     * Every project viewer polls it: the rows and the error name URLs
     * without their credentials (GitSyncDiagnostics::redactUrl), also those
     * stored before the sync wrote them so.
     *
     * @return array<string, mixed>
     */
    public function actionSyncStatus(int $id, int $since = 0): array
    {
        $model = $this->findModel($id);
        $this->requireAccess($model, false);
        \Yii::$app->response->format = Response::FORMAT_JSON;

        $rows = ProjectSyncLog::find()
            ->where(['project_id' => $model->id])
            ->andWhere(['>', 'sequence', $since])
            ->orderBy(['sequence' => SORT_ASC])
            ->limit(500)
            ->all();

        $logs = [];
        foreach ($rows as $row) {
            /** @var ProjectSyncLog $row */
            $logs[] = [
                'sequence' => (int)$row->sequence,
                'stream' => (string)$row->stream,
                'content' => GitSyncDiagnostics::redactUrl((string)$row->content),
                'created_at' => (int)$row->created_at,
            ];
        }

        return [
            'id' => (int)$model->id,
            'status' => (string)$model->status,
            'is_syncing' => $model->status === Project::STATUS_SYNCING,
            'sync_started_at' => $model->sync_started_at !== null ? (int)$model->sync_started_at : null,
            'last_synced_at' => $model->last_synced_at !== null ? (int)$model->last_synced_at : null,
            'last_sync_error' => $model->last_sync_error !== null ? GitSyncDiagnostics::redactUrl((string)$model->last_sync_error) : null,
            'logs' => $logs,
            'worker' => $this->workerSnapshot(),
        ];
    }

    /**
     * Snapshot of queue-worker liveness for the sync log panel. Surfaces
     * three independent failure modes:
     *
     *   - alive=false      → no worker is running
     *   - stale_code=true  → worker process pre-dates the current deploy
     *   - is_stuck=true    → worker is alive but hasn't processed a job in
     *                        STUCK_THRESHOLD_SECONDS while the queue has work
     *                        (the "BRPOP on stale Redis connection" failure
     *                        mode the worker self-heal probe also exits on)
     *
     * @return array{
     *     alive: bool,
     *     count: int,
     *     last_seen_seconds_ago: int|null,
     *     oldest_started_seconds_ago: int|null,
     *     stale_after_seconds: int,
     *     current_app_version: string,
     *     oldest_app_version: string|null,
     *     stale_code: bool,
     *     queue_depth: int,
     *     last_job_processed_seconds_ago: int|null,
     *     stuck_threshold_seconds: int,
     *     is_stuck: bool,
     * }
     */
    private function workerSnapshot(): array
    {
        $workers = WorkerHeartbeat::all();
        $now = time();
        $current = AppVersion::current();
        $folded = $this->foldWorkers($workers, $current);
        $queueDepth = $this->queueDepth();
        $lastJobAt = $folded['lastJobAt'];
        $secondsSinceLastJob = $lastJobAt > 0 ? $now - $lastJobAt : null;
        $isStuck = count($workers) > 0
            && $queueDepth > 0
            && ($lastJobAt === 0 || ($secondsSinceLastJob !== null && $secondsSinceLastJob > self::STUCK_THRESHOLD_SECONDS));

        return [
            'alive' => count($workers) > 0,
            'count' => count($workers),
            'last_seen_seconds_ago' => $folded['latestSeen'] > 0 ? $now - $folded['latestSeen'] : null,
            'oldest_started_seconds_ago' => $folded['oldestStart'] > 0 ? $now - $folded['oldestStart'] : null,
            'stale_after_seconds' => WorkerHeartbeat::STALE_AFTER,
            'current_app_version' => $current,
            'oldest_app_version' => $folded['oldestVersion'],
            'stale_code' => $folded['staleCode'],
            'queue_depth' => $queueDepth,
            'last_job_processed_seconds_ago' => $secondsSinceLastJob,
            'stuck_threshold_seconds' => self::STUCK_THRESHOLD_SECONDS,
            'is_stuck' => $isStuck,
        ];
    }

    /** Time the worker may stay silent (no jobs processed) while the queue has work, before is_stuck flips. */
    private const STUCK_THRESHOLD_SECONDS = 300; // 5 minutes

    /**
     * Sum the lengths of every yii2-queue redis structure that holds
     * pending or in-flight work. Tolerant of a missing redis component
     * (returns 0) so the snapshot endpoint stays usable even when the
     * queue is misconfigured.
     */
    private function queueDepth(): int
    {
        try {
            $queue = \Yii::$app->has('queue') ? \Yii::$app->get('queue') : null;
            if (!$queue instanceof \yii\queue\redis\Queue) {
                return 0;
            }
            $channel = $queue->channel;
            $rawRedis = $queue->redis;
            if ($rawRedis instanceof \yii\redis\Connection) {
                $redis = $rawRedis;
            } elseif (is_string($rawRedis)) {
                /** @var \yii\redis\Connection $redis */
                $redis = \Yii::$app->get($rawRedis);
            } else {
                // Yii::createObject from an array config — treat anything
                // unexpected as "queue depth not introspectable" rather
                // than letting it bubble up.
                return 0;
            }
            $waiting = (int)$redis->executeCommand('LLEN', [$channel . '.waiting']);
            $reserved = (int)$redis->executeCommand('ZCARD', [$channel . '.reserved']);
            $delayed = (int)$redis->executeCommand('ZCARD', [$channel . '.delayed']);
            return $waiting + $reserved + $delayed;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Aggregate the heartbeat list into the scalar values workerSnapshot()
     * needs. Pulled out of the snapshot method to keep PHPMD's complexity
     * caps happy without losing the per-worker decision logic.
     *
     * @param array<int, array<string, mixed>> $workers
     * @return array{latestSeen: int, oldestStart: int, oldestVersion: string|null, staleCode: bool, lastJobAt: int}
     */
    private function foldWorkers(array $workers, string $current): array
    {
        $latestSeen = 0;
        $oldestStart = 0;
        $oldestStartWorker = null;
        $staleCode = false;
        $lastJobAt = 0;
        foreach ($workers as $w) {
            $latestSeen = max($latestSeen, (int)($w['seen_at'] ?? 0));
            $started = (int)($w['started_at'] ?? 0);
            if ($started > 0 && ($oldestStart === 0 || $started < $oldestStart)) {
                $oldestStart = $started;
                $oldestStartWorker = $w;
            }
            if ($this->isStaleVersion($w, $current)) {
                $staleCode = true;
            }
            $jobAt = (int)($w['last_job_processed_at'] ?? 0);
            $lastJobAt = max($lastJobAt, $jobAt);
        }
        $oldestVersion = null;
        if (is_array($oldestStartWorker) && isset($oldestStartWorker['app_version'])) {
            $oldestVersion = (string)$oldestStartWorker['app_version'];
        }
        return [
            'latestSeen' => $latestSeen,
            'oldestStart' => $oldestStart,
            'oldestVersion' => $oldestVersion,
            'staleCode' => $staleCode,
            'lastJobAt' => $lastJobAt,
        ];
    }

    /**
     * A worker counts as stale when it has no app_version stamp at all
     * (pre-upgrade process) or its stamp differs from the on-disk
     * VERSION file. Either way the operator should restart it.
     *
     * @param array<string, mixed> $worker
     */
    private function isStaleVersion(array $worker, string $current): bool
    {
        $version = isset($worker['app_version']) && is_string($worker['app_version'])
            ? $worker['app_version']
            : null;
        return $version === null || $version !== $current;
    }

    /**
     * Saves $model unless LocalPathPolicy refuses the save: a user without
     * project.local-path who makes the project manual or changes its
     * directory, whatever its type. The refusal is the error of the
     * directory field; nothing else is checked then.
     */
    private function saveUnlessRefused(Project $model): bool
    {
        $refusal = (new LocalPathPolicy())->refusal($model, $this->maySetDirectory());
        if ($refusal !== null) {
            $model->addError('local_path', $refusal);

            return false;
        }

        return $model->save();
    }

    /**
     * Whether the signed-in user sets the server directory of manual
     * projects (LocalPathPolicy::PERMISSION); superadmins hold every
     * permission.
     */
    private function maySetDirectory(): bool
    {
        $identity = \Yii::$app->user->identity;
        if ($identity instanceof User && (bool)$identity->is_superadmin) {
            return true;
        }

        return \Yii::$app->user->can(LocalPathPolicy::PERMISSION);
    }

    /**
     * The New Project and Edit forms: the directory field is disabled for
     * users who may not set it (maySetDirectory).
     */
    private function renderForm(Project $model): string
    {
        return $this->render('form', [
            'model' => $model,
            'scmCredentials' => $this->scmCredentials(),
            'maySetDirectory' => $this->maySetDirectory(),
        ]);
    }

    /**
     * Credentials compatible with SCM authentication (SSH key, token, username/password).
     *
     * @return \app\models\Credential[]
     */
    private function scmCredentials(): array
    {
        return Credential::find()
            ->where(['credential_type' => [
                Credential::TYPE_SSH_KEY,
                Credential::TYPE_TOKEN,
                Credential::TYPE_USERNAME_PASSWORD,
            ]])
            ->orderBy('name')
            ->all();
    }

    private function findModel(int $id): Project
    {
        /** @var Project|null $model */
        $model = Project::findOne($id);
        if ($model === null) {
            throw new NotFoundHttpException("Project #{$id} not found.");
        }
        return $model;
    }

    private function requireAccess(Project $model, bool $operatorRequired = false): void
    {
        /** @var ProjectAccessChecker $checker */
        $checker = \Yii::$app->get('projectAccessChecker');
        $userId = (int)\Yii::$app->user->id;
        if ($operatorRequired) {
            if (!$checker->canOperate($userId, $model->id)) {
                throw new \yii\web\ForbiddenHttpException('You do not have permission to modify this project.');
            }
        } elseif (!$checker->canView($userId, $model->id)) {
            throw new \yii\web\ForbiddenHttpException('You do not have access to this project.');
        }
    }
}
