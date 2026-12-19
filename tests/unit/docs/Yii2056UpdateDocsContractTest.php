<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\components\SubmittedInteger;
use app\models\Schedule;
use PHPUnit\Framework\TestCase;

/**
 * The update notes of yiisoft/yii2 2.0.56: the section is the newest, names
 * the release that composer.lock holds and the floor composer.json
 * requires, lists each advisory 2.0.56 fixes, and says how a running source
 * stack picks the framework up; the Rollback links the section.
 *
 * Regression (release gate of 2026-12-19): 2.18.0 locked yiisoft/yii2
 * 2.0.55, for which the Yii team published eleven advisories on
 * 2026-12-18; `composer audit` and the repository advisories of the lint
 * suite failed on them.
 */
final class Yii2056UpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.18.0 or older: Yii 2.0.56, security fixes of the framework';

    private const SECTION_ANCHOR = 'after-updating-from-2180-or-older-yii-2056-security-fixes-of-the-framework';

    private const UPDATING = 'docs/updating.md';

    /** The advisories of yiisoft/yii2 2.0.55 that 2.0.56 fixes. */
    private const ADVISORIES = [
        'GHSA-g7vq-gg3g-5pf9',
        'GHSA-rmxv-69x5-63hp',
        'GHSA-3g8x-5x32-5jjj',
        'GHSA-wwp6-3v9j-rvhm',
        'GHSA-977r-mvwm-vgmc',
        'GHSA-7h2p-8q5p-h4h8',
        'GHSA-hf8j-cjrj-739c',
        'GHSA-2q3v-f6g8-4cmp',
        'GHSA-m6cp-c4q2-54px',
        'GHSA-gcmh-9pjj-7fp4',
        'GHSA-v86j-g45c-7g78',
    ];

    public function testTheSectionIsTheNewest(): void
    {
        $this->assertUpdateSectionBetween(null, self::UPDATE_SECTION, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
    }

    public function testTheSectionNamesTheReleaseOfTheLockAndTheFloorOfTheRequirement(): void
    {
        $lock = json_decode($this->read('composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($lock);
        $version = array_column($lock['packages'], 'version', 'name')['yiisoft/yii2'] ?? null;
        $this->assertSame('2.0.56', $version, 'composer.lock holds the release the section names');

        $composer = json_decode($this->read('composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($composer);
        $this->assertSame('~2.0.56', $composer['require']['yiisoft/yii2'] ?? null, 'composer.json keeps 2.0.55 and older out');

        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $this->assertMentions('**Ansilume runs on yiisoft/yii2 ' . $version . '.**', $section, self::UPDATE_SECTION);
        $this->assertMentions('`composer.json` now requires `~2.0.56`', $section, self::UPDATE_SECTION);
    }

    public function testTheSectionListsEachAdvisory(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (self::ADVISORIES as $advisory) {
            $this->assertMentions($advisory, $section, self::UPDATE_SECTION);
        }
        $this->assertMentions('eleven advisories', $section, self::UPDATE_SECTION);
        $this->assertCount(11, self::ADVISORIES);
    }

    public function testTheSectionSaysHowARunningSourceStackTakesTheFramework(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $this->assertMentions('`docker compose restart queue-worker notification-worker schedule-runner runner-1 runner-2`', $section, self::UPDATE_SECTION);
        $this->assertMentions('`composer install --no-dev`', $section, self::UPDATE_SECTION);
    }

    /**
     * The two rules of Yii that 2.0.56 makes stricter, as the code has them
     * (SubmittedIntegerTest, ScheduleTest): a whole number with a final line
     * break, and a text field sent as an empty list.
     */
    public function testTheSectionSaysWhatTheStricterRulesRefuse(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $this->assertNull(SubmittedInteger::of("3\n"), 'a final line break is no whole number');
        $schedule = new Schedule(['timezone' => []]);
        $this->assertFalse($schedule->validate(['timezone']));
        foreach (
            [
                '**A whole number with a final line break is refused.**',
                'such as `"3\n"`',
                '(`finished_since`) so written filters nothing',
                '**A text field sent as an empty list is refused.**',
                '`422` `' . $schedule->getFirstError('timezone') . '`',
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
