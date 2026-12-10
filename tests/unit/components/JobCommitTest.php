<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\JobCommit;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * JobCommit::sameAsServer(): whether the server's copy of the job's project
 * is at the commit the job ran, which the job page words as
 * JobCommit::SERVER_SAME or SERVER_DIFFERS; null, and no wording, when
 * either commit is unknown.
 */
class JobCommitTest extends TestCase
{
    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    private const OTHER_SHA1 = '1b2e3f4a5c6d7e8f90a1b2c3d4e5f60718293a4b';

    /**
     * @return array<string, array{0: string|null, 1: string|null, 2: bool|null}>
     */
    public static function comparisonProvider(): array
    {
        return [
            'the same commit' => [self::SHA1, self::SHA1, true],
            'another commit' => [self::SHA1, self::OTHER_SHA1, false],
            'no commit of the job' => [null, self::SHA1, null],
            'no commit of the server\'s copy' => [self::SHA1, null, null],
            'neither' => [null, null, null],
        ];
    }

    #[DataProvider('comparisonProvider')]
    public function testTheServersCopyIsComparedOnlyWhenBothCommitsAreKnown(?string $revision, ?string $serverCommit, ?bool $same): void
    {
        $this->assertSame($same, (new JobCommit($revision, 'site.yml', null, $serverCommit))->sameAsServer());
    }

    public function testTheWordingNamesSameAndDiffers(): void
    {
        $this->assertStringContainsString('same commit', JobCommit::SERVER_SAME);
        $this->assertSame("The server's copy of the project differs: it is at c596442.", sprintf(JobCommit::SERVER_DIFFERS, 'c596442'));
    }
}
