<?php

declare(strict_types=1);

namespace app\tests\unit\helpers;

use app\helpers\ProjectTreeHelper;
use PHPUnit\Framework\TestCase;

class ProjectTreeHelperTest extends TestCase
{
    public function testDrawsTheTreeWithDirectoriesLinksAndWhatCouldNotBeRead(): void
    {
        $tree = [
            self::node('playbooks', 'playbooks', 'dir', [
                self::node('locked', 'playbooks/locked', 'dir'),
                self::node('deploy.yml', 'playbooks/deploy.yml', 'file'),
            ]),
            self::node('private', 'private', 'dir'),
            self::node('etc', 'etc', 'link'),
            self::node('secret.yml', 'secret.yml', 'file'),
        ];

        $this->assertSame([
            '├── 📁 playbooks',
            '│   ├── 📁 locked' . ProjectTreeHelper::NOT_READABLE,
            '│   └── deploy.yml',
            '├── 📁 private' . ProjectTreeHelper::NOT_READABLE,
            '├── 🔗 etc',
            '└── secret.yml' . ProjectTreeHelper::NOT_READABLE,
        ], iterator_to_array(ProjectTreeHelper::lines($tree, ['playbooks/locked', 'private', 'secret.yml']), false));
    }

    public function testTheLastEntryOfANestedDirectoryIndentsWithoutALine(): void
    {
        $tree = [self::node('a', 'a', 'dir', [self::node('b', 'a/b', 'dir', [self::node('c.txt', 'a/b/c.txt', 'file')])])];

        $this->assertSame(['└── 📁 a', '    └── 📁 b', '        └── c.txt'], iterator_to_array(ProjectTreeHelper::lines($tree, []), false));
    }

    public function testAnEmptyTreeHasNoLines(): void
    {
        $this->assertSame([], iterator_to_array(ProjectTreeHelper::lines([], ['.']), false));
        $this->assertSame([], iterator_to_array(ProjectTreeHelper::lines(['not a node'], []), false));
        $this->assertSame([], iterator_to_array(ProjectTreeHelper::entries([], ['.']), false));
        $this->assertSame([], iterator_to_array(ProjectTreeHelper::entries(['not a node'], []), false));
    }

    /**
     * The project page links the file entries of the tree to the reader, so
     * each entry names what its line draws before the name, the name, the
     * path relative to the checkout, the type and whether the web server
     * could read it, in the order of lines().
     */
    public function testTheEntriesNameEachLineWithItsPathAndType(): void
    {
        $tree = [
            self::node('playbooks', 'playbooks', 'dir', [
                self::node('locked', 'playbooks/locked', 'dir'),
                self::node('deploy.yml', 'playbooks/deploy.yml', 'file'),
            ]),
            self::node('etc', 'etc', 'link'),
            self::node('secret.yml', 'secret.yml', 'file'),
        ];

        $this->assertSame([
            ['lead' => '├── 📁 ', 'name' => 'playbooks', 'path' => 'playbooks', 'type' => 'dir', 'readable' => true],
            ['lead' => '│   ├── 📁 ', 'name' => 'locked', 'path' => 'playbooks/locked', 'type' => 'dir', 'readable' => false],
            ['lead' => '│   └── ', 'name' => 'deploy.yml', 'path' => 'playbooks/deploy.yml', 'type' => 'file', 'readable' => true],
            ['lead' => '├── 🔗 ', 'name' => 'etc', 'path' => 'etc', 'type' => 'link', 'readable' => true],
            ['lead' => '└── ', 'name' => 'secret.yml', 'path' => 'secret.yml', 'type' => 'file', 'readable' => false],
        ], iterator_to_array(ProjectTreeHelper::entries($tree, ['playbooks/locked', 'secret.yml']), false));
    }

    /**
     * line() draws an entry of entries() as lines() draws it, so a page that
     * links some entries shows every other one as before.
     */
    public function testEachEntryDrawsTheLineOfLines(): void
    {
        $tree = [
            self::node('a', 'a', 'dir', [self::node('b.yml', 'a/b.yml', 'file'), self::node('c', 'a/c', 'link')]),
            self::node('d.txt', 'd.txt', 'file'),
        ];
        $unreadable = ['a/b.yml'];

        $drawn = [];
        foreach (ProjectTreeHelper::entries($tree, $unreadable) as $entry) {
            $drawn[] = ProjectTreeHelper::line($entry);
        }

        $this->assertSame(['├── 📁 a', '│   ├── b.yml' . ProjectTreeHelper::NOT_READABLE, '│   └── 🔗 c', '└── d.txt'], $drawn);
        $this->assertSame(iterator_to_array(ProjectTreeHelper::lines($tree, $unreadable), false), $drawn);
    }

    /**
     * A node without a type or name, as buildTree() never gives one, is an
     * entry without either: no icon and no link.
     */
    public function testANodeWithoutTypeOrNameIsAnEntryWithoutEither(): void
    {
        $this->assertSame(
            [['lead' => '└── ', 'name' => '', 'path' => '', 'type' => '', 'readable' => true]],
            iterator_to_array(ProjectTreeHelper::entries([[]], []), false)
        );
    }

    /**
     * @param list<array{name: string, rel: string, type: string, children: array<int, mixed>}> $children
     * @return array{name: string, rel: string, type: string, children: array<int, mixed>}
     */
    private static function node(string $name, string $rel, string $type, array $children = []): array
    {
        return ['name' => $name, 'rel' => $rel, 'type' => $type, 'children' => $children];
    }
}
