<?php

declare(strict_types=1);

namespace app\helpers;

/**
 * The lines of the repository structure on the project page, drawn from
 * ProjectFilesystemScanner::buildTree() as `tree` draws them: a directory
 * marked 📁, a symlink 🔗 (shown, never followed), and a path the web server
 * could not read (ProjectFilesystemScanner::unreadable()) NOT_READABLE.
 *
 * lines() gives the lines as text; entries() gives what each line is made
 * of, so that the page can link the name of a file entry to the reader and
 * draw every other line as lines() does (line()).
 */
class ProjectTreeHelper
{
    /** Follows the name of a path the web server could not read. */
    public const NOT_READABLE = ' (not readable)';

    private const ICONS = ['dir' => '📁 ', 'link' => '🔗 '];

    /**
     * The lines one at a time, so that a large tree is never held as one
     * list or string.
     *
     * @param array<int, mixed> $nodes ProjectFilesystemScanner::buildTree()
     * @param list<string> $unreadable ProjectFilesystemScanner::unreadable()
     * @return \Generator<int, string> the lines, not encoded
     */
    public static function lines(array $nodes, array $unreadable): \Generator
    {
        foreach (self::entries($nodes, $unreadable) as $entry) {
            yield self::line($entry);
        }
    }

    /**
     * The entries one at a time, in the order of lines(): what the line
     * draws before the name (lead: the branches of the tree and the icon of
     * a directory or a symlink), the name, the path relative to the project
     * directory, the type of buildTree() ('dir', 'file' or 'link') and
     * whether the web server could read it. None of it encoded.
     *
     * @param array<int, mixed> $nodes ProjectFilesystemScanner::buildTree()
     * @param list<string> $unreadable ProjectFilesystemScanner::unreadable()
     * @return \Generator<int, array{lead: string, name: string, path: string, type: string, readable: bool}>
     */
    public static function entries(array $nodes, array $unreadable): \Generator
    {
        yield from self::walk($nodes, array_flip($unreadable), '');
    }

    /**
     * The line of an entry of entries(), as lines() draws it, not encoded.
     *
     * @param array{lead: string, name: string, path: string, type: string, readable: bool} $entry
     */
    public static function line(array $entry): string
    {
        return $entry['lead'] . $entry['name'] . ($entry['readable'] ? '' : self::NOT_READABLE);
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, int> $unreadable the paths as keys
     * @return \Generator<int, array{lead: string, name: string, path: string, type: string, readable: bool}>
     */
    private static function walk(array $nodes, array $unreadable, string $prefix): \Generator
    {
        $nodes = array_values(array_filter($nodes, 'is_array'));
        foreach ($nodes as $i => $node) {
            $isLast = $i === count($nodes) - 1;
            $path = (string)($node['rel'] ?? '');
            $type = (string)($node['type'] ?? '');
            yield [
                'lead' => $prefix . ($isLast ? '└── ' : '├── ') . (self::ICONS[$type] ?? ''),
                'name' => (string)($node['name'] ?? ''),
                'path' => $path,
                'type' => $type,
                'readable' => !isset($unreadable[$path]),
            ];
            $children = $node['children'] ?? [];
            if (is_array($children) && $children !== []) {
                yield from self::walk($children, $unreadable, $prefix . ($isLast ? '    ' : '│   '));
            }
        }
    }
}
