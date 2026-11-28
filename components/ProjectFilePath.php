<?php

declare(strict_types=1);

namespace app\components;

use app\components\vault\RepoPath;

/**
 * The path checks of the project file reader: the requested text
 * (requested()), where it leads in the checkout (resolve()), and whether the
 * file the reader opened is the one there (refuseSwapped()).
 *
 * resolve() walks the path one segment at a time from the checkout's real
 * root and follows a symlink only as the last segment, the way the kernel
 * would, but by its target's text: a symlinked directory on the path, or a
 * target that leaves the checkout, is refused before anything outside the
 * checkout is looked at, so the answer never tells whether a file outside it
 * exists. What it returns has no symlink on it, and the reader opens that
 * path, never the link; a sync may change the checkout in between, so
 * refuseSwapped() checks the file the reader opened against that path.
 */
final class ProjectFilePath
{
    /** How many symlinks one path may follow, as Linux (MAXSYMLINKS); more is a loop. */
    private const MAX_LINKS = 40;

    /** @var list<string> the segments below the root the walk has reached */
    private array $resolved = [];

    /** @var list<string> the segments still to walk */
    private array $pending;

    /** How many symlinks the walk has followed. */
    private int $links = 0;

    private function __construct(private readonly string $root, string $relative)
    {
        $this->pending = $relative === '' ? [] : explode('/', $relative);
    }

    /**
     * The requested path normalised (RepoPath::normalize()): relative to the
     * checkout, '/' separated (a backslash counts as one), without '.'
     * segments, doubled or leading slashes; '' for the checkout itself.
     *
     * @throws ProjectFileRefusal invalid_path: no text, empty, longer than
     *         ProjectFile::MAX_PATH_BYTES, a control character, a '..'
     *         segment
     */
    public static function requested(mixed $path): string
    {
        if (!is_string($path)) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_INVALID_PATH, ProjectFile::PATH_NOT_TEXT);
        }
        $refusal = self::textRefusal($path);
        if ($refusal !== null) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_INVALID_PATH, $refusal);
        }

        // Never null: a '..' segment is refused.
        return (string)RepoPath::normalize($path);
    }

    /**
     * Where the normalised $relative leads in the checkout at $root, its
     * real path (realpath()): relative to $root, '' for the checkout itself.
     * A hidden segment of $relative is refused before the checkout is looked
     * at, so whether a hidden file exists is not told either.
     *
     * @throws ProjectFileRefusal hidden_path: a segment of $relative, or of
     *         where it leads, starts with '.'; outside: a symlinked directory
     *         on the path, a symlink whose target leaves the checkout;
     *         not_found: a directory on the path that is not there, more than
     *         MAX_LINKS symlinks (a loop)
     */
    public static function resolve(string $root, string $relative): string
    {
        self::refuseHidden($relative);
        $walk = new self($root, $relative);
        while ($walk->pending !== []) {
            $walk->step((string)array_shift($walk->pending));
        }
        $resolved = implode('/', $walk->resolved);
        self::refuseHidden($resolved);

        return $resolved;
    }

    /**
     * Refuses the opened $file unless it is the file at $path, the absolute
     * path resolve() led to, and $path is still its real path: a sync that
     * swapped a directory of the path, or the file, for a symlink between
     * resolve() and the open made the open reach another file, perhaps one
     * outside the checkout. The file must have the device and inode of the
     * entry at $path, so a symlink a sync removed again once the file was
     * open is found too.
     *
     * @throws ProjectFileRefusal syncing: the checkout changed while the file was read
     */
    public static function refuseSwapped(string $path, \SplFileObject $file): void
    {
        // realpath() answers from PHP's realpath cache, which may know the path as it was.
        clearstatcache(true);
        $opened = $file->fstat();
        $there = realpath($path) === $path ? self::identityOf($path) : null;
        if ($there === null || $there !== [$opened['dev'] ?? null, $opened['ino'] ?? null]) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_SYNCING, ProjectFile::CHECKOUT_CHANGED);
        }
    }

    /**
     * Why the requested text is no path the reader takes; null when it is.
     */
    private static function textRefusal(string $path): ?string
    {
        if ($path === '') {
            return ProjectFile::PATH_EMPTY;
        }
        if (strlen($path) > ProjectFile::MAX_PATH_BYTES) {
            return sprintf(ProjectFile::PATH_TOO_LONG, ProjectFile::MAX_PATH_BYTES);
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return ProjectFile::PATH_CONTROL_CHARACTER;
        }

        return in_array('..', explode('/', str_replace('\\', '/', $path)), true) ? ProjectFile::PATH_PARENT_SEGMENT : null;
    }

    /**
     * @throws ProjectFileRefusal hidden_path: a segment of $relative starts with '.'
     */
    private static function refuseHidden(string $relative): void
    {
        foreach (explode('/', $relative) as $segment) {
            if (str_starts_with($segment, '.')) {
                throw new ProjectFileRefusal(ProjectFile::OUTCOME_HIDDEN_PATH, ProjectFile::HIDDEN_NAME);
            }
        }
    }

    /**
     * Walks one segment: '' and '.' stay, '..' goes up, a name goes down;
     * a symlink is followed when it is the last segment.
     *
     * @throws ProjectFileRefusal
     */
    private function step(string $segment): void
    {
        if ($segment === '' || $segment === '.') {
            return;
        }
        if ($segment === '..') {
            $this->up();

            return;
        }
        $this->resolved[] = $segment;
        $path = $this->root . '/' . implode('/', $this->resolved);
        $target = self::linkTarget($path);
        if ($target !== null) {
            $this->follow($target);
        } elseif ($this->pending !== [] && !is_dir($path)) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_FOUND, ProjectFile::FILE_NOT_FOUND);
        }
    }

    /**
     * @throws ProjectFileRefusal outside: up from the checkout's root
     */
    private function up(): void
    {
        if ($this->resolved === []) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_OUTSIDE, ProjectFile::LEAVES_CHECKOUT);
        }
        array_pop($this->resolved);
    }

    /**
     * Continues the walk at $target, the target of the symlink that is the
     * last segment walked: a relative target from the link's directory, an
     * absolute one from the root when it lies in the checkout.
     *
     * @throws ProjectFileRefusal
     */
    private function follow(string $target): void
    {
        if ($this->pending !== []) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_OUTSIDE, ProjectFile::LEAVES_CHECKOUT);
        }
        if (++$this->links > self::MAX_LINKS) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_FOUND, ProjectFile::FILE_NOT_FOUND);
        }
        array_pop($this->resolved);
        if (!str_starts_with($target, '/')) {
            $this->pending = explode('/', $target);

            return;
        }
        $this->resolved = [];
        $this->pending = $this->belowRoot($target);
    }

    /**
     * The segments of the absolute $target below the root, compared by its
     * text: the target must name the root's real path.
     *
     * @return list<string>
     * @throws ProjectFileRefusal outside: the target lies elsewhere
     */
    private function belowRoot(string $target): array
    {
        if ($target === $this->root) {
            return [];
        }
        if (!str_starts_with($target, $this->root . '/')) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_OUTSIDE, ProjectFile::LEAVES_CHECKOUT);
        }

        return explode('/', substr($target, strlen($this->root) + 1));
    }

    /**
     * The target of $path as it is written when it is a symlink; null when
     * it is none, or is gone. SplFileInfo throws where readlink() warns, and
     * asks once, where is_link() and then readlink() would race a sync.
     */
    private static function linkTarget(string $path): ?string
    {
        try {
            return (string)(new \SplFileInfo($path))->getLinkTarget();
        } catch (\RuntimeException | \ValueError $e) {
            return null;
        }
    }

    /**
     * The device and inode of the entry at $path (stat()), or null when it
     * is gone: stat() warns for a path it cannot stat, which the error
     * handler would turn into an exception.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function identityOf(string $path): ?array
    {
        set_error_handler(static fn (): bool => true);
        try {
            $stat = stat($path);
        } finally {
            restore_error_handler();
        }

        return $stat === false ? null : [$stat['dev'], $stat['ino']];
    }
}
