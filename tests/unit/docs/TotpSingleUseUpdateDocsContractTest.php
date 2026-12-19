<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\controllers\ProfileController;
use app\models\TotpVerifyForm;
use PHPUnit\Framework\TestCase;

/**
 * The update notes of single-use TOTP codes (RFC 6238 section 5.2): the
 * section names the column and the migration that adds it, the error a used
 * code gets (the one of a wrong code), the lockout it counts toward and the
 * answer to a second confirmation of one setup, as the code has them; the
 * Rollback names the migration and links the section; README states that a
 * code is accepted once.
 */
final class TotpSingleUseUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.18.0 or older: a two-factor code signs in once';

    private const SECTION_ANCHOR = 'after-updating-from-2180-or-older-a-two-factor-code-signs-in-once';

    private const UPDATING = 'docs/updating.md';

    private const MIGRATION = 'm000099_000000_add_user_totp_last_used_step';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/migrations/' . self::MIGRATION . '.php';
    }

    public function testTheSectionFollowsTheQueueOfTheSameUpdate(): void
    {
        $this->assertUpdateSectionBetween(YiiQueue3UpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, Mariadb123UpdateDocsContractTest::UPDATE_SECTION);
    }

    public function testTheSectionSaysWhatChanged(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'RFC 6238 section 5.2',
                '`user.' . \m000099_000000_add_user_totp_last_used_step::COLUMN . '`',
                '`' . self::MIGRATION . '`',
                '`' . str_replace('%d', 'N', TotpVerifyForm::INVALID_CODE) . '`',
                'counts toward the lockout (5 attempts, 5 minutes)',
                '`' . ProfileController::TOTP_ALREADY_ENABLED . '`',
                'Disabling two-factor authentication forgets the step.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertSame('user', trim(\m000099_000000_add_user_totp_last_used_step::TABLE, '{}%'));
    }

    public function testTheRollbackNamesTheMigrationAndLinksTheSection(): void
    {
        $this->assertSame(
            self::SECTION_ANCHOR,
            str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# '))))
        );
        $rollback = $this->flat(self::UPDATING, '## Rollback');
        $this->assertMentions('the migration `m000099`, which adds the column `user.totp_last_used_step`), pin 2.18.0: it ignores the column, so the migration needs no revert.', $rollback, '## Rollback');
        $this->assertMentions('[After updating from 2.18.0 or older](#' . self::SECTION_ANCHOR . ')', $rollback, '## Rollback');
    }

    public function testTheReadmeSaysACodeIsAcceptedOnce(): void
    {
        $this->assertMentions('each code is accepted once (RFC 6238 section 5.2)', $this->flat('README.md'), 'README.md');
    }
}
