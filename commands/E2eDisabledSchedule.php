<?php

declare(strict_types=1);

namespace app\commands;

use app\models\Schedule;

/**
 * A disabled E2E schedule, restored by name on every seed: the same row
 * comes back with the given job template, cron expression and owner, in UTC,
 * without extra vars, password answers, a last or a next run, so it never
 * comes due while the specs run.
 *
 * It is saved without validation: a fixture may hold a cron expression that
 * a save refuses, as versions up to 2.12.2 stored them (E2eRefusedCronSeeder).
 */
final class E2eDisabledSchedule
{
    public static function restore(string $name, int $templateId, string $cronExpression, int $userId): Schedule
    {
        $schedule = Schedule::findOne(['name' => $name]) ?? new Schedule();
        $schedule->name = $name;
        $schedule->job_template_id = $templateId;
        $schedule->cron_expression = $cronExpression;
        $schedule->timezone = 'UTC';
        $schedule->extra_vars = null;
        $schedule->setSealedSecretExtraVars(null);
        $schedule->enabled = false;
        $schedule->last_run_at = null;
        $schedule->next_run_at = null;
        $schedule->created_by = $userId;
        $schedule->save(false);

        return $schedule;
    }
}
