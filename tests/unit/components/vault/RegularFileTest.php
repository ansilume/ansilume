<?php

declare(strict_types=1);

namespace app\tests\unit\components\vault;

use app\components\vault\RegularFile;
use app\tests\unit\RunsUnprivileged;
use app\tests\unit\WritesToFifo;
use PHPUnit\Framework\TestCase;

/**
 * The small files of a checkout that a web request reads (.git/HEAD, its
 * refs, ansible.cfg): opened once, with SplFileObject, which throws where
 * file_get_contents() warns; a file that cannot be read has no content.
 */
class RegularFileTest extends TestCase
{
    use RunsUnprivileged;
    use TemporaryTree;
    use WritesToFifo;

    protected function tearDown(): void
    {
        $this->removeTrees();
    }

    public function testGivesTheContentOfAFileOfAtMostTheLimit(): void
    {
        $root = $this->newTree();
        $this->put($root, 'exact', "12345\n");
        $this->put($root, 'empty', '');
        symlink('exact', $root . '/link');

        $this->assertSame("12345\n", RegularFile::content($root . '/exact', 6));
        $this->assertSame("12345\n", RegularFile::content($root . '/link', 6), 'a symlink to a file is read');
        $this->assertSame('', RegularFile::content($root . '/empty', 6));
    }

    public function testAFileAboveTheLimitHasNoContent(): void
    {
        $root = $this->newTree();
        $this->put($root, 'large', "123456\n");

        $this->assertNull(RegularFile::content($root . '/large', 6));
    }

    public function testWhatIsNoFileHasNoContent(): void
    {
        $root = $this->newTree();
        mkdir($root . '/directory');
        symlink('missing', $root . '/dangling');

        $this->assertNull(RegularFile::content($root . '/missing', 100));
        $this->assertNull(RegularFile::content($root . '/directory', 100));
        $this->assertNull(RegularFile::content($root . '/dangling', 100));
        $this->assertNull(RegularFile::content($root . "/a\0b", 100), 'no file has a NUL byte in its name');
    }

    /**
     * Regression (GitHeadReader, AnsibleCfgVaultReader): is_readable() asks
     * the real user, and file_get_contents() warned, which the error handler
     * turns into an exception.
     */
    public function testAFileTheWebServerMayNotReadHasNoContent(): void
    {
        $root = $this->newTree();
        $this->put($root, 'secret', "x\n", 0600);

        $this->assertNull(self::unprivileged(static fn (): ?string => RegularFile::content($root . '/secret', 100)));
        $this->assertSame("x\n", RegularFile::content($root . '/secret', 100));
    }

    /**
     * Opening a FIFO waits for a writer (WritesToFifo: code that opened it
     * would read the writer's text).
     */
    public function testAFifoIsNeverOpened(): void
    {
        $root = $this->newTree();
        $writer = self::fifoWithWriter($root . '/fifo', "text\n");
        try {
            $this->assertNull(RegularFile::content($root . '/fifo', 100));
            $this->assertFalse(self::fifoWasOpened($writer), 'the FIFO was opened');
        } finally {
            self::releaseFifo($root . '/fifo', $writer);
        }
    }
}
