<?php

declare(strict_types=1);

namespace app\controllers\api\v1;

use app\components\GitSyncDiagnostics;
use app\components\LintState;
use app\components\SubmittedInteger;
use app\models\AuditLog;
use app\models\Project;
use app\controllers\api\v1\traits\ApiTeamScopingTrait;
use app\services\LintService;
use app\services\LocalPathPolicy;
use app\services\ProjectService;
use yii\data\ActiveDataProvider;
use yii\db\ActiveRecord;
use yii\web\NotFoundHttpException;

/**
 * API v1: Projects
 *
 * GET    /api/v1/projects
 * GET    /api/v1/projects/{id}
 * POST   /api/v1/projects
 * PUT    /api/v1/projects/{id}
 * DELETE /api/v1/projects/{id}
 * POST   /api/v1/projects/{id}/sync
 * POST   /api/v1/projects/{id}/lint
 *
 * Every answer has the project's lint state (lint), one project also its
 * output.
 */
class ProjectsController extends BaseApiController
{
    use ApiTeamScopingTrait;

    protected function apiAccessRules(): array
    {
        return [
            'index' => 'project.view',
            'view' => 'project.view',
            'create' => 'project.create',
            'update' => 'project.update',
            'sync' => 'project.update',
            'lint' => 'project.update',
            'delete' => 'project.delete',
        ];
    }

    /**
     * @return array{data: array<int, mixed>, meta: array{total: int, page: int, per_page: int, pages: int}}
     */
    public function actionIndex(): array
    {
        $query = Project::find()->orderBy(['id' => SORT_DESC]);
        $filter = $this->checker()->buildProjectFilter($this->currentUserId());
        if ($filter !== null) {
            $query->andWhere($filter);
        }

        $dp = new ActiveDataProvider([
            'query' => $query,
            'pagination' => ['pageSize' => 25],
        ]);
        $page = $this->requestedPage();
        /** @var list<Project> $projects */
        $projects = $this->modelsOfPage($dp, $page);

        return $this->paginated(
            array_map(fn ($p) => $this->serialize($p), $projects),
            (int)$dp->totalCount,
            $page,
            25
        );
    }

    /**
     * @return array{data: mixed}
     */
    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionView(int $id): array
    {
        $model = $this->findModel($id);
        $userId = $this->currentUserId();
        if ($userId === null || !$this->checker()->canView($userId, $model->id)) {
            return $this->error('Forbidden.', 403);
        }
        return $this->success($this->serialize($model, true));
    }

    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionCreate(): array
    {
        if (!$this->userCan('project.create')) {
            return $this->error('Forbidden.', 403);
        }

        $model = new Project();
        /** @var array<string, mixed> $body */
        $body = (array)\Yii::$app->request->bodyParams;
        $this->applyBody($model, $body);
        $model->created_by = (int)\Yii::$app->user->id;
        $model->status = 'new';

        $refusal = $this->localPathRefusal($model);
        if ($refusal !== null) {
            return $this->error($refusal, 403);
        }
        if (!$model->validate()) {
            return $this->error($this->firstError($model), 422);
        }
        if (!$model->save(false)) {
            return $this->error('Failed to save project.', 422);
        }

        \Yii::$app->get('auditService')->log(
            AuditLog::ACTION_PROJECT_CREATED,
            'project',
            $model->id,
            null,
            ['name' => $model->name, 'scm_type' => $model->scm_type, 'source' => 'api']
        );
        /** @var \app\services\VaultScanService $vaultScan */
        $vaultScan = \Yii::$app->get('vaultScanService');
        $vaultScan->afterProjectSave($model, null, ['source' => 'api']);

        if ($model->scm_type === Project::SCM_TYPE_GIT) {
            /** @var ProjectService $svc */
            $svc = \Yii::$app->get('projectService');
            $svc->queueSync($model);
        }

        return $this->success($this->serialize($model, true), 201);
    }

    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionUpdate(int $id): array
    {
        if (!$this->userCan('project.update')) {
            return $this->error('Forbidden.', 403);
        }

        $model = $this->findModel($id);
        $userId = $this->currentUserId();
        if ($userId === null || !$this->checker()->canOperate($userId, $model->id)) {
            return $this->error('Forbidden.', 403);
        }
        $previousSource = (string)$model->vault_password_source;
        /** @var array<string, mixed> $body */
        $body = (array)\Yii::$app->request->bodyParams;
        $this->applyBody($model, $body);

        $refusal = $this->localPathRefusal($model);
        if ($refusal !== null) {
            return $this->error($refusal, 403);
        }
        if (!$model->validate()) {
            return $this->error($this->firstError($model), 422);
        }
        if (!$model->save(false)) {
            return $this->error('Failed to save project.', 422);
        }
        /** @var \app\services\VaultScanService $vaultScan */
        $vaultScan = \Yii::$app->get('vaultScanService');
        $vaultScan->afterProjectSave($model, $previousSource, ['source' => 'api']);

        \Yii::$app->get('auditService')->log(
            AuditLog::ACTION_PROJECT_UPDATED,
            'project',
            $model->id,
            null,
            ['name' => $model->name, 'source' => 'api']
        );

        if ($model->scm_type === Project::SCM_TYPE_GIT) {
            /** @var ProjectService $svc */
            $svc = \Yii::$app->get('projectService');
            $svc->queueSync($model);
        }

        return $this->success($this->serialize($model, true));
    }

    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionDelete(int $id): array
    {
        if (!$this->userCan('project.delete')) {
            return $this->error('Forbidden.', 403);
        }

        $model = $this->findModel($id);
        $userId = $this->currentUserId();
        if ($userId === null || !$this->checker()->canOperate($userId, $model->id)) {
            return $this->error('Forbidden.', 403);
        }
        /** @var \app\services\ProjectDeletionService $deletion */
        $deletion = \Yii::$app->get('projectDeletionService');
        $name = $model->name;
        // Refused while active job templates reference the project, also
        // when one was created while the delete ran.
        $refusal = $deletion->delete($model);
        if ($refusal !== null) {
            return $this->error($refusal, 422);
        }

        \Yii::$app->get('auditService')->log(
            AuditLog::ACTION_PROJECT_DELETED,
            'project',
            $id,
            null,
            ['name' => $name, 'source' => 'api']
        );

        return $this->success(['deleted' => true]);
    }

    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionSync(int $id): array
    {
        if (!$this->userCan('project.update')) {
            return $this->error('Forbidden.', 403);
        }

        $model = $this->findModel($id);
        $userId = $this->currentUserId();
        if ($userId === null || !$this->checker()->canOperate($userId, $model->id)) {
            return $this->error('Forbidden.', 403);
        }
        if ($model->scm_type !== Project::SCM_TYPE_GIT) {
            return $this->error('This project has no SCM configured.', 422);
        }

        /** @var ProjectService $svc */
        $svc = \Yii::$app->get('projectService');
        $svc->queueSync($model);

        \Yii::$app->get('auditService')->log(
            AuditLog::ACTION_PROJECT_SYNCED,
            'project',
            $model->id,
            null,
            ['name' => $model->name, 'source' => 'api']
        );

        return $this->success(['synced' => true]);
    }

    /**
     * POST /api/v1/projects/{id}/lint: queues a lint run of the whole project
     * (LintService::queueForProject()), which the queue-worker makes, as Run
     * Lint on the project's page: project.update and operator access to the
     * project, and the same audit entry, project.linted, with source api.
     * Answers 202 with the project's lint state, whose queued_at says when
     * the run was queued, or 503 when the queue could not be reached
     * (LintService::NOT_QUEUED).
     *
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionLint(int $id): array
    {
        if (!$this->userCan('project.update')) {
            return $this->error('Forbidden.', 403);
        }

        $model = $this->findModel($id);
        $userId = $this->currentUserId();
        if ($userId === null || !$this->checker()->canOperate($userId, $model->id)) {
            return $this->error('Forbidden.', 403);
        }

        /** @var LintService $lint */
        $lint = \Yii::$app->get('lintService');
        $queued = $lint->queueForProject($model);
        \Yii::$app->get('auditService')->log(
            AuditLog::ACTION_PROJECT_LINTED,
            'project',
            $model->id,
            null,
            ['name' => $model->name, 'source' => 'api']
        );
        if (!$queued) {
            return $this->error(LintService::NOT_QUEUED, 503);
        }

        return $this->success(LintState::of($model)->toApi(true), 202);
    }

    /**
     * Sets the fields $body holds. scm_credential_id is read as the model's
     * integer rule reads it (SubmittedInteger), never with an (int) cast,
     * which fails on PHP 8.5 for a JSON number beyond the int range: a value
     * that is no credential ID is set as sent, for the model's rules to
     * report; null and "" are no credential, as the form's empty choice. A
     * list or an object, also an empty one (a JSON [] or {}), which Yii's
     * rules take for empty, is no credential ID: the model's integer rule
     * takes only null and "" for empty (SubmittedInteger::isEmpty()) and
     * answers 422 "Scm Credential Id must be an integer.".
     *
     * @param array<string, mixed> $body The request body, credentials in the userinfo of its scm_url included.
     */
    private function applyBody(Project $model, #[\SensitiveParameter] array $body): void
    {
        foreach (['name', 'description', 'scm_type', 'scm_url', 'scm_branch', 'vault_password_source'] as $field) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $value = $body[$field];
            if ($value === null && in_array($field, ['description', 'scm_url'], true)) {
                $model->$field = null;
            } else {
                $model->$field = (string)$value;
            }
        }
        if (array_key_exists('scm_credential_id', $body)) {
            $model->setAttribute('scm_credential_id', SubmittedInteger::orAsSubmitted($body['scm_credential_id']));
        }
    }

    /**
     * Why the save of $model is refused (LocalPathPolicy): the body makes
     * the project manual, a new manual project included, and the caller
     * lacks project.local-path. The API sets no directory (local_path), so
     * that is the only change of it a body makes. Answered 403 before the
     * body is validated.
     */
    private function localPathRefusal(Project $model): ?string
    {
        return (new LocalPathPolicy())->refusal($model, $this->userCan(LocalPathPolicy::PERMISSION));
    }

    /**
     * lint is the project's lint state (LintState::toApi()), with its output
     * for one project ($withLintOutput), not in lists.
     *
     * @return array{id: int, name: string, description: string|null, scm_type: string, scm_url: string|null, scm_branch: string, status: string, last_synced_at: int|null, created_at: int, vault_password_source: string, vault_scanned_at: int|null, lint: array{status: string|null, exit_code: int|null, checked_at: int|null, queued_at: int|null, output?: string|null}}
     */
    private function serialize(Project $p, bool $withLintOutput = false): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'description' => $p->description,
            'scm_type' => $p->scm_type,
            'scm_url' => $this->shownScmUrl($p),
            'scm_branch' => $p->scm_branch,
            'status' => $p->status,
            'last_synced_at' => $p->last_synced_at,
            'created_at' => $p->created_at,
            'vault_password_source' => (string)$p->vault_password_source,
            'vault_scanned_at' => $p->vault_scanned_at === null ? null : (int)$p->vault_scanned_at,
            'lint' => LintState::of($p)->toApi($withLintOutput),
        ];
    }

    /**
     * The repository URL as the caller may see it: in full for a caller who
     * may update the project, so a GET→PUT round trip keeps it; for every
     * other caller without the credentials of its userinfo
     * (GitSyncDiagnostics::redactUrl).
     */
    private function shownScmUrl(Project $p): ?string
    {
        $url = $p->scm_url;
        if ($url === null) {
            return null;
        }
        $redacted = GitSyncDiagnostics::redactUrl($url);

        return $redacted === $url || $this->mayUpdate($p) ? $url : $redacted;
    }

    /** Whether the caller may update $p: project.update and operator access to it, as actionUpdate() requires. */
    private function mayUpdate(Project $p): bool
    {
        $userId = $this->currentUserId();

        return $userId !== null && $this->userCan('project.update') && $this->checker()->canOperate($userId, (int)$p->id);
    }

    private function findModel(int $id): Project
    {
        /** @var Project|null $p */
        $p = Project::findOne($id);
        if ($p === null) {
            throw new NotFoundHttpException("Project #{$id} not found.");
        }
        return $p;
    }

    /**
     * @param ActiveRecord $model
     */
    private function firstError($model): string
    {
        foreach ($model->errors as $errors) {
            return $errors[0] ?? 'Validation failed.';
        }
        return 'Validation failed.';
    }
}
