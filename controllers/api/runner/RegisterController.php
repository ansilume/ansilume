<?php

declare(strict_types=1);

namespace app\controllers\api\runner;

use app\models\AuditLog;
use app\models\Runner;
use app\models\RunnerGroup;
use app\models\User;
use yii\filters\ContentNegotiator;
use yii\web\Controller;
use yii\web\Response;

/**
 * Runner self-registration API.
 *
 * POST /api/runner/v1/register
 *
 * A runner that has no pre-configured token can call this endpoint with a
 * shared bootstrap secret to obtain a token automatically.  The endpoint
 * creates (or resets the token of) a runner record named after the caller.
 * Both are audited (runner.created / runner.reregistered); a reset revokes
 * the runner's previous token. Rejected attempts are not audited, because
 * the endpoint is unauthenticated and they would let anyone flood the log.
 *
 * The optional "group" field specifies the target runner group by name.
 * If omitted or empty, the runner is placed in the "default" group (created
 * automatically if it does not exist).
 *
 * Protected by RUNNER_BOOTSTRAP_SECRET from the environment.  If that
 * variable is not set or empty the endpoint returns 403.
 */
class RegisterController extends Controller
{
    /** 403: the server has no bootstrap secret. */
    public const NOT_ENABLED = 'Runner self-registration is not enabled (RUNNER_BOOTSTRAP_SECRET not set).';

    /** 403: the request's bootstrap secret is not the server's. */
    public const INVALID_BOOTSTRAP_SECRET = 'Invalid bootstrap secret.';

    /** 400: the request names no runner. */
    public const NAME_REQUIRED = 'Runner name is required.';

    /** 503: the initial setup has not created a user yet. */
    public const NO_USERS_YET = 'No users exist yet. Run setup/admin first.';

    /** 400, sprintf: the runner group's name. */
    public const GROUP_NOT_FOUND = 'Runner group "%s" not found.';

    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return [
            'contentNegotiator' => [
                'class' => ContentNegotiator::class,
                'formats' => ['application/json' => Response::FORMAT_JSON],
            ],
        ];
    }

    /**
     * POST /api/runner/v1/register
     * Body: { name: "runner-1", bootstrap_secret: "...", group: "my-group" }
     *
     * The "group" field is optional. If provided, the runner is placed in the
     * named group (which must already exist). If omitted, "default" is used.
     *
     * @return array{ok: bool, error?: string, data?: array{runner_id: int, runner_name: string, group_id: int, group_name: string, token: string}}
     */
    public function actionRegister(): array
    {
        $bootstrapSecret = (string)($_ENV['RUNNER_BOOTSTRAP_SECRET'] ?? '');
        if ($bootstrapSecret === '') {
            \Yii::$app->response->statusCode = 403;
            return ['ok' => false, 'error' => self::NOT_ENABLED];
        }

        $body = (array)\Yii::$app->request->bodyParams;
        $name = trim((string)($body['name'] ?? ''));
        $secret = (string)($body['bootstrap_secret'] ?? '');
        $groupName = trim((string)($body['group'] ?? ''));

        if (!hash_equals($bootstrapSecret, $secret)) {
            \Yii::$app->response->statusCode = 403;
            return ['ok' => false, 'error' => self::INVALID_BOOTSTRAP_SECRET];
        }

        if ($name === '') {
            \Yii::$app->response->statusCode = 400;
            return ['ok' => false, 'error' => self::NAME_REQUIRED];
        }

        $systemUserId = $this->resolveSystemUserId();
        if ($systemUserId === null) {
            \Yii::$app->response->statusCode = 503;
            return ['ok' => false, 'error' => self::NO_USERS_YET];
        }

        $group = $this->resolveGroup($groupName, $systemUserId);
        if ($group === null) {
            \Yii::$app->response->statusCode = 400;
            return ['ok' => false, 'error' => sprintf(self::GROUP_NOT_FOUND, $groupName)];
        }

        /** @var Runner|null $existing */
        $existing = Runner::findOne(['runner_group_id' => $group->id, 'name' => $name]);
        $wasOnline = $existing !== null && $existing->isOnline();
        $previousLastSeen = $existing?->last_seen_at;

        [$runner, $rawToken] = $this->upsertRunner(
            $existing,
            $group->id,
            $name,
            $systemUserId,
            $this->extractReportedVersion($body),
        );
        $this->auditRegistration($runner, $group, $existing !== null, $wasOnline, $previousLastSeen);
        // The bootstrap secret and the new token travel in this request too.
        $transport = $runner->transportChanges($_SERVER, time());
        if ($transport !== []) {
            Runner::updateAll($transport, ['id' => $runner->id]);
        }

        return [
            'ok' => true,
            'data' => [
                'runner_id' => $runner->id,
                'runner_name' => $runner->name,
                'group_id' => $group->id,
                'group_name' => $group->name,
                'token' => $rawToken,
            ],
        ];
    }

    /**
     * Resolve the target runner group by name.
     * If no name is provided, use "default" (auto-create if missing).
     * If a name is provided, look it up (do NOT auto-create user-specified groups).
     */
    private function resolveGroup(string $groupName, int $systemUserId): ?RunnerGroup
    {
        if ($groupName === '') {
            return $this->ensureDefaultGroup($systemUserId);
        }

        return RunnerGroup::findOne(['name' => $groupName]);
    }

    private function resolveSystemUserId(): ?int
    {
        $user = User::find()
            ->where(['is_superadmin' => 1])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        if ($user === null) {
            $user = User::find()->orderBy(['id' => SORT_ASC])->one();
        }

        return $user?->id;
    }

    private function ensureDefaultGroup(int $createdBy): RunnerGroup
    {
        /** @var RunnerGroup|null $group */
        $group = RunnerGroup::findOne(['name' => 'default']);
        if ($group !== null) {
            return $group;
        }

        $group = new RunnerGroup();
        $group->name = 'default';
        $group->description = 'Default runner group (auto-created)';
        $group->created_by = $createdBy;
        if (!$group->save()) {
            throw new \RuntimeException('Failed to create default runner group: ' . json_encode($group->errors));
        }

        // Backfill seeded templates that were created before the first runner
        // registered (seeds ran when no runner group existed yet).
        $this->assignGroupToUnassignedSeededTemplates($group->id);

        return $group;
    }

    /**
     * Assign the given runner group to seeded templates that have no group set.
     * Restricted to known seeded name prefixes to avoid silently touching
     * user-created templates.
     */
    private function assignGroupToUnassignedSeededTemplates(int $groupId): void
    {
        $prefixes = ['Selftest', 'Demo —'];
        $db = \Yii::$app->db;

        $conditions = array_map(
            fn ($p) => 'name LIKE ' . $db->quoteValue($p . '%'),
            $prefixes
        );
        $where = '(' . implode(' OR ', $conditions) . ')';

        $db->createCommand(
            "UPDATE {{%job_template}} SET runner_group_id = :gid WHERE runner_group_id IS NULL AND {$where}",
            [':gid' => $groupId]
        )->execute();
    }

    /**
     * Pull `software_version` out of the registration body, trimmed and
     * bounded to the 32-char column width. Returns null when the field
     * is missing, non-string, empty, or too long — the DB row then stays
     * at NULL ("unknown") and the first real heartbeat fills it in.
     *
     * @param array<string, mixed> $body
     */
    private function extractReportedVersion(#[\SensitiveParameter] array $body): ?string
    {
        $value = $body['software_version'] ?? null;
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > 32) {
            return null;
        }
        return $trimmed;
    }

    /**
     * Create a runner, or reset the token of the existing runner with this
     * name in this group. Never moves a runner between groups. Always
     * generates a fresh token so the caller gets one valid credential.
     *
     * @return array{0: Runner, 1: string}  [runner, rawToken]
     */
    private function upsertRunner(
        ?Runner $runner,
        int $groupId,
        string $name,
        int $createdBy,
        ?string $softwareVersion = null
    ): array {
        $token = Runner::generateToken();

        if ($runner === null) {
            $runner = new Runner();
            $runner->runner_group_id = $groupId;
            $runner->name = $name;
            $runner->created_by = $createdBy;
        }

        $runner->token_hash = $token['hash'];
        if ($softwareVersion !== null) {
            $runner->software_version = $softwareVersion;
        }
        if (!$runner->save()) {
            throw new \RuntimeException('Failed to save runner: ' . json_encode($runner->errors));
        }

        return [$runner, $token['raw']];
    }

    private function auditRegistration(
        Runner $runner,
        RunnerGroup $group,
        bool $existed,
        bool $wasOnline,
        ?int $previousLastSeen
    ): void {
        $context = [
            'name' => $runner->name,
            'group_id' => $group->id,
            'group_name' => $group->name,
            'source' => 'self-registration',
        ];
        $audit = \Yii::$app->get('auditService');

        if (!$existed) {
            $otherGroupIds = array_map('intval', Runner::find()
                ->select('runner_group_id')
                ->where(['name' => $runner->name])
                ->andWhere(['<>', 'id', $runner->id])
                ->column());
            if ($otherGroupIds !== []) {
                $context['other_group_ids'] = $otherGroupIds;
            }
            $audit->log(AuditLog::ACTION_RUNNER_CREATED, 'runner', $runner->id, null, $context);
            return;
        }

        $audit->log(AuditLog::ACTION_RUNNER_REREGISTERED, 'runner', $runner->id, null, $context + [
            'previous_token_revoked' => true,
            'was_online' => $wasOnline,
            'previous_last_seen_at' => $previousLastSeen,
            'software_version' => $runner->software_version,
        ]);
    }
}
