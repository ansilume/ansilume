<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\jobs\RedeliveredJobRunsAgain;
use yii\base\BaseObject;
use yii\queue\RetryableJobInterface;

/**
 * A queue job for RedeliveredQueueJobTest: it counts its runs, as a job of
 * jobs/ does its work. Like every job of jobs/, it is a
 * RetryableJobInterface through RedeliveredJobRunsAgain
 * (QueueJobsRunAgainTest).
 */
final class RedeliveredJobRecordingJob extends BaseObject implements RetryableJobInterface
{
    use RedeliveredJobRunsAgain;

    /** The queue component the job's ttr comes from (RedeliveredJobRunsAgain). */
    public const QUEUE = 'queue';

    /** How often a job of this class ran. */
    public static int $runs = 0;

    /** What a run throws, where it fails. */
    public static ?\Throwable $failWith = null;

    public function execute($queue): void
    {
        self::$runs++;
        if (self::$failWith !== null) {
            throw self::$failWith;
        }
    }
}
