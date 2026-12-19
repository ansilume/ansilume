<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * Immutable audit record. Never update — only insert.
 *
 * @property int         $id
 * @property int|null    $user_id
 * @property string      $action
 * @property string|null $object_type
 * @property int|null    $object_id
 * @property string|null $metadata    JSON context, no raw secrets
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property int         $created_at
 *
 * @property User|null   $user
 */
class AuditLog extends ActiveRecord
{
    // -- User actions ----------------------------------------------------------
    public const ACTION_USER_LOGIN = 'user.login';
    public const ACTION_USER_LOGOUT = 'user.logout';
    public const ACTION_USER_LOGIN_FAILED = 'user.login.failed';
    /** A sign-in refused by the throttle of failed sign-ins (LoginRateLimiter) before any password check. */
    public const ACTION_USER_LOGIN_THROTTLED = 'user.login.throttled';
    /** Counters of the sign-in throttle cleared by `php yii login/unthrottle` (LoginController). */
    public const ACTION_USER_LOGIN_UNTHROTTLED = 'user.login.unthrottled';
    public const ACTION_USER_CREATED = 'user.created';
    public const ACTION_USER_UPDATED = 'user.updated';
    public const ACTION_USER_DELETED = 'user.deleted';
    public const ACTION_USER_STATUS_CHANGED = 'user.status_changed';

    // -- Project actions -------------------------------------------------------
    public const ACTION_PROJECT_CREATED = 'project.created';
    public const ACTION_PROJECT_UPDATED = 'project.updated';
    public const ACTION_PROJECT_DELETED = 'project.deleted';
    public const ACTION_PROJECT_SYNCED = 'project.synced';
    public const ACTION_PROJECT_LINTED = 'project.linted';
    public const ACTION_PROJECT_VAULT_SCANNED = 'project.vault-scanned';
    public const ACTION_PROJECT_VAULT_SOURCE_CHANGED = 'project.vault-source-changed';
    /**
     * A read of a project file through the reader page or the API
     * (ProjectFileReader::readAndAudit()), refusals included: the path, the
     * commit, the size, the outcome and the channel, never the content.
     */
    public const ACTION_PROJECT_FILE_READ = 'project.file-read';

    // -- Inventory actions -----------------------------------------------------
    public const ACTION_INVENTORY_CREATED = 'inventory.created';
    public const ACTION_INVENTORY_UPDATED = 'inventory.updated';
    public const ACTION_INVENTORY_DELETED = 'inventory.deleted';

    // -- Credential actions ----------------------------------------------------
    public const ACTION_CREDENTIAL_CREATED = 'credential.created';
    public const ACTION_CREDENTIAL_UPDATED = 'credential.updated';
    public const ACTION_CREDENTIAL_DELETED = 'credential.deleted';

    // -- Job template actions --------------------------------------------------
    public const ACTION_TEMPLATE_CREATED = 'job-template.created';
    public const ACTION_TEMPLATE_UPDATED = 'job-template.updated';
    public const ACTION_TEMPLATE_DELETED = 'job-template.deleted';
    public const ACTION_TEMPLATE_TRIGGER_TOKEN_GENERATED = 'job-template.trigger-token.generated';
    public const ACTION_TEMPLATE_TRIGGER_TOKEN_REVOKED = 'job-template.trigger-token.revoked';

    // -- Job actions -----------------------------------------------------------
    public const ACTION_JOB_LAUNCHED = 'job.launched';
    public const ACTION_JOB_CANCELED = 'job.canceled';
    public const ACTION_JOB_STARTED = 'job.started';
    public const ACTION_JOB_FINISHED = 'job.finished';
    public const ACTION_JOB_RECLAIMED = 'job.reclaimed';
    public const ACTION_JOB_REQUEUED = 'job.requeued';

    // -- Artifact actions ------------------------------------------------------
    public const ACTION_ARTIFACT_EXPIRED = 'artifact.expired';
    public const ACTION_ARTIFACT_ORPHAN_REMOVED = 'artifact.orphan-removed';
    public const ACTION_ARTIFACT_QUOTA_TRIMMED = 'artifact.quota_trimmed';

    // -- Team actions ----------------------------------------------------------
    public const ACTION_TEAM_CREATED = 'team.created';
    public const ACTION_TEAM_UPDATED = 'team.updated';
    public const ACTION_TEAM_DELETED = 'team.deleted';
    public const ACTION_TEAM_MEMBER_ADDED = 'team.member.added';
    public const ACTION_TEAM_MEMBER_REMOVED = 'team.member.removed';
    public const ACTION_TEAM_PROJECT_ADDED = 'team.project.added';
    public const ACTION_TEAM_PROJECT_REMOVED = 'team.project.removed';

    // -- Schedule actions ------------------------------------------------------
    public const ACTION_SCHEDULE_CREATED = 'schedule.created';
    public const ACTION_SCHEDULE_UPDATED = 'schedule.updated';
    public const ACTION_SCHEDULE_DELETED = 'schedule.deleted';
    public const ACTION_SCHEDULE_TOGGLED = 'schedule.toggled';

    // -- Runner group actions --------------------------------------------------
    public const ACTION_RUNNER_GROUP_CREATED = 'runner-group.created';
    public const ACTION_RUNNER_GROUP_UPDATED = 'runner-group.updated';
    public const ACTION_RUNNER_GROUP_DELETED = 'runner-group.deleted';

    // -- Runner actions --------------------------------------------------------
    public const ACTION_RUNNER_CREATED = 'runner.created';
    public const ACTION_RUNNER_UPDATED = 'runner.updated';
    public const ACTION_RUNNER_DELETED = 'runner.deleted';
    public const ACTION_RUNNER_TOKEN_REGENERATED = 'runner.token.regenerated';
    /** Self-registration issued a new token to an existing runner, revoking the old one. */
    public const ACTION_RUNNER_REREGISTERED = 'runner.reregistered';

    // -- Webhook actions -------------------------------------------------------
    public const ACTION_WEBHOOK_CREATED = 'webhook.created';
    public const ACTION_WEBHOOK_UPDATED = 'webhook.updated';
    public const ACTION_WEBHOOK_DELETED = 'webhook.deleted';

    // -- Approval actions ------------------------------------------------------
    public const ACTION_APPROVAL_RULE_CREATED = 'approval-rule.created';
    public const ACTION_APPROVAL_RULE_UPDATED = 'approval-rule.updated';
    public const ACTION_APPROVAL_RULE_DELETED = 'approval-rule.deleted';
    public const ACTION_APPROVAL_REQUESTED = 'approval.requested';
    public const ACTION_APPROVAL_DECIDED = 'approval.decided';
    public const ACTION_APPROVAL_TIMED_OUT = 'approval.timed_out';
    public const ACTION_APPROVAL_CANCELED = 'approval.canceled';

    // -- Workflow actions ------------------------------------------------------
    public const ACTION_WORKFLOW_TEMPLATE_CREATED = 'workflow-template.created';
    public const ACTION_WORKFLOW_TEMPLATE_UPDATED = 'workflow-template.updated';
    public const ACTION_WORKFLOW_TEMPLATE_DELETED = 'workflow-template.deleted';
    public const ACTION_WORKFLOW_LAUNCHED = 'workflow.launched';
    public const ACTION_WORKFLOW_COMPLETED = 'workflow.completed';
    public const ACTION_WORKFLOW_FAILED = 'workflow.failed';
    public const ACTION_WORKFLOW_CANCELED = 'workflow.canceled';
    public const ACTION_WORKFLOW_STEP_STARTED = 'workflow.step.started';
    public const ACTION_WORKFLOW_STEP_COMPLETED = 'workflow.step.completed';
    public const ACTION_WORKFLOW_STEP_RESUMED = 'workflow.step.resumed';
    public const ACTION_WORKFLOW_TEMPLATE_TRIGGER_TOKEN_GENERATED = 'workflow-template.trigger-token.generated';
    public const ACTION_WORKFLOW_TEMPLATE_TRIGGER_TOKEN_REVOKED = 'workflow-template.trigger-token.revoked';
    public const ACTION_WORKFLOW_TEMPLATE_STEP_ADDED = 'workflow-template.step.added';
    public const ACTION_WORKFLOW_TEMPLATE_STEP_REMOVED = 'workflow-template.step.removed';
    public const ACTION_WORKFLOW_TEMPLATE_STEP_MOVED = 'workflow-template.step.moved';
    /** A step was edited in place: it keeps its ID; the entry lists what changed (WorkflowStepWriteService). */
    public const ACTION_WORKFLOW_TEMPLATE_STEP_UPDATED = 'workflow-template.step.updated';
    public const ACTION_WORKFLOW_LAUNCH_DENIED = 'workflow.launch.denied';
    public const ACTION_WORKFLOW_STEP_DENIED = 'workflow.step.denied';
    public const ACTION_TRIGGER_DENIED = 'trigger.denied';
    /** An inbound trigger launched a job or workflow; records how the token was sent, never the token. */
    public const ACTION_TRIGGER_FIRED = 'trigger.fired';
    public const ACTION_SCHEDULE_LAUNCH_DENIED = 'schedule.launch.denied';

    // -- Notification template actions -----------------------------------------
    public const ACTION_NOTIFICATION_TEMPLATE_CREATED = 'notification-template.created';
    public const ACTION_NOTIFICATION_TEMPLATE_UPDATED = 'notification-template.updated';
    public const ACTION_NOTIFICATION_TEMPLATE_DELETED = 'notification-template.deleted';

    // -- Notification dispatch (per-channel-delivery audit) --------------------
    public const ACTION_NOTIFICATION_DISPATCHED = 'notification.dispatched';
    public const ACTION_NOTIFICATION_FAILED = 'notification.failed';
    /** A queued delivery was not sent: the user its template delivers as may no longer see its event (reason). */
    public const ACTION_NOTIFICATION_SKIPPED = 'notification.skipped';
    /**
     * An event a template got no delivery of, because it got one of the
     * same event a moment before (NotificationOutbox::THROTTLE_SECONDS):
     * each call with an unknown trigger token after the first in 300 seconds.
     */
    public const ACTION_NOTIFICATION_THROTTLED = 'notification.throttled';

    // -- API token actions -----------------------------------------------------
    public const ACTION_API_TOKEN_CREATED = 'api-token.created';
    public const ACTION_API_TOKEN_DELETED = 'api-token.deleted';

    // -- Password actions -------------------------------------------------------
    public const ACTION_PASSWORD_CHANGED = 'password.changed';
    public const ACTION_PASSWORD_RESET_REQUESTED = 'password-reset.requested';
    public const ACTION_PASSWORD_RESET_COMPLETED = 'password-reset.completed';

    // -- MFA actions -----------------------------------------------------------
    public const ACTION_MFA_ENABLED = 'mfa.enabled';
    public const ACTION_MFA_DISABLED = 'mfa.disabled';

    // -- Role (RBAC) actions ---------------------------------------------------
    public const ACTION_ROLE_CREATED = 'role.created';
    public const ACTION_ROLE_UPDATED = 'role.updated';
    public const ACTION_ROLE_DELETED = 'role.deleted';

    // -- LDAP / directory integration actions ----------------------------------
    public const ACTION_LDAP_USER_PROVISIONED = 'ldap.user.provisioned';
    public const ACTION_LDAP_USER_SYNCED = 'ldap.user.synced';
    public const ACTION_LDAP_USER_DISABLED = 'ldap.user.disabled';
    public const ACTION_LDAP_USER_REENABLED = 'ldap.user.reenabled';
    public const ACTION_LDAP_LOGIN_FAILED = 'ldap.login.failed';
    public const ACTION_LDAP_ROLES_CHANGED = 'ldap.user.roles_changed';
    public const ACTION_LDAP_TEST_PERFORMED = 'ldap.test.performed';
    /**
     * A directory entry whose username is that of an LDAP account with another
     * LDAP UID: the account is not taken over (LdapUserProvisioner::UID_CONFLICT).
     */
    public const ACTION_LDAP_UID_MISMATCH = 'ldap.user.uid_mismatch';
    /**
     * ldap/sync stopped before it changed anything: it would have disabled
     * more of the active LDAP accounts as missing than
     * LDAP_SYNC_MAX_MISSING_PERCENT allows (LdapSyncPlan::GUARD_REFUSED).
     */
    public const ACTION_LDAP_SYNC_REFUSED = 'ldap.sync.refused';

    public static function tableName(): string
    {
        return '{{%audit_log}}';
    }

    /**
     * Audit logs are append-only; disable update.
     *
     * @param bool $runValidation
     * @param string[]|null $attributeNames
     */
    public function update($runValidation = true, $attributeNames = null): never
    {
        throw new \LogicException('AuditLog records are immutable.');
    }

    public function rules(): array
    {
        return [
            [['action'], 'required'],
            [['action'], 'string', 'max' => 128],
            [['object_type'], 'string', 'max' => 64],
            [['ip_address'], 'string', 'max' => 45],
            [['user_agent'], 'string', 'max' => 512],
            [['metadata'], 'string', 'max' => 65535],
            [['user_id', 'object_id'], 'integer'],
        ];
    }

    public function getUser(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    /**
     * Latest occurrence and recent count of one action per object, in one
     * grouped query (idx_audit_log_object).
     *
     * @param list<int> $objectIds
     * @return array<int, array{last_at: int, recent: int}> keyed by object id;
     *         objects without any entry are missing
     */
    public static function summarizeByObject(string $action, string $objectType, array $objectIds, int $since): array
    {
        if ($objectIds === []) {
            return [];
        }

        $rows = (new \yii\db\Query())
            ->select([
                'object_id',
                'last_at' => 'MAX(created_at)',
                'recent' => 'SUM(CASE WHEN created_at >= :since THEN 1 ELSE 0 END)',
            ])
            ->from(self::tableName())
            ->where(['action' => $action, 'object_type' => $objectType, 'object_id' => $objectIds])
            ->groupBy('object_id')
            ->addParams([':since' => $since])
            ->all();

        $summary = [];
        foreach ($rows as $row) {
            $summary[(int)$row['object_id']] = ['last_at' => (int)$row['last_at'], 'recent' => (int)$row['recent']];
        }

        return $summary;
    }
}
