<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\models\Job;
use app\models\JobTemplate;
use app\models\Runner;
use app\models\RunnerGroup;
use app\models\Schedule;
use app\services\JobClaimService;
use app\services\JobTemplateDeletionService;
use app\tests\integration\DbTestCase;
use yii\db\ActiveRecord;
use yii\db\Connection;
use yii\db\Exception as DbException;
use yii\db\Expression;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Two writes that another process races, with MariaDB's
 * innodb_snapshot_isolation ON (the default from 11.6.2 on, so of
 * mariadb:12.3) and OFF (10.11, and the bundled database's setting).
 *
 * With ON, a REPEATABLE READ transaction that ran a plain read takes a
 * snapshot, and a later UPDATE or locking read of a row another connection
 * committed after that snapshot fails with error 1020 ("Record has changed
 * since last read") and rolls back the whole transaction. Two writes ran so:
 *
 * - JobClaimService::claim() read the oldest queued job and claimed it with
 *   a conditional update in one transaction: when another runner of the
 *   group claimed the job, a cancel ended it or any column of its row
 *   changed in between, the claim answered the runner with a server error
 *   instead of nothing (or, for the column, instead of the job).
 * - JobTemplateDeletionService::delete() locked the template, soft-deleted
 *   it and then read its enabled schedules with a plain read, before it
 *   disabled each one: a schedule run that claimed one of them in between
 *   failed the delete with a server error.
 *
 * MariaDB 10.11.20 knows the setting too (default OFF); with it ON for the
 * session, the old claim failed there only when another column of the job's
 * row changed, while 12.3 failed it in every case here.
 *
 * Other connections must see the fixtures, so this test commits them,
 * through a connection of its own outside the transaction of DbTestCase,
 * and deletes them in tearDown(), with the audit entries the code under
 * test wrote. The code under test runs with the application's db component
 * on a third connection, whose commands call back after each statement
 * (AfterStatementCommand): right after the read, the other process's change
 * commits from the fixtures' connection.
 */
class SnapshotIsolationRaceTest extends DbTestCase
{
    /** The start of the claim's read of the oldest queued job, as sent. */
    private const CANDIDATE_READ = 'SELECT `job`.* FROM `job`';

    /** The start of the delete's read of the template's schedules, as sent. */
    private const SCHEDULES_READ = 'SELECT `id`, `name`, `job_template_id`';

    /** The start of the claim's conditional update, as sent. */
    private const CLAIM_UPDATE = 'UPDATE `job` SET `runner_id`=';

    /** Logged when the other process's change to the job committed. */
    private const JOB_CHANGED = '(another connection committed: %s)';

    /** Logged when the schedule run's claim committed; sprintf(): the rows it changed. */
    private const SCHEDULE_CLAIMED = '(the schedule run claimed %d schedule(s))';

    /** Logged when the schedule run's claim waited for the delete's lock until its timeout. */
    private const SCHEDULE_RUN_WAITED = '(the schedule run waited for the lock of the delete)';

    /** MariaDB's and MySQL's error code of a lock wait timeout. */
    private const LOCK_WAIT_TIMEOUT = 1205;

    /**
     * The tables of the committed fixtures, in an order in which tearDown()
     * can delete their rows.
     */
    private const DELETE_ORDER = [
        '{{%schedule}}',
        '{{%job}}',
        '{{%runner}}',
        '{{%job_template}}',
        '{{%inventory}}',
        '{{%runner_group}}',
        '{{%project}}',
        '{{%user}}',
    ];

    /** The audit entries the code under test writes, by the object type they name, and the table of that object. */
    private const AUDITED_OBJECTS = [
        'job' => '{{%job}}',
        'job_template' => '{{%job_template}}',
        'schedule' => '{{%schedule}}',
    ];

    /** @var array<string, list<int>> the IDs of the committed rows, by table */
    private array $rows = [];

    /** @var list<Connection> the connections of the test, closed in tearDown() */
    private array $connections = [];

    private ?Connection $committing = null;

    protected function tearDown(): void
    {
        try {
            $committing = $this->committing;
            foreach (self::AUDITED_OBJECTS as $type => $table) {
                if (isset($this->rows[$table])) {
                    $committing?->createCommand()->delete('{{%audit_log}}', ['object_type' => $type, 'object_id' => $this->rows[$table]])->execute();
                }
            }
            foreach (self::DELETE_ORDER as $table) {
                if (isset($this->rows[$table])) {
                    $committing?->createCommand()->delete($table, ['id' => $this->rows[$table]])->execute();
                }
            }
        } finally {
            $this->rows = [];
            foreach ($this->connections as $connection) {
                $connection->close();
            }
            $this->connections = [];
            $this->committing = null;
            parent::tearDown();
        }
    }

    // -- JobClaimService::claim() ---------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}> the session's
     *     innodb_snapshot_isolation, and the change another process commits
     */
    public static function claimRaceProvider(): array
    {
        $cases = [];
        foreach (['ON', 'OFF'] as $isolation) {
            $cases["another runner of the group claimed the job, snapshot isolation {$isolation}"] = [$isolation, 'claimed'];
            $cases["a cancel ended the job, snapshot isolation {$isolation}"] = [$isolation, 'canceled'];
            $cases["another column of the job's row changed, snapshot isolation {$isolation}"] = [$isolation, 'touched'];
        }

        return $cases;
    }

    /**
     * Regression (move to mariadb:12.3): with innodb_snapshot_isolation ON,
     * claim() threw yii\db\Exception 1020 ("Record has changed since last
     * read in table 'job'") when the job's row changed between its read and
     * its conditional update, and the runner got a server error. It now
     * answers as with OFF: nothing when another runner or a cancel came
     * first, the job when only another column changed.
     */
    #[DataProvider('claimRaceProvider')]
    public function testRegressionAJobChangedBetweenTheClaimsReadAndItsUpdateFailedTheClaim(string $isolation, string $change): void
    {
        $fixtures = $this->queuedJob();
        $jobId = (int)$fixtures['job']->id;

        [$claimed, $log, $openAfter] = $this->claimWithAChangeAfterItsRead($fixtures, $change, $isolation);

        $marker = array_search(sprintf(self::JOB_CHANGED, $change), $log, true);
        $this->assertIsInt($marker, "the change committed:\n" . implode("\n", $log));
        $this->assertStringStartsWith(self::CANDIDATE_READ, $log[$marker - 1], "right after the claim's read:\n" . implode("\n", $log));
        $this->assertStringStartsWith(self::CLAIM_UPDATE, $log[$marker + 1] ?? '', "and before its update:\n" . implode("\n", $log));
        $this->assertFalse($openAfter, 'no transaction is left open');

        $stored = $this->storedJob($jobId);
        if ($change === 'touched') {
            $this->assertInstanceOf(Job::class, $claimed, 'only another column changed: the job is claimed');
            $this->assertSame($jobId, (int)$claimed->id);
            $this->assertSame([(int)$fixtures['runner']->id, Job::STATUS_RUNNING], $stored);

            return;
        }

        $this->assertNull($claimed, 'the job is not this runner\'s to run');
        $this->assertSame(
            $change === 'claimed' ? [(int)$fixtures['other']->id, Job::STATUS_RUNNING] : [null, Job::STATUS_CANCELED],
            $stored,
            'the change that came first stays'
        );
    }

    /**
     * Without a change in between, claim() claims the oldest queued job of
     * the group, whatever the session's snapshot isolation, and leaves no
     * transaction open.
     */
    #[DataProvider('isolationProvider')]
    public function testTheClaimClaimsTheQueuedJobWithEitherSnapshotIsolation(string $isolation): void
    {
        $fixtures = $this->queuedJob();

        [$claimed, $log, $openAfter] = $this->claimWithAChangeAfterItsRead($fixtures, null, $isolation);

        $this->assertInstanceOf(Job::class, $claimed);
        $this->assertSame((int)$fixtures['job']->id, (int)$claimed->id);
        $this->assertSame([(int)$fixtures['runner']->id, Job::STATUS_RUNNING], $this->storedJob((int)$fixtures['job']->id));
        $this->assertFalse($openAfter);
        $this->assertGreaterThan($this->indexOfStart($log, self::CANDIDATE_READ), $this->indexOfStart($log, self::CLAIM_UPDATE));
    }

    // -- JobTemplateDeletionService::delete() ---------------------------------

    /**
     * @return array<string, array{0: string}> the session's innodb_snapshot_isolation
     */
    public static function isolationProvider(): array
    {
        return ['snapshot isolation ON' => ['ON'], 'snapshot isolation OFF' => ['OFF']];
    }

    /**
     * Regression (move to mariadb:12.3): with innodb_snapshot_isolation ON,
     * a schedule run that claimed a schedule of a job template while the
     * template was being deleted, between the delete's read of the
     * template's schedules and its update of them, failed the delete with
     * yii\db\Exception 1020 ("Record has changed since last read in table
     * 'schedule'"): the template stayed and the user got a server error.
     * The delete now locks the schedules as it reads them, so the schedule
     * run waits for the delete (here until its lock wait timeout) and finds
     * the schedule disabled afterwards.
     */
    #[DataProvider('isolationProvider')]
    public function testRegressionAScheduleClaimedDuringTheTemplatesDeleteFailedTheDelete(string $isolation): void
    {
        $fixtures = $this->scheduledTemplate();
        $scheduleId = (int)$fixtures['schedule']->id;
        $nextRunAt = (int)$fixtures['schedule']->next_run_at;

        [$result, $log] = $this->deleteWithAScheduleRunAfterTheRead($fixtures['template'], $scheduleId, $nextRunAt, $isolation);

        $this->assertSame(['deleted' => true, 'canceled_jobs' => 0, 'disabled_schedules' => 1], $result);
        $read = $this->indexOfStart($log, self::SCHEDULES_READ);
        $this->assertSame(self::SCHEDULE_RUN_WAITED, $log[$read + 1] ?? null, "the schedule run waited for the delete:\n" . implode("\n", $log));

        $stored = $this->committingConnection()->createCommand(
            'SELECT [[enabled]], [[next_run_at]] FROM {{%schedule}} WHERE [[id]] = :id',
            [':id' => $scheduleId]
        )->queryOne();
        $this->assertIsArray($stored, "schedule #{$scheduleId}");
        $this->assertSame(0, (int)$stored['enabled'], 'the delete disabled the schedule');
        $this->assertNull($stored['next_run_at']);
        $this->assertNotNull(
            $this->committingConnection()->createCommand('SELECT [[deleted_at]] FROM {{%job_template}} WHERE [[id]] = :id', [':id' => $fixtures['template']->id])->queryScalar(),
            'the template is deleted'
        );
        $this->assertSame(0, $this->claimSchedule($scheduleId, $nextRunAt), 'after the delete the schedule run finds nothing to claim');
    }

    // -- Helpers --------------------------------------------------------------

    /**
     * A queued job of a job template of a runner group with two runners,
     * all committed.
     *
     * @return array{group: RunnerGroup, runner: Runner, other: Runner, job: Job}
     */
    private function queuedJob(): array
    {
        return $this->committed(function (): array {
            $user = $this->kept($this->createUser('snapshot-race'));
            $group = $this->createRunnerGroup($user);
            $this->kept($group);
            $runner = $this->createRunner((int)$group->id, $user);
            $other = $this->createRunner((int)$group->id, $user);
            $this->kept($runner);
            $this->kept($other);
            $template = $this->kept($this->createJobTemplate(
                $this->kept($this->createProject($user)),
                $this->kept($this->createInventory($user)),
                (int)$group->id,
                $user
            ));
            $job = $this->createJob($template, $user);
            $this->kept($job);

            return ['group' => $group, 'runner' => $runner, 'other' => $other, 'job' => $job];
        });
    }

    /**
     * A live job template with an enabled schedule, both committed.
     *
     * @return array{template: JobTemplate, schedule: Schedule}
     */
    private function scheduledTemplate(): array
    {
        return $this->committed(function (): array {
            $user = $this->kept($this->createUser('snapshot-race'));
            $template = $this->createJobTemplate(
                $this->kept($this->createProject($user)),
                $this->kept($this->createInventory($user)),
                $this->kept($this->createRunnerGroup($user)),
                $user
            );
            $this->kept($template);
            $schedule = new Schedule();
            $schedule->name = 'snapshot-race-' . uniqid('', true);
            $schedule->job_template_id = (int)$template->id;
            $schedule->cron_expression = '0 2 * * *';
            $schedule->timezone = 'UTC';
            $schedule->enabled = true;
            $schedule->created_by = $user;
            $schedule->created_at = time() - 100;
            $schedule->updated_at = time() - 100;
            $schedule->computeNextRunAt();
            $schedule->save(false);
            $this->kept($schedule);

            return ['template' => $template, 'schedule' => $schedule];
        });
    }

    /**
     * claim() for the job's runner, with the application's db component on
     * a connection of its own whose session has innodb_snapshot_isolation
     * $isolation: right after the claim's read of the oldest queued job,
     * $change (null: none) commits from the fixtures' connection. The job
     * claimed, the statements in order with JOB_CHANGED where the change
     * committed, and whether a transaction was left open.
     *
     * @param array{group: RunnerGroup, runner: Runner, other: Runner, job: Job} $fixtures
     * @return array{0: Job|null, 1: list<string>, 2: bool}
     */
    private function claimWithAChangeAfterItsRead(array $fixtures, ?string $change, string $isolation): array
    {
        $committing = $this->committingConnection();
        $jobId = (int)$fixtures['job']->id;
        $changes = [
            'claimed' => ['runner_id' => (int)$fixtures['other']->id, 'worker_id' => $fixtures['other']->name, 'status' => Job::STATUS_RUNNING],
            'canceled' => ['status' => Job::STATUS_CANCELED, 'finished_at' => time()],
            'touched' => ['updated_at' => new Expression('[[updated_at]] + 1')],
        ];
        $log = [];
        $recording = false;
        $hook = function (string $sql) use (&$log, &$recording, $change, $changes, $committing, $jobId): void {
            if (!$recording || self::readsTheSchema($sql)) {
                return;
            }
            $log[] = $sql;
            if ($change !== null && str_starts_with($sql, self::CANDIDATE_READ)) {
                $committing->createCommand()->update('{{%job}}', $changes[$change], ['id' => $jobId])->execute();
                $log[] = sprintf(self::JOB_CHANGED, $change);
            }
        };
        $claimDb = $this->hookedConnection($hook, $isolation);

        $original = \Yii::$app->db;
        \Yii::$app->set('db', $claimDb);
        $recording = true;
        try {
            $claimed = (new JobClaimService())->claim($fixtures['group'], $fixtures['runner']);
        } finally {
            $recording = false;
            \Yii::$app->set('db', $original);
        }

        return [$claimed, $log, $claimDb->getTransaction() !== null];
    }

    /**
     * JobTemplateDeletionService::delete() of $template, with the
     * application's db component on a connection of its own whose session
     * has innodb_snapshot_isolation $isolation: right after the delete's read
     * of the template's schedules, the schedule run claims schedule
     * $scheduleId from the fixtures' connection, with a lock wait timeout of
     * one second. The delete's result, and the statements in order with
     * SCHEDULE_CLAIMED or SCHEDULE_RUN_WAITED where the schedule run came.
     *
     * @return array{0: array{deleted: bool, canceled_jobs: int, disabled_schedules: int}, 1: list<string>}
     */
    private function deleteWithAScheduleRunAfterTheRead(JobTemplate $template, int $scheduleId, int $nextRunAt, string $isolation): array
    {
        $log = [];
        $recording = false;
        $hook = function (string $sql) use (&$log, &$recording, $scheduleId, $nextRunAt): void {
            if (!$recording || self::readsTheSchema($sql)) {
                return;
            }
            $log[] = $sql;
            if (str_starts_with($sql, self::SCHEDULES_READ)) {
                $log[] = $this->scheduleRunAfterTheRead($scheduleId, $nextRunAt);
            }
        };
        $deleteDb = $this->hookedConnection($hook, $isolation);

        $original = \Yii::$app->db;
        \Yii::$app->set('db', $deleteDb);
        $recording = true;
        try {
            $result = (new JobTemplateDeletionService())->delete($template, null, JobTemplateDeletionService::SOURCE_API);
        } finally {
            $recording = false;
            \Yii::$app->set('db', $original);
        }

        return [$result, $log];
    }

    /**
     * The schedule run claims $scheduleId (ScheduleService::claimSchedule())
     * from the fixtures' connection and waits at most one second for a lock:
     * SCHEDULE_CLAIMED with the rows it changed, or SCHEDULE_RUN_WAITED when
     * the wait ran out.
     */
    private function scheduleRunAfterTheRead(int $scheduleId, int $nextRunAt): string
    {
        $committing = $this->committingConnection();
        $committing->createCommand('SET SESSION innodb_lock_wait_timeout = 1')->execute();
        try {
            return sprintf(self::SCHEDULE_CLAIMED, $this->claimSchedule($scheduleId, $nextRunAt));
        } catch (DbException $e) {
            $this->assertSame(self::LOCK_WAIT_TIMEOUT, $e->errorInfo[1] ?? null, 'only a lock wait timeout: ' . $e->getMessage());

            return self::SCHEDULE_RUN_WAITED;
        } finally {
            $committing->createCommand('SET SESSION innodb_lock_wait_timeout = DEFAULT')->execute();
        }
    }

    /**
     * The conditional update of ScheduleService::claimSchedule() for a
     * schedule due at $nextRunAt, from the fixtures' connection; the rows it
     * changed.
     */
    private function claimSchedule(int $scheduleId, int $nextRunAt): int
    {
        return $this->committingConnection()->createCommand()->update(
            '{{%schedule}}',
            ['last_run_at' => time(), 'next_run_at' => $nextRunAt + 86400, 'updated_at' => time()],
            ['id' => $scheduleId, 'enabled' => true, 'next_run_at' => $nextRunAt]
        )->execute();
    }

    /**
     * The runner and the status of job #$jobId as committed.
     *
     * @return array{0: int|null, 1: string}
     */
    private function storedJob(int $jobId): array
    {
        $row = $this->committingConnection()->createCommand(
            'SELECT [[runner_id]], [[status]] FROM {{%job}} WHERE [[id]] = :id',
            [':id' => $jobId]
        )->queryOne();
        $this->assertIsArray($row, "job #{$jobId}");

        return [$row['runner_id'] === null ? null : (int)$row['runner_id'], (string)$row['status']];
    }

    /**
     * Whether $sql is one of the statements with which Yii reads a table's
     * schema, which a new connection sends before its first use of a table.
     */
    private static function readsTheSchema(string $sql): bool
    {
        return str_starts_with($sql, 'SHOW ') || str_contains($sql, '`information_schema`');
    }

    /**
     * The index of the first entry of $log that starts with $start.
     *
     * @param list<string> $log
     */
    private function indexOfStart(array $log, string $start): int
    {
        foreach ($log as $index => $sql) {
            if (str_starts_with($sql, $start)) {
                return $index;
            }
        }
        $this->fail("no statement starts with {$start}:\n" . implode("\n", $log));
    }

    /**
     * A connection whose commands call $hook after each statement, with
     * innodb_snapshot_isolation $isolation for its session.
     *
     * @param \Closure(string): void $hook
     */
    private function hookedConnection(\Closure $hook, string $isolation): Connection
    {
        $connection = $this->connection(['commandMap' => ['mysql' => ['class' => AfterStatementCommand::class, 'afterStatement' => $hook]]]);
        $connection->createCommand('SET SESSION innodb_snapshot_isolation = ' . $isolation)->execute();
        $this->assertSame(
            $isolation === 'ON' ? '1' : '0',
            (string)$connection->createCommand('SELECT @@SESSION.innodb_snapshot_isolation')->queryScalar(),
            'the session has the snapshot isolation of the case'
        );

        return $connection;
    }

    /**
     * Runs $create with the application's db component on the fixtures'
     * connection, outside the transaction of DbTestCase, so that every row it
     * writes commits; kept() rows are deleted in tearDown().
     *
     * @template T
     * @param callable(): T $create
     * @return T
     */
    private function committed(callable $create): mixed
    {
        $original = \Yii::$app->db;
        \Yii::$app->set('db', $this->committingConnection());
        try {
            return $create();
        } finally {
            \Yii::$app->set('db', $original);
        }
    }

    /**
     * Notes $record for the deletes of tearDown(); its ID.
     */
    private function kept(ActiveRecord $record): int
    {
        $table = $record::tableName();
        $this->assertContains($table, self::DELETE_ORDER, 'tearDown() deletes the rows of this table');
        $id = (int)$record->getPrimaryKey();
        $this->rows[$table][] = $id;

        return $id;
    }

    private function committingConnection(): Connection
    {
        return $this->committing ??= $this->connection();
    }

    /**
     * A new connection to the test database, as the application's db
     * component connects, plus $config.
     *
     * @param array<string, mixed> $config
     */
    private function connection(array $config = []): Connection
    {
        $main = \Yii::$app->db;
        $connection = new Connection($config + [
            'dsn' => $main->dsn,
            'username' => $main->username,
            'password' => $main->password,
            'charset' => $main->charset,
            'tablePrefix' => $main->tablePrefix,
        ]);
        $this->connections[] = $connection;

        return $connection;
    }
}
