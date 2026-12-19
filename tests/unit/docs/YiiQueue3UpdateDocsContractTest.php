<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\jobs\DeliverNotificationJob;
use app\jobs\SyncProjectJob;
use PHPUnit\Framework\TestCase;

/**
 * The update notes of the move to yii2-queue 3: the section is the newest,
 * names the release the lock holds, says that the messages queued before
 * the update run after it and after going back, the time limits after
 * which a job whose worker stopped runs again (the ttr of each queue in
 * config/console.php), and the restart of the workers after a
 * `composer install` in a running stack; the Rollback links the section.
 */
final class YiiQueue3UpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.18.0 or older: the queue runs on yii2-queue 3';

    private const SECTION_ANCHOR = 'after-updating-from-2180-or-older-the-queue-runs-on-yii2-queue-3';

    private const UPDATING = 'docs/updating.md';

    public function testTheSectionIsTheNewest(): void
    {
        // The newest but for the LDAP sign-ins of the same update.
        $this->assertUpdateSectionBetween(LdapIdentityUpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, TotpSingleUseUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
    }

    public function testTheSectionNamesTheReleaseOfTheLock(): void
    {
        $lock = json_decode($this->read('composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($lock);
        $versions = array_column($lock['packages'], 'version', 'name');

        $this->assertMentions('run on yiisoft/yii2-queue ' . $versions['yiisoft/yii2-queue'] . ' instead of 2.3.9.', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
        $this->assertMentions('yiisoft/yii2-symfonymailer ' . $versions['yiisoft/yii2-symfonymailer'] . ' sends the mails', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
    }

    public function testTheSectionSaysWhatHappensToTheQueuedMessages(): void
    {
        $config = require $this->root() . '/config/console.php';
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'what 2.18.0 queued before the update runs after it',
                'what the new release queues runs after going back to 2.18.0. Nothing needs to be drained before the update.',
                'runs again once its time limit has passed since a worker took it, ' . $config['components'][SyncProjectJob::QUEUE]['ttr'] . ' seconds, and a notification delivery after ' . $config['components'][DeliverNotificationJob::QUEUE]['ttr'] . ' seconds',
                'A job that failed does not run again, as before.',
                '`docker compose restart queue-worker notification-worker`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
    }

    public function testTheRollbackLinksTheSection(): void
    {
        $this->assertMentions('[After updating from 2.18.0 or older](#' . self::SECTION_ANCHOR . ')', $this->flat(self::UPDATING, '## Rollback'), '## Rollback');
    }
}
