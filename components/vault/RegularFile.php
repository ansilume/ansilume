<?php

declare(strict_types=1);

namespace app\components\vault;

/**
 * Reads a small file of a checkout in a web request (.git/HEAD and its refs
 * for GitHeadReader, ansible.cfg for AnsibleCfgVaultReader), as the web
 * server's user, while a sync may change the checkout: the file is opened
 * once with SplFileObject, which throws where file_get_contents() warns (the
 * error handler turned that warning into an exception, a 500), and its size
 * is that of the opened file. is_readable() is no check: it asks the real
 * user, not the effective one.
 */
final class RegularFile
{
    /**
     * The content of the regular file at $path, or null when it is none,
     * cannot be opened (unreadable, or removed since is_file()) or holds
     * more than $maxBytes. is_file() keeps a FIFO from being opened, which
     * would wait for a writer; the file is read no further than its size.
     */
    public static function content(string $path, int $maxBytes): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        // No ValueError to catch: is_file() answers false for a path with a
        // NUL byte, the one for which SplFileObject would throw it.
        try {
            $file = new \SplFileObject($path, 'rb');
        } catch (\RuntimeException | \LogicException $e) {
            return null;
        }
        $stat = $file->fstat();
        $size = is_int($stat['size'] ?? null) ? $stat['size'] : 0;
        if ($size > $maxBytes) {
            return null;
        }

        // fread() takes no length of 0, and gives false only for a read
        // error, which PHP reports as a notice that the error handler turns
        // into an exception first.
        return $size === 0 ? '' : (string)$file->fread($size);
    }
}
