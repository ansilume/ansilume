<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use app\components\ConsoleErrorHandler;
use app\components\QueueLogBehavior;
use app\components\WebErrorHandler;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Guard: every application config logs uncaught database errors without
 * their messages. The web and the console use Ansilume's error handlers
 * (Yii's own log the SQL statement with its values), the tests run the
 * console's, and every queue that logs its jobs uses QueueLogBehavior
 * (yii2-queue's LogBehavior logs it too). tests/integration/components/
 * UncaughtDatabaseErrorLogTest checks what they log.
 */
class ErrorHandlingConfigTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->savedEnv = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->savedEnv;
    }

    public function testTheWebUsesItsErrorHandlerAndKeepsTheErrorPage(): void
    {
        $handler = $this->components('web.php')['errorHandler'] ?? null;

        $this->assertSame(['class' => WebErrorHandler::class, 'errorAction' => 'site/error'], $handler);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function consoleConfigProvider(): array
    {
        return ['console' => ['console.php'], 'tests (a console application)' => ['test.php']];
    }

    #[DataProvider('consoleConfigProvider')]
    public function testTheConsoleUsesItsErrorHandler(string $file): void
    {
        $this->assertSame(['class' => ConsoleErrorHandler::class], $this->components($file)['errorHandler'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function workerQueueProvider(): array
    {
        return [
            'the queue-worker (worker/start)' => ['queue'],
            'the notification-worker (worker/start --queue=notificationQueue)' => ['notificationQueue'],
        ];
    }

    /**
     * Each queue that a worker of the console runs logs its jobs with
     * QueueLogBehavior.
     */
    #[DataProvider('workerQueueProvider')]
    public function testTheQueueWorkersLogJobsWithTheQueueLogBehavior(string $id): void
    {
        $queue = $this->components('console.php')[$id] ?? null;

        $this->assertIsArray($queue);
        $this->assertSame(QueueLogBehavior::class, $queue['as log'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function configProvider(): array
    {
        return ['web' => ['web.php'], 'console' => ['console.php'], 'test' => ['test.php']];
    }

    /**
     * A queue that gets a log behaviour gets QueueLogBehavior: the web only
     * pushes jobs, and the tests run none, so neither has one now. Every
     * queue of the application counts, the notification queue as the queue
     * of project syncs.
     */
    #[DataProvider('configProvider')]
    public function testEveryQueueLogBehaviourIsTheQueueLogBehavior(string $file): void
    {
        $queues = array_filter(
            $this->components($file),
            static fn (mixed $component): bool => is_a(self::className($component), \yii\queue\Queue::class, true),
        );
        $this->assertSame(['notificationQueue', 'queue'], self::sorted(array_keys($queues)), "{$file}: its queues");

        foreach ($queues as $id => $queue) {
            $this->assertIsArray($queue);
            foreach ($queue as $key => $value) {
                if (is_string($key) && str_starts_with($key, 'as ') && is_a(self::className($value), \yii\queue\LogBehavior::class, true)) {
                    $this->assertSame(QueueLogBehavior::class, self::className($value), "{$file}: behaviour '{$key}' of {$id}");
                }
            }
        }
    }

    /**
     * @param list<int|string> $keys
     * @return list<string>
     */
    private static function sorted(array $keys): array
    {
        $names = array_map('strval', $keys);
        sort($names);

        return $names;
    }

    /**
     * The tests' application runs with the console's error handler, as the
     * console does.
     */
    public function testTheTestApplicationRunsWithTheConsolesErrorHandler(): void
    {
        $app = \Yii::$app;
        $this->assertNotNull($app);

        $this->assertInstanceOf(ConsoleErrorHandler::class, $app->getErrorHandler());
    }

    /**
     * @return array<string, mixed>
     */
    private function components(string $file): array
    {
        $config = require dirname(__DIR__, 3) . '/config/' . $file;
        $this->assertIsArray($config);
        $components = $config['components'] ?? null;
        $this->assertIsArray($components);

        return $components;
    }

    private static function className(mixed $definition): string
    {
        if (is_array($definition)) {
            $definition = $definition['class'] ?? '';
        }

        return is_string($definition) ? $definition : '';
    }
}
