<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\components\AllowlistQueueSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\queue\cli\SignalLoop;
use yii\queue\redis\Queue as RedisQueue;

/**
 * A queue job whose worker died before it finished, or ran past the TTR,
 * runs again: the Redis driver moves a reserved message back to the waiting
 * list once its TTR passed, and the next worker runs it as attempt 2.
 *
 * Regression (yiisoft/yii2-queue 2.3.8, locked up to 2.16.4): its change
 * "Prevent multiple execution of aborted jobs" (#528) acknowledged a message
 * of a later attempt without running it when the job was no
 * RetryableJobInterface and the attempt exceeded the queue's attempts (1,
 * as config/console.php sets none). Every job of jobs/ is such a job, so a
 * project sync or a lint run whose worker was restarted or killed (a
 * deploy, the OOM killer) was dropped without a trace: the project stayed
 * "syncing" until the maintenance run, the lint mark until the next save,
 * Run Lint or sync. 2.3.9 reverted the change (#551); yii2-queue 3.0 brought
 * it back (the revert went into the 2.3 branch only), so every job of jobs/
 * is a RetryableJobInterface whose canRetry() lets a message handed out
 * again run (RedeliveredJobRunsAgain, QueueJobsRunAgainTest). A sync and a
 * lint run start over. A notification delivery gains nothing: the delivery its
 * worker claimed stays claimed until the notification sweep gives it back
 * (NotificationDeliveryService::STALE_SENDING_SECONDS), so the job handed
 * out again finds it claimed and sends nothing, as before.
 *
 * Each case runs the queue as its component is configured, on a Redis
 * channel of its own, with the recording job allowed.
 */
class RedeliveredQueueJobTest extends TestCase
{
    private ?RedisQueue $queue = null;

    protected function setUp(): void
    {
        parent::setUp();
        RedeliveredJobRecordingJob::$runs = 0;
        RedeliveredJobRecordingJob::$failWith = null;
    }

    protected function tearDown(): void
    {
        $this->queue?->clear();
        $this->queue = null;
        RedeliveredJobRecordingJob::$failWith = null;
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function queues(): array
    {
        return ['the queue-worker (queue)' => ['queue'], 'the notification-worker (notificationQueue)' => ['notificationQueue']];
    }

    #[DataProvider('queues')]
    public function testRegressionAJobWhoseWorkerDiedRunsAgain(string $component): void
    {
        $queue = $this->queueAs($component);
        $id = (string)$queue->push(new RedeliveredJobRecordingJob());

        $this->assertSame($id, $this->reserveAsAWorkerThatDies($queue), 'A worker took the message and died before it finished.');
        $this->assertTrue($queue->isReserved($id));
        $this->letTheReservationExpire($queue, $id);

        $queue->run(false);

        $this->assertSame(1, RedeliveredJobRecordingJob::$runs, 'The next worker ran the job as attempt 2.');
        $this->assertTrue($queue->isDone($id));
    }

    #[DataProvider('queues')]
    public function testAJobThatFinishedRunsOnce(string $component): void
    {
        $queue = $this->queueAs($component);
        $id = (string)$queue->push(new RedeliveredJobRecordingJob());

        $queue->run(false);
        $queue->run(false);

        $this->assertSame(1, RedeliveredJobRecordingJob::$runs);
        $this->assertTrue($queue->isDone($id));
    }

    #[DataProvider('queues')]
    public function testAJobThatFailedIsNotRunAgain(string $component): void
    {
        $queue = $this->queueAs($component);
        RedeliveredJobRecordingJob::$failWith = new \RuntimeException('The job failed.');
        $id = (string)$queue->push(new RedeliveredJobRecordingJob());

        $queue->run(false);
        $queue->run(false);

        $this->assertSame(1, RedeliveredJobRecordingJob::$runs, 'A job that threw is not retried, as with attempts 1.');
        $this->assertTrue($queue->isDone($id));
    }

    /**
     * The queue component $component as the test application configures
     * it, on a channel of its own, with the recording job allowed.
     */
    private function queueAs(string $component): RedisQueue
    {
        $definition = \Yii::$app->getComponents(true)[$component] ?? null;
        $this->assertIsArray($definition, "{$component} is configured");
        $this->assertSame(RedisQueue::class, ltrim((string)$definition['class'], '\\'));
        unset($definition['class']);

        $this->queue = new RedisQueue([
            'redis' => \Yii::$app->get('redis'),
            'channel' => 'ansilume-test-redelivery-' . bin2hex(random_bytes(6)),
            'serializer' => [
                'class' => AllowlistQueueSerializer::class,
                'allowedClasses' => [...AllowlistQueueSerializer::ALLOWED_CLASSES, RedeliveredJobRecordingJob::class],
            ],
            // SignalLoop without exit signals: no signal handlers in the test process.
            'loopConfig' => ['class' => SignalLoop::class, 'exitSignals' => []],
        ] + $definition);

        return $this->queue;
    }

    /**
     * Takes the next waiting message as a worker does and never finishes
     * it: the message stays reserved, as when its worker died. Its ID.
     */
    private function reserveAsAWorkerThatDies(RedisQueue $queue): string
    {
        $reserve = new \ReflectionMethod($queue, 'reserve');
        $payload = $reserve->invoke($queue, 0);
        $this->assertIsArray($payload, 'A message waited.');
        $this->assertSame(1, (int)$payload[3], 'The first attempt.');

        return (string)$payload[0];
    }

    /**
     * Lets the TTR of the reserved message $id pass, as it does while its
     * dead worker no longer runs it, and frees the lock of one second under
     * which a worker moves expired messages back.
     */
    private function letTheReservationExpire(RedisQueue $queue, string $id): void
    {
        $queue->redis->zadd("{$queue->channel}.reserved", time() - 1, $id);
        $queue->redis->del("{$queue->channel}.moving_lock");
    }
}
