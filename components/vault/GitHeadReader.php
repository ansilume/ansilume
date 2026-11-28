<?php

declare(strict_types=1);

namespace app\components\vault;

/**
 * Reads the commit a checkout is at from its .git directory, without running
 * git: .git/HEAD holds a commit id (detached HEAD) or `ref: refs/...`, and the
 * ref is a loose file under .git or a line in .git/packed-refs.
 *
 * Not supported, the result is null: .git files (worktrees, submodules), the
 * reftable ref format, symbolic refs that point at other symbolic refs.
 *
 * The project file reader asks for the commit in a web request, as the web
 * server's user: every file is opened once (RegularFile), and a file it
 * cannot read gives no commit. A loose ref that is there is the commit,
 * whatever packed-refs says: one that cannot be read gives no commit, never
 * the older packed one.
 */
final class GitHeadReader
{
    private const MAX_REF_BYTES = 4096;

    private const MAX_PACKED_REFS_BYTES = 50000000;

    /**
     * @return string|null 40 (SHA-1) or 64 (SHA-256) lower-case hex digits
     */
    public static function sha(string $root): ?string
    {
        $gitDir = $root . '/.git';
        $head = is_dir($gitDir) ? self::read($gitDir . '/HEAD', self::MAX_REF_BYTES) : null;
        if ($head === null || !str_starts_with($head, 'ref:')) {
            return self::commitId((string)$head);
        }
        $ref = trim(substr($head, strlen('ref:')));
        if (!self::isSafeRef($ref)) {
            return null;
        }
        $loose = $gitDir . '/' . $ref;
        if (!is_file($loose)) {
            return self::packedRef($gitDir, $ref);
        }

        return self::commitId((string)self::read($loose, self::MAX_REF_BYTES));
    }

    /**
     * Below refs/ and without '..', so the ref cannot name a file outside
     * .git; git's ref name rules forbid the excluded characters anyway.
     */
    private static function isSafeRef(string $ref): bool
    {
        return preg_match('#^refs/[^\x00-\x20\x7F~^:?*\[\\\\]+$#', $ref) === 1 && !str_contains($ref, '..');
    }

    /**
     * `<commit id> <ref>` lines; '#' lines are comments, '^' lines peeled tags.
     */
    private static function packedRef(string $gitDir, string $ref): ?string
    {
        foreach (explode("\n", (string)self::read($gitDir . '/packed-refs', self::MAX_PACKED_REFS_BYTES)) as $line) {
            $fields = explode(' ', trim($line), 2);
            if (($fields[1] ?? null) === $ref) {
                return self::commitId($fields[0]);
            }
        }

        return null;
    }

    /**
     * The trimmed content of the regular file at $path, or null when it is
     * none, cannot be opened or holds more than $maxBytes (RegularFile).
     */
    private static function read(string $path, int $maxBytes): ?string
    {
        $content = RegularFile::content($path, $maxBytes);

        return $content === null ? null : trim($content);
    }

    private static function commitId(string $text): ?string
    {
        $id = strtolower(trim($text));

        return in_array(strlen($id), [40, 64], true) && ctype_xdigit($id) ? $id : null;
    }
}
