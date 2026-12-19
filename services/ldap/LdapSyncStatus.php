<?php

declare(strict_types=1);

namespace app\services\ldap;

use yii\db\Connection;

/**
 * When ldap/sync last ran and last succeeded, kept in the one row of
 * ldap_sync_status (m000100). Offboarding depends on that run: between two
 * runs an account the directory disabled or no longer has keeps its
 * sessions and API tokens. ldap/sync records every run with LDAP enabled
 * that is no dry run; bin/diagnose warns from it, and /metrics gives
 * ansilume_ldap_sync_last_success_timestamp for an alert. Up to 2.18.0
 * nothing showed when the sync last ran, and a cron line that stopped or
 * kept failing went unnoticed.
 */
final class LdapSyncStatus
{
    public const TABLE = '{{%ldap_sync_status}}';

    /** The one row's ID. */
    private const ROW = 1;

    /**
     * How long after the last success bin/diagnose warns: a day and an
     * hour, so that a nightly run that is a little late is no alarm.
     */
    public const STALE_AFTER_SECONDS = 90000;

    /** bin/diagnose, while LDAP is enabled and no run of ldap/sync succeeded yet. */
    public const NEVER_SUCCEEDED = 'No ldap/sync has succeeded yet: accounts the directory disabled or no longer has keep their sessions and API tokens. Schedule it in cron (docs/ldap.md, "Console commands").';

    /** bin/diagnose: the last success is older than STALE_AFTER_SECONDS. */
    public const STALE = 'The last successful ldap/sync ended %d hour(s) ago (%s UTC): check its cron line and its log (docs/ldap.md, "Console commands").';

    /** bin/diagnose: the last run failed, after a success that is still recent. */
    public const LAST_RUN_FAILED = 'The last ldap/sync (%s UTC) exited with %d; the last successful one ended %s UTC: see its log.';

    /** bin/diagnose: the last run succeeded recently. */
    public const SUCCEEDED = 'Last successful ldap/sync ended %s UTC (%d hour(s) ago).';

    /** ldap/sync, when the run cannot be recorded; the run's exit code stays. */
    public const RECORD_FAILED = "[ldap] Could not record this run in ldap_sync_status (%s): bin/diagnose and /metrics do not see it.\n";

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Records a run that ended at $now with $exitCode: its time and code,
     * and its time as the last success when the code is 0.
     */
    public function record(int $exitCode, int $now): void
    {
        $update = ['last_run_at' => $now, 'last_exit_code' => $exitCode];
        if ($exitCode === 0) {
            $update['last_success_at'] = $now;
        }
        $this->db->createCommand()->upsert(
            self::TABLE,
            ['id' => self::ROW, 'last_run_at' => $now, 'last_exit_code' => $exitCode, 'last_success_at' => $exitCode === 0 ? $now : null],
            $update,
        )->execute();
    }

    /**
     * The recorded runs; null before the first.
     *
     * @return array{last_run_at: int, last_exit_code: int, last_success_at: int|null}|null
     */
    public function read(): ?array
    {
        $row = (new \yii\db\Query())
            ->select(['last_run_at', 'last_exit_code', 'last_success_at'])
            ->from(self::TABLE)
            ->where(['id' => self::ROW])
            ->one($this->db);
        if (!is_array($row)) {
            return null;
        }

        return [
            'last_run_at' => (int)$row['last_run_at'],
            'last_exit_code' => (int)$row['last_exit_code'],
            'last_success_at' => $row['last_success_at'] === null ? null : (int)$row['last_success_at'],
        ];
    }

    /**
     * What bin/diagnose says of $status at $now, while LDAP is enabled:
     * 'warn' when no run succeeded, the last success is older than
     * STALE_AFTER_SECONDS or the last run failed; 'ok' otherwise.
     *
     * @param array{last_run_at: int, last_exit_code: int, last_success_at: int|null}|null $status
     * @return array{level: 'ok'|'warn', text: string}
     */
    public static function assess(?array $status, int $now): array
    {
        $success = $status['last_success_at'] ?? null;
        if ($status === null || $success === null) {
            return ['level' => 'warn', 'text' => self::NEVER_SUCCEEDED];
        }
        $hours = intdiv(max(0, $now - $success), 3600);
        if ($now - $success > self::STALE_AFTER_SECONDS) {
            return ['level' => 'warn', 'text' => sprintf(self::STALE, $hours, self::utc($success))];
        }
        if ($status['last_exit_code'] !== 0) {
            return ['level' => 'warn', 'text' => sprintf(self::LAST_RUN_FAILED, self::utc($status['last_run_at']), $status['last_exit_code'], self::utc($success))];
        }

        return ['level' => 'ok', 'text' => sprintf(self::SUCCEEDED, self::utc($success), $hours)];
    }

    private static function utc(int $time): string
    {
        return gmdate('Y-m-d H:i', $time);
    }
}
