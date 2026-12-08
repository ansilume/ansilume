<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\services\notification\NotificationDeliveryService;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use PHPUnit\Framework\TestCase;

/**
 * Contract: the update notes of the release after 2.16.4 (docs/updating.md)
 * say that the images are built with Composer 2.11 instead of 2.10, which
 * package updates fix which advisories, that a runner installed without
 * Docker now stops on a .env with an unclosed quote (with the message it
 * prints), that a project sync or a lint run whose worker stopped runs
 * again while a notification delivery waits for the sweep as before, that no
 * schedule moves, and that going back needs nothing.
 *
 * The notes are history: the images and Docker Compose's message are
 * quoted as fixed text. What they say about the code is checked against
 * it: the locked packages are at least the versions they name, phpdotenv's
 * message is the one the locked phpdotenv gives (when a later release
 * changes it, quote it here as fixed text), and the time limits are those
 * of config/console.php.
 */
final class Composer211UpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.16.4 or older: Composer 2.11, dependency fixes, queue jobs of a worker that stopped';

    private const SECTION_ANCHOR = 'after-updating-from-2164-or-older-composer-211-dependency-fixes-queue-jobs-of-a-worker-that-stopped';

    private const UPDATING = 'docs/updating.md';

    /**
     * The packages the notes name: the version they name, the words they
     * name it with, and the advisories it fixes.
     */
    private const FIXES = [
        'vlucas/phpdotenv' => ['5.8.1', 'vlucas/phpdotenv 5.8.1', ['GHSA-9wq6-fmxc-f5rf', 'GHSA-cj75-hrg2-rf88', 'GHSA-v37r-475v-c294', 'GHSA-3jfq-76j9-qmgg']],
        'egulias/email-validator' => ['4.0.5', 'egulias/email-validator 4.0.5', ['GHSA-9h5m-6mj8-8r36']],
        'predis/predis' => ['3.8.0', 'predis/predis 3.8.0', ['GHSA-8hxw-46gv-qcm9']],
        'pdepend/pdepend' => ['3.1.0', 'pdepend/pdepend 3.1.0', ['GHSA-3v6p-9fw4-w68r']],
        'symfony/yaml' => ['7.4.25', 'symfony/yaml 7.4.25', []],
        'yiisoft/yii2-queue' => ['2.3.9', 'yii2-queue 2.3.9 runs it again', []],
        'dragonmantank/cron-expression' => ['3.6.1', 'The cron library (3.6.1)', []],
    ];

    /** The .env line the notes take as their example, line 2 of the runner's .env. */
    private const UNCLOSED = 'RUNNER_NAME="bare-runner-1';

    /**
     * What Docker Compose answers for such a .env, as the notes quote it:
     * the words of its error only, as the path and the line it names
     * depend on the file.
     */
    private const COMPOSE_REFUSAL = 'Docker Compose has always refused such a `.env` itself (`unterminated quoted value`)';

    public function testTheSectionFollowsTheReleaseAfter2165(): void
    {
        $this->assertUpdateSectionBetween(AnsibleToolchainUpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, Mariadb101120UpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
        $this->assertMentions(
            'To roll back from the update after 2.16.4 (Composer 2.11 and dependency fixes; no migration), pin 2.16.4: it needs nothing else. See **Going back** at the end of [After updating from 2.16.4 or older](#' . self::SECTION_ANCHOR . ').',
            $this->flat(self::UPDATING, '## Rollback'),
            'the rollback'
        );
    }

    public function testTheSectionSaysTheImagesAreBuiltWithComposer211(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertMentions('**The images are built with Composer 2.11.** Up to 2.16.4 they took the Composer binary from `composer:2.10`,', $flat, self::UPDATE_SECTION);
        $this->assertMentions('GHSA-jhfp-4ppm-crmm (High, 8.8)', $flat, self::UPDATE_SECTION);
        $this->assertMentions('a source installation now pulls `composer:2.11` from Docker Hub when it builds (see [Manual update — source](#manual-update--source-git)).', $flat, self::UPDATE_SECTION);
        $this->assertStringContainsString("\n## Manual update — source (git)\n", $this->read(self::UPDATING));
    }

    /**
     * Each package the notes name is locked at least at the version they
     * name, and the notes name the advisories that version fixes.
     */
    public function testTheLockHasEveryFixTheSectionNames(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $locked = $this->lockedVersions();

        foreach (self::FIXES as $package => [$version, $named, $advisories]) {
            $this->assertMentions($named, $flat, self::UPDATE_SECTION);
            $this->assertArrayHasKey($package, $locked, "composer.lock has {$package}");
            $this->assertTrue(version_compare(ltrim($locked[$package], 'v'), $version, '>='), "composer.lock has {$package} {$locked[$package]}, older than {$version}");
            foreach ($advisories as $advisory) {
                $this->assertMentions($advisory, $flat, self::UPDATE_SECTION);
            }
        }
    }

    /**
     * The message the notes quote is the one the locked phpdotenv gives
     * for their example, and they say which installations it reaches.
     */
    public function testTheSectionQuotesTheRefusalOfAnUnclosedQuote(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $runnerEnv = "API_URL=https://ansilume.example.com\n" . self::UNCLOSED . "\nRUNNER_BOOTSTRAP_SECRET=x\n";
        try {
            Dotenv::parse($runnerEnv);
            $this->fail('phpdotenv refuses an unclosed quote.');
        } catch (InvalidFileException $e) {
            $message = $e->getMessage();
        }

        $this->assertStringContainsString("```text\n{$message}\n```", $section);
        $this->assertMentions('as `' . self::UNCLOSED . '`,', $flat, self::UPDATE_SECTION);
        $this->assertMentions(self::COMPOSE_REFUSAL, $flat, self::UPDATE_SECTION);
        $this->assertMentions('only a runner installed without Docker (see [Running Without Docker](runners.md#running-without-docker)) reads its `.env` with phpdotenv alone.', $flat, self::UPDATE_SECTION);
        $this->assertStringContainsString("\n## Running Without Docker\n", $this->read('docs/runners.md'));
    }

    /**
     * The time limits the notes name are those of the queues in
     * config/console.php, and the 3 minutes after which the notification
     * sweep gives a claimed delivery back are its STALE_SENDING_SECONDS.
     * Review finding: the notes said 2.3.9 sends a delivery whose worker
     * stopped again; its claim stays until the sweep, as before.
     */
    public function testTheSectionNamesTheTimeLimitsOfTheQueues(): void
    {
        $console = $this->read('config/console.php');
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertSame(1, preg_match("/'queue' => \\[.*?'ttr' => (\\d+),/s", $console, $queue));
        $this->assertSame(1, preg_match("/'notificationQueue' => \\[.*?'ttr' => (\\d+),/s", $console, $notifications));
        $this->assertSame(180, NotificationDeliveryService::STALE_SENDING_SECONDS);
        $this->assertMentions("once the job's time limit has passed since a worker took it ({$queue[1]} seconds for a project sync and a lint run).", $flat, self::UPDATE_SECTION);
        $this->assertMentions("its delivery stays claimed until the notification sweep gives it back, after 3 minutes, and the job that the queue hands out again (after {$notifications[1]} seconds) finds it claimed and sends nothing.", $flat, self::UPDATE_SECTION);
        $this->assertMentions('yii2-queue 2.3.9 runs it again, as releases before 2.3.8 did;', $flat, self::UPDATE_SECTION);
        $this->assertMentions('**Schedules: nothing changes.**', $flat, self::UPDATE_SECTION);
        $this->assertMentions('**Going back.** Nothing to do: this release changes no schema and no setting.', $flat, self::UPDATE_SECTION);
    }

    /**
     * The locked versions of composer.lock, production and development
     * packages, by name.
     *
     * @return array<string, string>
     */
    private function lockedVersions(): array
    {
        $lock = json_decode($this->read('composer.lock'), true);
        $this->assertIsArray($lock);
        $versions = [];
        foreach (['packages', 'packages-dev'] as $group) {
            foreach ((array)($lock[$group] ?? []) as $package) {
                $versions[(string)$package['name']] = (string)$package['version'];
            }
        }

        return $versions;
    }
}
