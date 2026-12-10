<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\ProjectFile;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the reader answers for one requested file: the file, a whole-file
 * vault without its content, or a refusal with the HTTP status the page and
 * the API answer it with and the reason they name.
 */
class ProjectFileTest extends TestCase
{
    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    /**
     * The table of the design: every outcome with its HTTP status.
     */
    public function testEveryOutcomeHasItsStatus(): void
    {
        $this->assertSame([
            ProjectFile::OUTCOME_SHOWN => 200,
            ProjectFile::OUTCOME_VAULT_FILE => 200,
            ProjectFile::OUTCOME_INVALID_PATH => 400,
            ProjectFile::OUTCOME_HIDDEN_PATH => 403,
            ProjectFile::OUTCOME_OUTSIDE => 403,
            ProjectFile::OUTCOME_PASSWORD_SOURCE => 403,
            ProjectFile::OUTCOME_NOT_FOUND => 404,
            ProjectFile::OUTCOME_NOT_A_FILE => 422,
            ProjectFile::OUTCOME_UNREADABLE => 404,
            ProjectFile::OUTCOME_TOO_LARGE => 413,
            ProjectFile::OUTCOME_BINARY => 415,
            ProjectFile::OUTCOME_NOT_SYNCED => 409,
            ProjectFile::OUTCOME_SYNCING => 409,
            ProjectFile::OUTCOME_CFG_UNREADABLE => 409,
        ], ProjectFile::STATUSES);
        $this->assertSame(
            ['shown', 'vault_file', 'invalid_path', 'hidden_path', 'outside', 'password_source', 'not_found', 'not_a_file', 'unreadable', 'too_large', 'binary', 'not_synced', 'syncing', 'cfg_unreadable'],
            array_keys(ProjectFile::STATUSES)
        );
    }

    public function testAShownFileCarriesItsText(): void
    {
        $file = ProjectFile::shown('site.yml', "- hosts: all\n", 13, self::SHA1, 2);

        $this->assertSame('site.yml', $file->path);
        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome);
        $this->assertSame(200, $file->httpStatus);
        $this->assertNull($file->reason);
        $this->assertSame("- hosts: all\n", $file->content);
        $this->assertSame(13, $file->bytes);
        $this->assertSame(self::SHA1, $file->commit);
        $this->assertFalse($file->wholeFileVault);
        $this->assertSame(2, $file->maskedValues);
        $this->assertSame('yaml', $file->language);
        $this->assertTrue($file->isAnswered());
        $this->assertTrue($file->hasContent());
    }

    public function testAnEmptyFileHasContent(): void
    {
        $file = ProjectFile::shown('empty.yml', '', 0, self::SHA1, 0);

        $this->assertTrue($file->isAnswered());
        $this->assertTrue($file->hasContent(), 'an empty text is content');
        $this->assertSame('', $file->content);
    }

    public function testAWholeFileVaultIsShownAsSuchWithoutContent(): void
    {
        $file = ProjectFile::vaultFile('group_vars/all/vault.yml', 420, null);

        $this->assertSame(ProjectFile::OUTCOME_VAULT_FILE, $file->outcome);
        $this->assertSame(200, $file->httpStatus);
        $this->assertSame(ProjectFile::WHOLE_FILE_VAULT, $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(420, $file->bytes);
        $this->assertTrue($file->wholeFileVault);
        $this->assertSame(0, $file->maskedValues);
        $this->assertSame('yaml', $file->language);
        $this->assertTrue($file->isAnswered(), 'the page and the API answer it with 200, as a vault badge');
        $this->assertFalse($file->hasContent(), 'its content is never shown');
    }

    public function testARefusalNamesItsReasonAndStatus(): void
    {
        $file = ProjectFile::refused('big.yml', ProjectFile::OUTCOME_TOO_LARGE, 'too large', self::SHA1, 600000);

        $this->assertSame('big.yml', $file->path);
        $this->assertSame(413, $file->httpStatus);
        $this->assertSame('too large', $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(600000, $file->bytes);
        $this->assertSame(self::SHA1, $file->commit);
        $this->assertFalse($file->wholeFileVault);
        $this->assertSame('', $file->language, 'nothing is highlighted');
        $this->assertFalse($file->isAnswered());
        $this->assertFalse($file->hasContent());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notARefusalProvider(): array
    {
        return [
            'shown' => [ProjectFile::OUTCOME_SHOWN],
            'vault_file' => [ProjectFile::OUTCOME_VAULT_FILE],
            'unknown' => ['forbidden'],
        ];
    }

    #[DataProvider('notARefusalProvider')]
    public function testOnlyARefusalOutcomeMakesARefusal(string $outcome): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(ProjectFile::NOT_A_REFUSAL, $outcome));

        ProjectFile::refused('site.yml', $outcome, 'reason');
    }
}
