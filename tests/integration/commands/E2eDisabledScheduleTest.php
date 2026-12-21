<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\E2eDisabledSchedule;
use app\models\JobTemplate;
use app\models\Schedule;
use app\tests\integration\DbTestCase;

/**
 * The disabled E2E schedule that E2eRefusedCronSeeder and
 * E2eScheduleRunAsSeeder restore by name on every seed: the specs find it by
 * its name, change it, and the next seed must give back the same row as it
 * was, never a second one and never one that comes due while the specs run.
 */
class E2eDisabledScheduleTest extends DbTestCase
{
    private const NAME = 'e2e-disabled-schedule-test';

    private int $userId;

    private JobTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userId = (int)$this->createUser('e2e-disabled-schedule')->id;
        $this->template = $this->createJobTemplate(
            (int)$this->createProject($this->userId)->id,
            (int)$this->createInventory($this->userId)->id,
            (int)$this->createRunnerGroup($this->userId)->id,
            $this->userId
        );
    }

    public function testRestoreCreatesTheDisabledScheduleWhenNoneHasTheName(): void
    {
        $restored = E2eDisabledSchedule::restore(self::NAME, (int)$this->template->id, '0 0 1 1 *', $this->userId);

        $schedule = Schedule::findOne(['name' => self::NAME]);
        $this->assertNotNull($schedule);
        $this->assertSame((int)$restored->id, (int)$schedule->id);
        $this->assertSame((int)$this->template->id, (int)$schedule->job_template_id);
        $this->assertSame('0 0 1 1 *', $schedule->cron_expression);
        $this->assertSame('UTC', $schedule->timezone);
        $this->assertNull($schedule->extra_vars);
        $this->assertNull($schedule->getSealedSecretExtraVars());
        $this->assertFalse((bool)$schedule->enabled, 'never due while the specs run');
        $this->assertNull($schedule->last_run_at);
        $this->assertNull($schedule->next_run_at);
        $this->assertSame($this->userId, (int)$schedule->created_by);
    }

    /**
     * A spec enabled the schedule, gave it extra vars, password answers, runs
     * and another owner and template; restoring it puts every value back on
     * the same row.
     */
    public function testRestoreGivesBackAChangedScheduleInPlace(): void
    {
        $id = (int)E2eDisabledSchedule::restore(self::NAME, (int)$this->template->id, '0 0 1 1 *', $this->userId)->id;
        $other = $this->createUser('e2e-disabled-schedule-other');
        $otherTemplate = $this->createJobTemplate(
            (int)$this->template->project_id,
            (int)$this->template->inventory_id,
            (int)$this->template->runner_group_id,
            (int)$other->id
        );
        Schedule::updateAll([
            'job_template_id' => $otherTemplate->id,
            'cron_expression' => '*/5 * * * *',
            'timezone' => 'Europe/Berlin',
            'extra_vars' => '{"a":1}',
            'secret_extra_vars' => 'sealed',
            'enabled' => 1,
            'last_run_at' => time() - 60,
            'next_run_at' => time() + 60,
            'created_by' => $other->id,
        ], ['id' => $id]);

        $restored = E2eDisabledSchedule::restore(self::NAME, (int)$this->template->id, '0 0 1 1 *', $this->userId);

        $this->assertSame($id, (int)$restored->id);
        $this->assertSame(1, (int)Schedule::find()->where(['name' => self::NAME])->count());
        $schedule = Schedule::findOne($id);
        $this->assertNotNull($schedule);
        $this->assertSame((int)$this->template->id, (int)$schedule->job_template_id);
        $this->assertSame('0 0 1 1 *', $schedule->cron_expression);
        $this->assertSame('UTC', $schedule->timezone);
        $this->assertNull($schedule->extra_vars);
        $this->assertNull($schedule->getSealedSecretExtraVars());
        $this->assertFalse((bool)$schedule->enabled);
        $this->assertNull($schedule->last_run_at);
        $this->assertNull($schedule->next_run_at);
        $this->assertSame($this->userId, (int)$schedule->created_by);
    }

    /**
     * Saved without validation: versions up to 2.12.2 stored cron
     * expressions a save now refuses, and the fixtures of
     * E2eRefusedCronSeeder must hold one.
     */
    public function testRestoreStoresACronExpressionASaveRefuses(): void
    {
        $restored = E2eDisabledSchedule::restore(self::NAME, (int)$this->template->id, '0 18,6 * * *', $this->userId);

        $this->assertFalse($restored->validate(['cron_expression']), 'a save refuses the expression');
        $schedule = Schedule::findOne(['name' => self::NAME]);
        $this->assertNotNull($schedule);
        $this->assertSame('0 18,6 * * *', $schedule->cron_expression);
    }
}
