<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use yii\base\BaseObject;
use yii\queue\JobInterface;

/**
 * A queue job for RedeliveredQueueJobTest: it counts its runs, as a job of
 * jobs/ does its work. Like every job of jobs/, it implements JobInterface
 * only, not RetryableJobInterface.
 */
final class RedeliveredJobRecordingJob extends BaseObject implements JobInterface
{
    /** How often a job of this class ran. */
    public static int $runs = 0;

    public function execute($queue): void
    {
        self::$runs++;
    }
}
