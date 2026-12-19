<?php

declare(strict_types=1);

namespace app\jobs;

use yii\di\Instance;
use yii\queue\Queue;

/**
 * Makes a job of jobs/ a yii\queue\RetryableJobInterface whose message runs
 * again when its worker died, and never after an error. Every job of jobs/
 * uses it and names the queue component it is pushed to in its constant
 * QUEUE (QueueJobsRunAgainTest).
 *
 * yii2-queue 3 acknowledges the message of a later attempt without running
 * it when the job is no RetryableJobInterface and the attempt exceeds the
 * queue's attempts (1, as config/*.php set none): "Prevent multiple
 * execution of aborted jobs" (#528), which 2.3.9 reverted (#551) and 3.0
 * brought back. A project sync, a lint run or a notification delivery
 * whose worker was restarted or killed (an update, the OOM killer) would
 * be dropped without a trace (RedeliveredQueueJobTest). For a
 * RetryableJobInterface the queue asks canRetry() instead: a message handed
 * out again, which carries no error, runs again; a job that failed is not
 * retried, as with attempts 1.
 *
 * yii2-queue reserves the message of a RetryableJobInterface for the job's
 * getTtr() instead of the queue's ttr, so getTtr() gives the ttr of the
 * job's queue component: config/*.php stay the only place that sets it
 * (3600 seconds for the queue-worker's queue, 120 for the notification
 * queue, NotificationQueueConfigTest).
 */
trait RedeliveredJobRunsAgain
{
    /**
     * The ttr of the queue component the job is pushed to (an
     * InvalidConfigException where that component is no queue).
     */
    public function getTtr(): int
    {
        return Instance::ensure(self::QUEUE, Queue::class)->ttr;
    }

    /**
     * A message handed out again (the worker died, no error) runs again; a
     * job that threw is not retried.
     *
     * The parameters take no type, as in yii2-queue 2.3's interface, which
     * 3.0's int and ?Throwable widen: a job class then also loads in a
     * process that still runs 2.3.9, such as a worker of a source
     * installation between `git pull` and the restart of its containers
     * (QueueJobsRunAgainTest).
     *
     * @param int $attempt the attempt that ended
     * @param \Throwable|null $error what it threw; null: it did not end, its message was handed out again
     */
    public function canRetry($attempt, $error): bool
    {
        return $error === null;
    }
}
