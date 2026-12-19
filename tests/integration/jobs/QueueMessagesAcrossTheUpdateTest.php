<?php

declare(strict_types=1);

namespace app\tests\integration\jobs;

use app\jobs\DeliverNotificationJob;
use app\jobs\LintProjectJob;
use app\jobs\LintTemplateJob;
use app\jobs\SyncProjectJob;
use app\tests\integration\RestoresComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\queue\cli\SignalLoop;
use yii\queue\ExecEvent;
use yii\queue\JobInterface;
use yii\queue\Queue;
use yii\queue\redis\Queue as RedisQueue;

/**
 * The messages in Redis across the update from yii2-queue 2.3.9 (Ansilume
 * 2.18.0 and older) to 3.0: the project syncs, lint runs and notification
 * deliveries queued before the update run after it, and what the new
 * version queues is what 2.3.9 wrote, so that they run after going back.
 * Nothing has to be drained.
 *
 * The fixture tests/fixtures/queue-messages-yii2-queue-2.3.9.json holds the
 * keys that yii2-queue 2.3.9 itself wrote (its redis driver, loaded from its
 * release, with the job classes of jobs/ as 2.18.0 had them), each queue
 * as config/console.php configures it: waiting messages, a message
 * delayed by one second and one by an hour, and in each channel a message
 * that a worker took and never finished, as when the worker was stopped by
 * the update.
 */
class QueueMessagesAcrossTheUpdateTest extends TestCase
{
    use RestoresComponents;

    private const FIXTURE = '/tests/fixtures/queue-messages-yii2-queue-2.3.9.json';

    /** The keys of a channel that the comparison of the written messages leaves out: their content depends on the time. */
    private const TIMED_KEYS = ['.delayed', '.reserved'];

    /** @var list<RedisQueue> */
    private array $queues = [];

    /** @var list<array{class: string, properties: array<string, mixed>, attempt: int, ttr: int}> */
    private array $runs = [];

    protected function tearDown(): void
    {
        foreach ($this->queues as $queue) {
            $queue->clear();
        }
        $this->queues = [];
        $this->restoreComponents();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: list<array{class: string, properties: array<string, mixed>, attempt: int, ttr: int}>, 2: list<string>}>
     */
    public static function channels(): array
    {
        return [
            'the queue-worker (queue)' => ['queue', [
                ['class' => SyncProjectJob::class, 'properties' => ['projectId' => 999999901], 'attempt' => 1, 'ttr' => 3600],
                ['class' => LintTemplateJob::class, 'properties' => ['templateId' => 999999902, 'requestedAt' => 1766000000], 'attempt' => 1, 'ttr' => 3600],
                ['class' => LintProjectJob::class, 'properties' => ['projectId' => 999999903, 'requestedAt' => 1766000001], 'attempt' => 2, 'ttr' => 3600],
            ], []],
            'the notification-worker (notificationQueue)' => ['notificationQueue', [
                ['class' => DeliverNotificationJob::class, 'properties' => ['deliveryId' => 999999904], 'attempt' => 2, 'ttr' => 120],
                ['class' => DeliverNotificationJob::class, 'properties' => ['deliveryId' => 999999905], 'attempt' => 1, 'ttr' => 120],
            ], ['3']],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function components(): array
    {
        return ['the queue-worker (queue)' => ['queue'], 'the notification-worker (notificationQueue)' => ['notificationQueue']];
    }

    /**
     * Every message that 2.3.9 queued runs once with its properties: the
     * waiting ones, the one whose delay has passed and the one whose worker
     * died (as attempt 2, once its TTR passed); the one delayed by an hour
     * still waits.
     *
     * @param list<array{class: string, properties: array<string, mixed>, attempt: int, ttr: int}> $expected
     * @param list<string> $stillWaiting
     */
    #[DataProvider('channels')]
    public function testTheMessagesOfTheOldVersionRunAfterTheUpdate(string $component, array $expected, array $stillWaiting): void
    {
        $queue = $this->queueAs($component);
        $this->writeAsTheOldVersion($queue, $this->fixture($component));
        $this->recordRuns($queue);

        $queue->run(false);

        $this->assertEqualsCanonicalizing($expected, $this->runs);
        foreach (array_keys($this->fixture($component)['.messages']['value']) as $id) {
            $id = (string)$id;
            $this->assertSame(in_array($id, $stillWaiting, true), $queue->isWaiting($id), "message {$id}");
            $this->assertSame(!in_array($id, $stillWaiting, true), $queue->isDone($id), "message {$id}");
        }
    }

    /**
     * The new version queues the same jobs as 2.3.9 did, byte for byte:
     * the message IDs, the waiting list, the attempts and each message as
     * "<ttr>;<job>", with the ttr of config/console.php. 2.18.0 so runs what
     * the new version queued, after going back.
     */
    #[DataProvider('components')]
    public function testTheNewVersionQueuesWhatTheOldVersionDid(string $component): void
    {
        $queue = $this->queueAs($component);
        $fixture = $this->fixture($component);

        if ($component === 'queue') {
            $queue->push(new LintProjectJob(['projectId' => 999999903, 'requestedAt' => 1766000001]));
            $this->reserveAsAWorkerThatDies($queue);
            $queue->push(new SyncProjectJob(['projectId' => 999999901]));
            $queue->push(new LintTemplateJob(['templateId' => 999999902, 'requestedAt' => 1766000000]));
        } else {
            $queue->push(new DeliverNotificationJob(['deliveryId' => 999999904]));
            $this->reserveAsAWorkerThatDies($queue);
            $queue->delay(1)->push(new DeliverNotificationJob(['deliveryId' => 999999905]));
            $queue->delay(3600)->push(new DeliverNotificationJob(['deliveryId' => 999999906]));
        }

        $written = $this->keysOf($queue);
        $this->assertSame(array_keys($fixture), array_keys($written));
        foreach ($fixture as $suffix => $key) {
            if (in_array($suffix, self::TIMED_KEYS, true)) {
                $this->assertSame(array_keys($key['value']), array_keys($written[$suffix]['value']), $suffix);
                continue;
            }
            $this->assertSame($key, $written[$suffix], $suffix);
        }
    }

    /**
     * The queue component $component as config/console.php configures it,
     * on a channel of the test's own, in place of the component, so that
     * the jobs take their ttr from it (RedeliveredJobRunsAgain).
     */
    private function queueAs(string $component): RedisQueue
    {
        $config = require dirname(__DIR__, 3) . '/config/console.php';
        $definition = $config['components'][$component] ?? null;
        $this->assertIsArray($definition, "config/console.php defines {$component}");
        $this->assertSame(RedisQueue::class, ltrim((string)$definition['class'], '\\'));
        unset($definition['class']);

        $queue = new RedisQueue([
            'redis' => \Yii::$app->get('redis'),
            'channel' => 'ansilume-test-update-' . bin2hex(random_bytes(6)),
            // SignalLoop without exit signals: no signal handlers in the test process.
            'loopConfig' => ['class' => SignalLoop::class, 'exitSignals' => []],
        ] + $definition);
        $this->queues[] = $queue;
        $this->swapComponent($component, $queue);

        return $queue;
    }

    /**
     * Writes the keys of $fixture into the channel of $queue as 2.3.9 left
     * them, the sorted sets by the time 2 seconds ago (the delay of one
     * second has passed, the hour has not), and lets the reservation of the
     * worker that died expire, as its TTR passed while it no longer ran it.
     *
     * @param array<string, array{type: string, value: mixed}> $fixture
     */
    private function writeAsTheOldVersion(RedisQueue $queue, array $fixture): void
    {
        $writtenAt = time() - 2;
        foreach ($fixture as $suffix => $key) {
            $name = $queue->channel . $suffix;
            $value = $key['value'];
            match ($key['type']) {
                'string' => $queue->redis->set($name, $value),
                'hash' => array_map(static fn($field) => $queue->redis->hset($name, (string)$field, $value[$field]), array_keys($value)),
                'list' => array_map(static fn($item) => $queue->redis->rpush($name, $item), $value),
                'zset' => array_map(static fn($member) => $queue->redis->zadd($name, $writtenAt + (int)$value[$member], (string)$member), array_keys($value)),
            };
        }
        foreach (array_keys($fixture['.reserved']['value']) as $id) {
            $queue->redis->zadd($queue->channel . '.reserved', time() - 1, (string)$id);
        }
    }

    /**
     * Records each job the queue hands out, with the attempt and the ttr of
     * its message, instead of running it.
     */
    private function recordRuns(Queue $queue): void
    {
        $queue->on(Queue::EVENT_BEFORE_EXEC, function (ExecEvent $event): void {
            $this->assertInstanceOf(JobInterface::class, $event->job, 'The message was read: ' . ($event->error?->getMessage() ?? ''));
            $this->runs[] = [
                'class' => $event->job::class,
                'properties' => get_object_vars($event->job),
                'attempt' => $event->attempt,
                'ttr' => $event->ttr,
            ];
            $event->handled = true;
        });
    }

    /**
     * Takes the next waiting message as a worker does and never finishes it.
     */
    private function reserveAsAWorkerThatDies(RedisQueue $queue): void
    {
        $payload = (new \ReflectionMethod($queue, 'reserve'))->invoke($queue, 0);
        $this->assertIsArray($payload, 'A message waited.');
    }

    /**
     * The keys of the channel of $queue as the fixture holds them: by their
     * suffix, the sorted sets with their members only.
     *
     * @return array<string, array{type: string, value: mixed}>
     */
    private function keysOf(RedisQueue $queue): array
    {
        $keys = [];
        foreach ($queue->redis->keys($queue->channel . '.*') as $name) {
            $suffix = substr((string)$name, strlen($queue->channel));
            if ($suffix === '.moving_lock') {
                continue;
            }
            $type = (string)$queue->redis->type($name);
            $keys[$suffix] = ['type' => $type, 'value' => $this->valueOf($queue, (string)$name, $type)];
        }
        ksort($keys);

        return $keys;
    }

    private function valueOf(RedisQueue $queue, string $name, string $type): mixed
    {
        return match ($type) {
            'hash' => $this->pairs($queue->redis->hgetall($name)),
            'list' => $queue->redis->lrange($name, 0, -1),
            'zset' => $this->pairs($queue->redis->zrange($name, 0, -1, 'WITHSCORES')),
            default => $queue->redis->get($name),
        };
    }

    /**
     * @param list<string> $flat
     * @return array<string, string>
     */
    private function pairs(array $flat): array
    {
        $pairs = [];
        for ($i = 0; $i < count($flat); $i += 2) {
            $pairs[$flat[$i]] = $flat[$i + 1];
        }
        ksort($pairs);

        return $pairs;
    }

    /**
     * The keys that 2.3.9 wrote into the channel of $component.
     *
     * @return array<string, array{type: string, value: mixed}>
     */
    private function fixture(string $component): array
    {
        $fixture = json_decode((string)file_get_contents(dirname(__DIR__, 3) . self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);

        return $fixture['channels'][$component];
    }
}
