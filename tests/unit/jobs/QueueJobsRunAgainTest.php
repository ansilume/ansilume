<?php

declare(strict_types=1);

namespace app\tests\unit\jobs;

use app\components\AllowlistQueueSerializer;
use app\jobs\DeliverNotificationJob;
use app\jobs\LintProjectJob;
use app\jobs\LintTemplateJob;
use app\jobs\RedeliveredJobRunsAgain;
use app\jobs\SyncProjectJob;
use app\tests\integration\RestoresComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\base\InvalidConfigException;
use yii\queue\JobInterface;
use yii\queue\RetryableJobInterface;

/**
 * Guard: every job of jobs/ is a RetryableJobInterface through
 * RedeliveredJobRunsAgain. yii2-queue 3 acknowledges the message of a later
 * attempt without running it when its job is no RetryableJobInterface
 * (#528): a project sync, a lint run or a notification delivery whose
 * worker was restarted or killed would be dropped without a trace
 * (RedeliveredQueueJobTest, QueueMessagesAcrossTheUpdateTest). A new job
 * without the trait brings that back.
 *
 * A job's message is reserved for the job's getTtr(), which is the ttr of
 * the queue component the job names (QUEUE), as config/web.php,
 * config/console.php and config/test.php set it: 3600 seconds for the
 * queue-worker's queue, 120 for the notification queue
 * (NotificationQueueConfigTest).
 */
final class QueueJobsRunAgainTest extends TestCase
{
    use RestoresComponents;

    /** The ttr of each job, in seconds: that of its queue component. */
    private const TTRS = [
        SyncProjectJob::class => 3600,
        LintTemplateJob::class => 3600,
        LintProjectJob::class => 3600,
        DeliverNotificationJob::class => 120,
    ];

    protected function tearDown(): void
    {
        $this->restoreComponents();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function jobs(): array
    {
        $jobs = [];
        foreach (glob(dirname(__DIR__, 3) . '/jobs/*.php') ?: [] as $file) {
            $class = 'app\\jobs\\' . basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, JobInterface::class)) {
                $jobs[$class] = [$class];
            }
        }
        foreach (AllowlistQueueSerializer::ALLOWED_CLASSES as $class) {
            $jobs[$class] = [$class];
        }

        return $jobs;
    }

    public function testEveryJobIsGuarded(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::TTRS), array_keys(self::jobs()), 'Every job of jobs/ has its ttr here.');
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('jobs')]
    public function testTheJobRunsAgainWhenItsWorkerDied(string $class): void
    {
        $this->assertTrue(is_subclass_of($class, RetryableJobInterface::class), "{$class} is a RetryableJobInterface");
        $this->assertContains(RedeliveredJobRunsAgain::class, class_uses($class), "{$class} uses RedeliveredJobRunsAgain");

        /** @var RetryableJobInterface $job */
        $job = new $class();
        $this->assertTrue($job->canRetry(1, null), 'a message handed out again after attempt 1 runs');
        $this->assertTrue($job->canRetry(2, null), 'and after attempt 2');
        $this->assertFalse($job->canRetry(1, new \RuntimeException('The sync failed.')), 'a job that failed is not retried');
    }

    /**
     * The jobs load beside yii2-queue 2.3.9 too, whose RetryableJobInterface
     * declares getTtr() and canRetry($attempt, $error) without types: a
     * worker of a source installation that still runs 2.3.9 between
     * `git pull` and the restart of its containers. A typed parameter there
     * stops the process at the declaration ("must be compatible").
     *
     * @param class-string $class
     */
    #[DataProvider('jobs')]
    public function testTheJobLoadsBesideTheOldQueueToo(string $class): void
    {
        foreach ((new \ReflectionMethod($class, 'canRetry'))->getParameters() as $parameter) {
            $this->assertFalse($parameter->hasType(), "{$class}::canRetry() \${$parameter->getName()} has no type");
        }
        $this->assertSame('int', (string)(new \ReflectionMethod($class, 'getTtr'))->getReturnType());
    }

    /**
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function jobsInEveryApplication(): array
    {
        $cases = [];
        foreach (array_keys(self::TTRS) as $class) {
            foreach (['web.php', 'console.php', 'test.php'] as $file) {
                $cases[$class . ' in ' . $file] = [$class, $file];
            }
        }

        return $cases;
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('jobsInEveryApplication')]
    public function testTheTtrIsThatOfTheJobsQueue(string $class, string $file): void
    {
        /** @var string $component */
        $component = constant($class . '::QUEUE');
        $config = require dirname(__DIR__, 3) . '/config/' . $file;
        $definition = $config['components'][$component] ?? null;
        $this->assertIsArray($definition, "config/{$file} defines {$component}");
        $this->swapComponent($component, $definition);

        /** @var RetryableJobInterface $job */
        $job = new $class();
        $this->assertSame(self::TTRS[$class], $job->getTtr());
        $this->assertSame($definition['ttr'] ?? null, $job->getTtr(), "the ttr of {$component} in config/{$file}");
    }

    /**
     * A job whose component is no queue is a configuration error, never a
     * ttr of its own.
     */
    public function testAComponentThatIsNoQueueGivesNoTtr(): void
    {
        $this->swapComponent(DeliverNotificationJob::QUEUE, new \stdClass());

        $this->expectException(InvalidConfigException::class);
        (new DeliverNotificationJob())->getTtr();
    }
}
