<?php

declare(strict_types=1);

namespace app\tests\unit;

/**
 * A FIFO for the tests of code that must never open one: opening a FIFO
 * waits for a writer, and reading it waits for the writer to close. Its
 * writer, another process, writes the given text and ends once something
 * opens the FIFO for reading, so code that opens it reads the text and then
 * the end: its test fails instead of hanging, and fifoWasOpened() tells.
 * releaseFifo() lets the writer finish when nothing opened it.
 */
trait WritesToFifo
{
    /** How long fifoWasOpened() waits for the writer to end, in milliseconds. */
    private const FIFO_WRITER_GRACE_MS = 500;

    /**
     * @return resource the writer's process, for releaseFifo()
     */
    private static function fifoWithWriter(string $path, string $text): mixed
    {
        if (!posix_mkfifo($path, 0644)) {
            throw new \RuntimeException('Cannot make the FIFO ' . $path);
        }
        $pipes = [];
        $writer = proc_open(['sh', '-c', 'printf "%s" "$1" > "$2"', 'sh', $text, $path], [], $pipes);
        if (!is_resource($writer)) {
            throw new \RuntimeException('Cannot start the writer of ' . $path);
        }

        return $writer;
    }

    /**
     * Whether something opened the FIFO for reading since fifoWithWriter():
     * its writer has then written and ended. Asked once the code under test
     * returned, it gives the writer a moment to end.
     *
     * @param resource $writer
     */
    private static function fifoWasOpened(mixed $writer): bool
    {
        for ($waited = 0; $waited < self::FIFO_WRITER_GRACE_MS; $waited += 10) {
            if (!proc_get_status($writer)['running']) {
                return true;
            }
            usleep(10000);
        }

        return false;
    }

    /**
     * Opens the FIFO for reading and writing, which never waits, and keeps
     * it open until the writer has ended: its open() returns whenever it
     * comes, and its text goes into the FIFO's buffer.
     *
     * @param resource $writer
     */
    private static function releaseFifo(string $path, mixed $writer): void
    {
        $handle = fopen($path, 'r+');
        proc_close($writer);
        if ($handle !== false) {
            fclose($handle);
        }
    }
}
