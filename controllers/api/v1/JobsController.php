<?php

declare(strict_types=1);

namespace app\controllers\api\v1;

use app\components\JobCommit;
use app\components\JobInventory;
use app\components\JobTemplateWarnings;
use app\components\SubmittedId;
use app\models\AuditLog;
use app\models\Job;
use app\models\JobArtifact;
use app\models\JobSearchForm;
use app\models\JobTemplate;
use app\services\ArtifactService;
use app\services\JobCancellationService;
use app\services\JobLaunchInput;
use app\services\JobLaunchRejectedException;
use app\services\JobLaunchService;
use app\services\RecoveredFailures;
use app\services\runstate\ApprovalRequestContexts;
use app\services\runstate\Viewer;
use app\services\WorkflowAccessChecker;
use app\controllers\api\v1\traits\ApiTeamScopingTrait;
use yii\web\NotFoundHttpException;

/**
 * API v1: Jobs
 *
 * GET  /api/v1/jobs            — list (filterable)
 * GET  /api/v1/jobs/{id}       — detail
 * POST /api/v1/jobs            — launch (body: {"job_template_id": N, "extra_vars": {...}, "limit": "..."});
 *                                "template_id" is still accepted as an alias
 * POST /api/v1/jobs/{id}/cancel
 *
 * The detail, the launch and the cancel answer a JobDetail, which links the
 * job to its approval request and to the workflow run and step execution
 * it was created for, as far as the caller may see them (serializeJob()).
 *
 * Every job names the inventory it was launched with, as its runner payload
 * records it (JobInventory): inventory_id, and inventory_name, its name at
 * launch (for jobs launched before 2.12.0 its current name). Both stay when
 * the template moves to another inventory or the inventory is renamed or
 * deleted; both are null for a job launched without one, such as the
 * placeholder of a workflow approval step, and the name is null when it is
 * unknown.
 *
 * Every job has recovered_by_job_id: for a failed or timed-out job that a
 * later run of the same job template recovered, that run's ID, otherwise
 * null (RecoveredFailures). The list takes recovered=1|0 for the failures
 * that were or were not recovered, and finished_since for the jobs that
 * finished at a Unix time or later (JobSearchForm).
 *
 * Every job has scm_revision: the commit the job ran, as its runner reported
 * it with the job's completion (JobRevision); null for a job whose runner
 * reported none (a runner of an older release, a manual project, a job that
 * has not run). The detail adds what the job page says about it (JobCommit):
 * the playbook and the project_id the job was launched with, as its launch
 * recorded them (the project only when the caller may view it), and
 * server_commit, the commit of that project's server copy, read only for a
 * git project and a job whose commit is known, to compare with scm_revision.
 */
class JobsController extends BaseApiController
{
    use ApiTeamScopingTrait;

    /**
     * Logged when a launch failed for a reason the caller cannot fix (the
     * answer is a bare 500). sprintf(): JobLaunchService::failureReason():
     * what may be said about the error (ErrorText: its message, but for a
     * database error only its class, SQLSTATE and driver error code),
     * without the prefix of JobLaunchService's own failures, so the line
     * says "Job launch failed: " once.
     */
    public const LAUNCH_FAILED_LOG = 'Job launch failed: %s';

    protected function apiAccessRules(): array
    {
        return [
            'index' => 'job.view',
            'view' => 'job.view',
            'create' => 'job.launch',
            'cancel' => 'job.cancel',
            'artifacts' => 'job.view',
            'download-artifact' => 'job.view',
            'artifact-content' => 'job.view',
            'download-all-artifacts' => 'job.view',
        ];
    }

    public $enableCsrfValidation = false;

    /**
     * The jobs the caller may see, newest first. Their artifacts are counted
     * in one query for the page, not one per job, the inventories they
     * were launched with are read in one query for the page
     * (JobInventory::ofPayloads()), none when no job names one, and so are
     * the runs that recovered its failures (RecoveredFailures::recoveredBy()),
     * none when no job on it failed.
     *
     * @return array{data: array<int, mixed>, meta: array{total: int, page: int, per_page: int, pages: int}}
     */
    public function actionIndex(): array
    {
        $search = new JobSearchForm();
        $search->teamFilter = $this->checker()->buildJobFilter($this->currentUserId());
        $dp = $search->search(\Yii::$app->request->queryParams);
        $page = $this->requestedPage();

        /** @var list<Job> $jobs */
        $jobs = $this->modelsOfPage($dp, $page);
        $artifactCounts = array_map(static fn (mixed $count): int => (int)$count, array_column(
            JobArtifact::find()
                ->select(['job_id', 'artifacts' => 'COUNT(*)'])
                ->where(['job_id' => array_map(static fn (Job $job): int => (int)$job->id, $jobs)])
                ->groupBy('job_id')
                ->asArray()
                ->all(),
            'artifacts',
            'job_id'
        ));
        // The payloads carry the launch's survey answers: they go to JobInventory only.
        $payloads = [];
        foreach ($jobs as $job) {
            $payloads[(int)$job->id] = $job->decodedRunnerPayload();
        }
        $inventories = JobInventory::ofPayloads($payloads);
        $recoveredBy = RecoveredFailures::recoveredBy($jobs);
        $total = $dp->totalCount;
        $per = 25;

        return $this->paginated(
            array_map(
                fn (Job $j) => $this->serializeJob($j, false, $artifactCounts[(int)$j->id] ?? 0, $inventories[(int)$j->id], $recoveredBy),
                $jobs
            ),
            (int)$total,
            $page,
            $per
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
        $job = $this->findJob($id);
        $denied = $this->denyJobAccess($job, false);
        if ($denied !== null) {
            return $denied;
        }
        return $this->success($this->serializeJob($job, true));
    }

    /**
     * Launch input the job record would refuse (a verbosity outside 0-5 or
     * that is no whole number, a limit longer than 255 characters, a list
     * where a value belongs) answers 422 before the launch, with the
     * record's message for each field under "fields" (JobLaunchInput). A job
     * template ID that is no positive whole number answers 422 as a missing
     * one (templateIdFrom()).
     *
     * @return array{data: mixed, warnings: list<array{code: string, message: string, credential_ids: list<int>}>}|array{error: array<string, mixed>}
     */
    public function actionCreate(): array
    {
        /** @var array<string, mixed> $body */
        $body = (array)\Yii::$app->request->bodyParams;

        $templateId = $this->templateIdFrom($body);
        if ($templateId === null) {
            return $this->error('job_template_id is required.', 422);
        }
        /** @var JobTemplate|null $template */
        $template = JobTemplate::findOne($templateId);

        if ($template === null) {
            return $this->error("Job template #{$templateId} not found.", 404);
        }

        if (!$this->userCan('job.launch')) {
            return $this->error('Forbidden.', 403);
        }

        $userId = $this->currentUserId();
        if ($userId === null || !$this->checker()->canOperateChildResource($userId, $template->project_id)) {
            return $this->error('Forbidden.', 403);
        }

        $overrides = $this->buildOverrides($body);
        $invalid = JobLaunchInput::errors($overrides);
        if ($invalid !== []) {
            return $this->errorWithDetails(JobLaunchInput::refusal($invalid), 422, ['fields' => $invalid]);
        }

        try {
            /** @var JobLaunchService $svc */
            $svc = \Yii::$app->get('jobLaunchService');
            $job = $svc->launch($template, $userId, $overrides);
            // The template's warnings, as the launch page shows them: jobs are never blocked by them.
            return $this->success($this->serializeJob($job, true), 201) + ['warnings' => JobTemplateWarnings::forTemplate($template)];
        } catch (JobLaunchRejectedException $e) {
            // The caller can fix it: a password answer sent as the placeholder, a survey field name to rename.
            return $this->error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            \Yii::error(sprintf(self::LAUNCH_FAILED_LOG, JobLaunchService::failureReason($e)), __CLASS__);
            return $this->error('Launch failed.', 500);
        }
    }

    /**
     * @return array{data: mixed}|array{error: array<string, mixed>}
     */
    public function actionCancel(int $id): array
    {
        $job = $this->findJob($id);

        if (!$this->userCan('job.cancel')) {
            return $this->error('Forbidden.', 403);
        }

        // Access before state, so a caller without access learns nothing
        // about the job's status.
        $denied = $this->denyJobAccess($job, true);
        if ($denied !== null) {
            return $denied;
        }

        if (!$job->isCancelable()) {
            return $this->error("Job #{$id} cannot be canceled in status '{$job->status}'.", 409);
        }

        // Single source of truth in JobCancellationService::cancel — the
        // conditional status change, the closing of a pending approval
        // request, the audit entries, the JOB_CANCELED notification AND the
        // advance of the parent workflow if the job was a child step. A job
        // that finished after it was loaded here is not canceled: 409, with
        // the status it has now.
        /** @var JobCancellationService $cancellation */
        $cancellation = \Yii::$app->get('jobCancellationService');
        if (!$cancellation->cancel($job, $this->currentUserId())) {
            return $this->errorWithDetails(
                JobCancellationService::notCanceledMessage($job),
                409,
                ['status' => $job->status]
            );
        }

        return $this->success($this->serializeJob($job, true));
    }

    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionArtifacts(int $id): array
    {
        $job = $this->findJob($id);
        $denied = $this->denyJobAccess($job, false);
        if ($denied !== null) {
            return $denied;
        }

        /** @var ArtifactService $svc */
        $svc = \Yii::$app->get('artifactService');
        $artifacts = $svc->getArtifacts($job);

        return $this->success(array_map(
            fn (JobArtifact $a) => $this->serializeArtifact($a, $svc),
            $artifacts
        ));
    }

    /**
     * @return \yii\web\Response|array{error: array{message: string}}
     */
    public function actionDownloadArtifact(int $id, int $artifact_id): \yii\web\Response|array
    {
        $job = $this->findJob($id);
        $denied = $this->denyJobAccess($job, false);
        if ($denied !== null) {
            return $denied;
        }

        /** @var JobArtifact|null $artifact */
        $artifact = JobArtifact::findOne(['id' => $artifact_id, 'job_id' => $id]);
        if ($artifact === null) {
            return $this->error('Artifact not found.', 404);
        }

        /** @var ArtifactService $svc */
        $svc = \Yii::$app->get('artifactService');
        $file = $svc->openFile($artifact);
        if (is_string($file)) {
            return $this->error($file, 404);
        }

        $request = \Yii::$app->request;
        assert($request instanceof \yii\web\Request);
        $inlineRequested = $request->getQueryParam('inline') === '1';
        $isImage = $svc->isImageType($artifact->mime_type);
        $isFrame = $svc->isInlineFrameType($artifact->mime_type);
        $inline = $inlineRequested && ($isImage || $isFrame);

        $response = \Yii::$app->response;
        assert($response instanceof \yii\web\Response);

        // PDF + inline: serve with a hardened CSP so embedded JavaScript in the
        // document cannot escape the sandboxed <iframe> into the parent page.
        // The empty "sandbox" directive disables scripts, forms, top-navigation
        // and pointer-lock. X-Frame-Options keeps the response framable from
        // our own origin (the job-view page) but blocks cross-origin embedding.
        if ($inline && $isFrame) {
            $response->headers->set(
                'Content-Security-Policy',
                "default-src 'none'; object-src 'self'; plugin-types application/pdf; sandbox;"
            );
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        return $response->sendStreamAsFile(
            $file,
            $artifact->display_name,
            ['mimeType' => $artifact->mime_type, 'inline' => $inline]
        );
    }

    /**
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionArtifactContent(int $id, int $artifact_id): array
    {
        $job = $this->findJob($id);
        $denied = $this->denyJobAccess($job, false);
        if ($denied !== null) {
            return $denied;
        }

        /** @var JobArtifact|null $artifact */
        $artifact = JobArtifact::findOne(['id' => $artifact_id, 'job_id' => $id]);
        if ($artifact === null) {
            return $this->error('Artifact not found.', 404);
        }

        /** @var ArtifactService $svc */
        $svc = \Yii::$app->get('artifactService');
        if (!$svc->isPreviewable($artifact->mime_type)) {
            return $this->error('Artifact type is not previewable.', 415);
        }

        $content = $svc->getArtifactContent($artifact);
        if ($content === null) {
            return $this->error(ArtifactService::FILE_UNREADABLE, 404);
        }

        return $this->success([
            'id' => $artifact->id,
            'display_name' => $artifact->display_name,
            'mime_type' => $artifact->mime_type,
            'content' => $content,
        ]);
    }

    /**
     * @return \yii\web\Response|array{error: array{message: string}}
     */
    public function actionDownloadAllArtifacts(int $id): \yii\web\Response|array
    {
        $job = $this->findJob($id);
        $denied = $this->denyJobAccess($job, false);
        if ($denied !== null) {
            return $denied;
        }

        /** @var ArtifactService $svc */
        $svc = \Yii::$app->get('artifactService');
        $zipPath = $svc->createZipArchive($job);
        if ($zipPath === null) {
            return $this->error(ArtifactService::NOTHING_TO_DOWNLOAD, 404);
        }

        register_shutdown_function(static function () use ($zipPath): void {
            if (file_exists($zipPath)) {
                unlink($zipPath);
            }
        });

        $response = \Yii::$app->response;
        assert($response instanceof \yii\web\Response);
        return $response->sendFile(
            $zipPath,
            "job-{$id}-artifacts.zip",
            ['mimeType' => 'application/zip', 'inline' => false]
        );
    }

    /**
     * The launch overrides of the request body. extra_vars goes to the launch
     * as sent, a JSON object (decoded) or a JSON string: the launch refuses
     * values JSON cannot hold (422) in either form. limit and verbosity go as
     * sent too, whenever they are set, for JobLaunchInput to check, which
     * refuses a list or an object also when it is empty ([] or {}): the
     * launch makes text of the limit and reads the verbosity as the job
     * record's integer rule does, and takes an empty one ("") for none.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function buildOverrides(#[\SensitiveParameter] array $body): array
    {
        $overrides = [];
        if (!empty($body['extra_vars'])) {
            $overrides['extra_vars'] = $body['extra_vars'];
        }
        if (isset($body['limit'])) {
            $overrides['limit'] = $body['limit'];
        }
        if (isset($body['verbosity'])) {
            $overrides['verbosity'] = $body['verbosity'];
        }
        if (!empty($body['check_mode'])) {
            $overrides['check_mode'] = 1;
        }
        return $overrides;
    }

    /**
     * job_template_id, as in the Job response; template_id is the older name.
     * Read as the integer rule reads an ID (SubmittedId), never cast: null,
     * as for a missing ID, for anything but a positive whole number, such as
     * 12.5 or "12.5", which the cast cut to 12, and a JSON number beyond the
     * int range (1e30, 9223372036854775808, 1e999), a float whose cast warns
     * on PHP 8.5 and answered 500.
     *
     * @param array<string, mixed> $body
     */
    private function templateIdFrom(#[\SensitiveParameter] array $body): ?int
    {
        $id = SubmittedId::of($body['job_template_id'] ?? $body['template_id'] ?? null);

        return $id !== null && $id > 0 ? $id : null;
    }

    /**
     * 403 unless the caller may view (or operate) the job. A job follows its
     * template's project; a job without a template (the placeholder of a
     * workflow approval step, or the history of a purged template) is not
     * global: see WorkflowAccessChecker::canAccessJob().
     *
     * @return array{error: array{message: string}}|null
     */
    private function denyJobAccess(Job $job, bool $operate): ?array
    {
        $userId = $this->currentUserId();
        /** @var WorkflowAccessChecker $access */
        $access = \Yii::$app->get('workflowAccessChecker');
        if ($userId !== null && $access->canAccessJob($userId, $job, $operate)) {
            return null;
        }

        return $this->error('Forbidden.', 403);
    }

    private function findJob(int $id): Job
    {
        /** @var Job|null $job */
        $job = Job::findOne($id);
        if ($job === null) {
            throw new NotFoundHttpException("Job #{$id} not found.");
        }
        return $job;
    }

    /**
     * The Job fields; $detail adds those of JobDetail: the job's credentials
     * (names and roles, never secrets), its approval request
     * (approval_request_id), and the workflow run and step execution it was
     * created for (workflow_job_id, workflow_job_step_id), each null when
     * there is none or the caller may not see it
     * (ApprovalRequestContexts::forJob()). Single-job responses only, so the
     * list needs no extra queries. $artifactCount: the job's artifacts as the
     * list counted them for all its jobs at once; null counts them here.
     * $inventory: the inventory the job was launched with, as the list read
     * it for all its jobs at once; null reads it here (JobInventory::ofJob()).
     * $recoveredBy: the runs that recovered the failures among the list's
     * jobs, as the list read them for all its jobs at once; null reads the
     * job's own here, which asks only for a failure.
     *
     * @param array<int, int>|null $recoveredBy failure ID => recovering job ID
     * @return array<string, mixed>
     */
    private function serializeJob(Job $job, bool $detail = false, ?int $artifactCount = null, ?JobInventory $inventory = null, ?array $recoveredBy = null): array
    {
        $recoveredBy ??= RecoveredFailures::recoveredBy([$job]);
        $data = [
            'id' => $job->id,
            'status' => $job->status,
            'job_template_id' => $job->job_template_id,
            'template_name' => $job->jobTemplate->name ?? null,
        ] + ($inventory ?? JobInventory::ofJob($job))->apiFields() + [
            'launched_by' => $job->launcher->username ?? null,
            'extra_vars' => $job->extra_vars ? json_decode($job->extra_vars, true) : null,
            'limit' => $job->limit,
            'verbosity' => $job->verbosity,
            'check_mode' => (bool)$job->check_mode,
            'exit_code' => $job->exit_code,
            'recovered_by_job_id' => $recoveredBy[(int)$job->id] ?? null,
            'scm_revision' => $job->scm_revision,
            'execution_command' => $job->execution_command,
            'artifact_count' => $artifactCount ?? (int)$job->getArtifacts()->count(),
            'queued_at' => $job->queued_at,
            'started_at' => $job->started_at,
            'finished_at' => $job->finished_at,
            'created_at' => $job->created_at,
        ];
        if ($detail) {
            /** @var \app\services\JobCredentialResolver $resolver */
            $resolver = \Yii::$app->get('jobCredentialResolver');
            $data['credentials'] = $resolver->describe($job->decodedRunnerPayload());
            $data += JobCommit::ofJob($job, $this->currentUserId())->apiFields();
            /** @var ApprovalRequestContexts $contexts */
            $contexts = \Yii::$app->get('approvalRequestContexts');
            $data += $contexts->forJob($job, Viewer::current())->apiFields();
        }

        return $data;
    }

    /**
     * @return array{id: int, display_name: string, mime_type: string, size_bytes: int, previewable: bool, image: bool, inline_frame: bool, created_at: int}
     */
    private function serializeArtifact(JobArtifact $artifact, ArtifactService $svc): array
    {
        return [
            'id' => $artifact->id,
            'display_name' => $artifact->display_name,
            'mime_type' => $artifact->mime_type,
            'size_bytes' => $artifact->size_bytes,
            'previewable' => $svc->isPreviewable($artifact->mime_type),
            'image' => $svc->isImageType($artifact->mime_type),
            'inline_frame' => $svc->isInlineFrameType($artifact->mime_type),
            'created_at' => $artifact->created_at,
        ];
    }
}
