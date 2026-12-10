<?php

declare(strict_types=1);

namespace app\controllers;

use app\models\AuditLog;
use app\models\Runner;
use app\models\RunnerGroup;
use app\services\RunnerGroupDeletionService;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class RunnerGroupController extends BaseController
{
    /**
     * The note of the runner group page, where the Add Runner form would be,
     * for users who may see the group but not manage its runners: a runner
     * receives the decrypted credentials, inventory and extra vars of every
     * job of its group, so only admins hand out runner tokens.
     */
    public const RUNNER_MANAGEMENT_ADMIN_ONLY = 'Only admins register, move and delete runners and regenerate their tokens: '
        . 'that needs runner-group.update.';

    /**
     * The note of the list of runner groups, on how runners get their
     * tokens. A runner group has no token: each runner has one of its own,
     * from Add Runner or Regen Token on its group's page (RunnerController,
     * runner-group.update), or from self-registration with
     * RUNNER_BOOTSTRAP_SECRET (api\runner\RegisterController).
     */
    public const RUNNER_TOKENS_NOTE = 'Each runner authenticates with a token of its own: an admin hands it out '
        . 'with Add Runner on the runner group\'s page, or the runner registers itself with the bootstrap secret.';

    /** The runner group page of a group without runners, for users without runner-group.update. */
    public const NO_RUNNERS = 'No runners yet.';

    /** The runner group page of a group without runners, below the Add Runner form. */
    public const NO_RUNNERS_ADD_ONE = 'No runners yet. Add one above.';

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function accessRules(): array
    {
        return [
            ['actions' => ['index', 'view'], 'allow' => true, 'roles' => ['runner-group.view']],
            ['actions' => ['create'], 'allow' => true, 'roles' => ['runner-group.create']],
            ['actions' => ['update'], 'allow' => true, 'roles' => ['runner-group.update']],
            ['actions' => ['delete'], 'allow' => true, 'roles' => ['runner-group.delete']],
        ];
    }

    /**
     * @return array<string, string[]>
     */
    protected function verbRules(): array
    {
        return ['delete' => ['POST']];
    }

    public function actionIndex(): string
    {
        /** @var list<RunnerGroup> $groups */
        $groups = RunnerGroup::find()->orderBy('name')->all();

        // Attach counts without N+1
        $ids = array_map(static fn (RunnerGroup $group): int => (int)$group->id, $groups);
        $total = [];
        $online = [];

        if (!empty($ids)) {
            $cutoff = time() - RunnerGroup::STALE_AFTER;

            $rows = \Yii::$app->db->createCommand(
                'SELECT runner_group_id, COUNT(*) AS cnt FROM {{%runner}} WHERE runner_group_id IN (' . implode(',', $ids) . ') GROUP BY runner_group_id'
            )->queryAll();
            foreach ($rows as $r) {
                $total[(int)$r['runner_group_id']] = (int)$r['cnt'];
            }

            $rows = \Yii::$app->db->createCommand(
                'SELECT runner_group_id, COUNT(*) AS cnt FROM {{%runner}} WHERE runner_group_id IN (' . implode(',', $ids) . ') AND last_seen_at >= :cutoff GROUP BY runner_group_id',
                [':cutoff' => $cutoff]
            )->queryAll();
            foreach ($rows as $r) {
                $online[(int)$r['runner_group_id']] = (int)$r['cnt'];
            }
        }

        // Template counts per runner group
        $templateCounts = [];
        if (!empty($ids)) {
            $rows = \Yii::$app->db->createCommand(
                'SELECT runner_group_id, COUNT(*) AS cnt FROM {{%job_template}} WHERE runner_group_id IN (' . implode(',', $ids) . ') GROUP BY runner_group_id'
            )->queryAll();
            foreach ($rows as $r) {
                $templateCounts[(int)$r['runner_group_id']] = (int)$r['cnt'];
            }
        }

        return $this->render('index', compact('groups', 'total', 'online', 'templateCounts'));
    }

    public function actionView(int $id): string
    {
        $group = $this->findModel($id);
        /** @var list<Runner> $runners */
        $runners = $group->getRunners()->orderBy('name')->all();
        /** @var RunnerGroup[] $allGroups */
        $allGroups = RunnerGroup::find()->where(['!=', 'id', $group->id])->orderBy('name')->all();
        $reregistrations = AuditLog::summarizeByObject(
            AuditLog::ACTION_RUNNER_REREGISTERED,
            'runner',
            array_map(static fn (Runner $runner): int => (int)$runner->id, $runners),
            time() - Runner::REREGISTRATION_WINDOW
        );
        return $this->render('view', compact('group', 'runners', 'allGroups', 'reregistrations'));
    }

    public function actionCreate(): string|Response
    {
        $model = new RunnerGroup();
        $model->created_by = (int)(\Yii::$app->user->id ?? 0);

        if ($model->load((array)\Yii::$app->request->post()) && $model->save()) {
            \Yii::$app->get('auditService')->log(AuditLog::ACTION_RUNNER_GROUP_CREATED, 'runner_group', $model->id, null, ['name' => $model->name]);
            $this->session()->setFlash('success', "Runner group \"{$model->name}\" created.");
            return $this->redirect(['view', 'id' => $model->id]);
        }

        return $this->render('form', ['model' => $model]);
    }

    public function actionUpdate(int $id): string|Response
    {
        $model = $this->findModel($id);

        if ($model->load((array)\Yii::$app->request->post()) && $model->save()) {
            \Yii::$app->get('auditService')->log(AuditLog::ACTION_RUNNER_GROUP_UPDATED, 'runner_group', $model->id, null, ['name' => $model->name]);
            $this->session()->setFlash('success', 'Runner group updated.');
            return $this->redirect(['view', 'id' => $model->id]);
        }

        return $this->render('form', ['model' => $model]);
    }

    /**
     * POST /runner-group/delete?id=<id>
     *
     * A group that runners belong to or job templates run on stays: the
     * refusal is shown on its page (RunnerGroupDeletionService), as the API
     * answers it with 422.
     */
    public function actionDelete(int $id): Response
    {
        $model = $this->findModel($id);
        $name = $model->name;
        $refusal = (new RunnerGroupDeletionService())->delete($model);
        if ($refusal !== null) {
            $this->session()->setFlash('danger', $refusal);
            return $this->redirect(['view', 'id' => $id]);
        }
        \Yii::$app->get('auditService')->log(AuditLog::ACTION_RUNNER_GROUP_DELETED, 'runner_group', $id, null, ['name' => $name]);
        $this->session()->setFlash('success', 'Runner group deleted.');
        return $this->redirect(['index']);
    }

    private function findModel(int $id): RunnerGroup
    {
        /** @var RunnerGroup|null $model */
        $model = RunnerGroup::findOne($id);
        if ($model === null) {
            throw new NotFoundHttpException("Runner group #{$id} not found.");
        }
        return $model;
    }
}
