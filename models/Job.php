<?php

declare(strict_types=1);

namespace app\models;

use app\components\AnsiblePathValidator;
use app\models\traits\SealedSecretExtraVarsTrait;
use yii\db\ActiveRecord;

/**
 * @property int         $id
 * @property int|null    $job_template_id
 * @property string      $status
 * @property string|null $extra_vars       JSON; password answers show as SurveySecrets::PLACEHOLDER
 * @property string|null $limit
 * @property int|null    $verbosity
 * @property int         $check_mode          1 = dry run (--check --diff)
 * @property string|null $runner_payload      JSON snapshot
 * @property string|null $execution_command   Ansible command built at claim/run time
 * @property int         $launched_by
 * @property int|null    $queued_at
 * @property int|null    $started_at
 * @property int|null    $finished_at
 * @property int|null    $last_progress_at  Bumped by runner log/status posts; used for stale-job reclaim.
 * @property int|null    $timeout_minutes
 * @property int|null    $exit_code
 * @property string|null $scm_revision     The commit the job ran, as its runner reported it (JobRevision); null: none reported.
 * @property int         $attempt_count    Incremented each time JobReclaimService re-queues a stuck job.
 * @property int         $max_attempts     Hard limit on attempt_count; reclaim falls back to FAILED at this ceiling.
 * @property int|null    $pid
 * @property string|null $worker_id
 * @property int|null    $runner_id
 * @property int         $has_changes
 * @property int         $created_at
 * @property int         $updated_at
 *
 * @property JobTemplate|null $jobTemplate
 * @property User        $launcher
 * @property Runner|null          $runner
 * @property JobLog[]             $logs
 * @property JobHostSummary[]     $hostSummaries
 * @property JobArtifact[]        $artifacts
 * @property ApprovalRequest|null $approvalRequest the request of a job that waits or waited for an approval
 * @property WorkflowJobStep|null $workflowJobStep the workflow step execution the job was created for
 *
 * The sealed password answers (column secret_extra_vars) are read and
 * written only through getSealedSecretExtraVars() and
 * setSealedSecretExtraVars(), see SealedSecretExtraVarsTrait.
 */
class Job extends ActiveRecord
{
    use SealedSecretExtraVarsTrait;

    public const STATUS_PENDING = 'pending';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELED = 'canceled';
    public const STATUS_TIMED_OUT = 'timed_out';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_REJECTED = 'rejected';

    public static function tableName(): string
    {
        return '{{%job}}';
    }

    public function behaviors(): array
    {
        return [\yii\behaviors\TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['launched_by'], 'required'],
            [['job_template_id', 'launched_by'], 'integer'],
            [['exit_code'], 'integer', 'min' => -256, 'max' => 255],
            [['attempt_count', 'max_attempts'], 'integer', 'min' => 1],
            [['pid'], 'integer', 'min' => 0],
            [['timeout_minutes'], 'integer', 'min' => 0, 'max' => 1440],
            [['status'], 'in', 'range' => self::statuses()],
            [['extra_vars'], 'string', 'max' => 65535],
            [['runner_payload', 'execution_command'], 'string', 'max' => 1048576],
            [['extra_vars'], 'validateJson'],
            [['limit'], 'string', 'max' => 255],
            // A launch's limit (JobLaunchInput builds a new record): a job
            // stored with such a limit before the rule still saves every
            // status change, and the claim refuses its limit.
            [
                ['limit'],
                AnsiblePathValidator::class,
                'kind' => AnsiblePathValidator::KIND_LIMIT,
                'when' => fn (self $m): bool => $m->isNewRecord || $m->isAttributeChanged('limit', false),
            ],
            [['verbosity'], 'integer', 'min' => 0, 'max' => 5],
            [['check_mode'], 'boolean'],
        ];
    }

    public function validateJson(string $attribute): void
    {
        if (!empty($this->$attribute)) {
            json_decode((string)$this->$attribute);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->addError($attribute, ucfirst($attribute) . ' must be valid JSON.');
            }
        }
    }

    /**
     * @return string[]
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_QUEUED,
            self::STATUS_RUNNING,
            self::STATUS_SUCCEEDED,
            self::STATUS_FAILED,
            self::STATUS_CANCELED,
            self::STATUS_TIMED_OUT,
            self::STATUS_PENDING_APPROVAL,
            self::STATUS_REJECTED,
        ];
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [
            self::STATUS_SUCCEEDED,
            self::STATUS_FAILED,
            self::STATUS_CANCELED,
            self::STATUS_TIMED_OUT,
            self::STATUS_REJECTED,
        ], true);
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    /**
     * Whether this job reached a terminal negative outcome. Used by the
     * dashboard's "failed jobs" list and by the daily-failure stat so
     * timed-out runs show up alongside regular failures instead of being
     * invisible. The dedicated `timed_out` filter on /job/index still
     * matches the exact status so forensic filtering keeps working.
     */
    public function isTerminalFailure(): bool
    {
        return in_array($this->status, self::terminalFailureStatuses(), true);
    }

    /**
     * Status values that count as a terminal failure for aggregate views.
     * Keep in sync with the list above.
     *
     * @return string[]
     */
    public static function terminalFailureStatuses(): array
    {
        return [
            self::STATUS_FAILED,
            self::STATUS_TIMED_OUT,
        ];
    }

    public function isCancelable(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_QUEUED,
            self::STATUS_RUNNING,
            self::STATUS_PENDING_APPROVAL,
        ], true);
    }

    /**
     * The statuses of a job that has not started yet: a cancel stops it for
     * good, as no runner has claimed it. A running job is not among them.
     *
     * @return list<string>
     */
    public static function waitingStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_QUEUED,
            self::STATUS_PENDING_APPROVAL,
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => 'Pending',
            self::STATUS_QUEUED => 'Queued',
            self::STATUS_RUNNING => 'Running',
            self::STATUS_SUCCEEDED => 'Succeeded',
            self::STATUS_FAILED => 'Failed',
            self::STATUS_CANCELED => 'Canceled',
            self::STATUS_TIMED_OUT => 'Timed Out',
            self::STATUS_PENDING_APPROVAL => 'Awaiting Approval',
            self::STATUS_REJECTED => 'Rejected',
            default => $status,
        };
    }

    public static function statusCssClass(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING, self::STATUS_QUEUED => 'secondary',
            self::STATUS_RUNNING => 'primary',
            self::STATUS_SUCCEEDED => 'success',
            self::STATUS_FAILED => 'danger',
            self::STATUS_CANCELED => 'warning',
            self::STATUS_TIMED_OUT => 'danger',
            self::STATUS_PENDING_APPROVAL => 'info',
            self::STATUS_REJECTED => 'danger',
            default => 'secondary',
        };
    }

    /**
     * runner_payload key holding the job's credentials as launched (id, name,
     * type and role, no secrets), so deleted credentials can still be named.
     */
    public const PAYLOAD_CREDENTIAL_SNAPSHOT = 'credential_snapshot';

    /**
     * runner_payload key holding the name of the inventory the job was
     * launched with (next to inventory_id), so the job page names it as it
     * was then, also once the inventory is renamed or deleted. Stored for
     * the server only: the runner's claim payload has no such key. Jobs
     * launched before 2.12.0 have none (JobInventory).
     */
    public const PAYLOAD_INVENTORY_NAME = 'inventory_name';

    /**
     * The launch-time payload snapshot, or [] when missing or not valid JSON.
     *
     * @return array<string, mixed>
     */
    public function decodedRunnerPayload(): array
    {
        $decoded = json_decode((string)$this->runner_payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function getJobTemplate(): \yii\db\ActiveQuery
    {
        // Include soft-deleted templates so job history remains intact.
        return $this->hasOne(JobTemplate::class, ['id' => 'job_template_id'])
            ->where([]); // clear the default soft-delete scope
    }

    public function getLauncher(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'launched_by']);
    }

    public function getRunner(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Runner::class, ['id' => 'runner_id']);
    }

    public function getHostSummaries(): \yii\db\ActiveQuery
    {
        return $this->hasMany(JobHostSummary::class, ['job_id' => 'id'])->orderBy('host');
    }

    public function getLogs(): \yii\db\ActiveQuery
    {
        return $this->hasMany(JobLog::class, ['job_id' => 'id'])->orderBy('sequence ASC');
    }

    public function getArtifacts(): \yii\db\ActiveQuery
    {
        return $this->hasMany(JobArtifact::class, ['job_id' => 'id'])->orderBy('display_name ASC');
    }

    /**
     * The approval request of the job: of a job whose template has an
     * approval rule, or of the placeholder of a workflow approval step. A job
     * has at most one (approval_request.job_id is unique); null for a job that
     * never waited for an approval.
     */
    public function getApprovalRequest(): \yii\db\ActiveQuery
    {
        return $this->hasOne(ApprovalRequest::class, ['job_id' => 'id']);
    }

    /**
     * The workflow step execution the job was created for: the job of a job
     * step, or the placeholder of an approval step, which holds the step's
     * approval request and never runs. Every execution creates a job of its
     * own, so a job belongs to at most one; null for a job launched outside a
     * workflow. The execution outlives its step (see WorkflowJobStep).
     */
    public function getWorkflowJobStep(): \yii\db\ActiveQuery
    {
        return $this->hasOne(WorkflowJobStep::class, ['job_id' => 'id']);
    }
}
