<?php

declare(strict_types=1);

namespace app\components;

use app\models\Project;
use app\services\ProjectFilesystemScanner;

/**
 * What the project page and GET /api/v1/projects/{id}/files list of a
 * project's files, computed in this one place so that the two list the
 * same: the directory of its files (ProjectCheckout::root(): a git
 * project's checkout, a manual project's directory), the detected
 * playbooks, the tree, the paths the web server could not read, and the
 * page's note on them. A project without such a directory lists nothing.
 *
 * The names are the bytes the directory holds. The page encodes them
 * (Html::encode(), which substitutes what is no UTF-8); JSON cannot carry
 * such bytes, so the API answers scrubbed().
 */
final class ProjectFilesListing
{
    /**
     * @param string|null $root the directory listed (ProjectCheckout::root()), null when there is none
     * @param array<int, string> $playbooks ProjectFilesystemScanner::detectPlaybooks()
     * @param array<int, array{name: string, rel: string, type: string, children: array<int, mixed>}> $tree ProjectFilesystemScanner::buildTree()
     * @param list<string> $unreadable ProjectFilesystemScanner::unreadable(); none while the project syncs
     * @param string|null $note why nothing is listed, or what the web server could not read; null when there is nothing to say
     */
    private function __construct(
        public readonly ?string $root,
        public readonly array $playbooks,
        public readonly array $tree,
        public readonly array $unreadable,
        public readonly ?string $note,
    ) {
    }

    /**
     * The listing of $project's files as they are now. No unreadable marks
     * while the project syncs: a sync replaces files while they are read,
     * and those are no permission problem. Without a directory, the note
     * says why, when it can: ProjectCheckout::refusalOf() for a manual
     * directory that is refused, else ProjectFilesNote::of().
     */
    public static function of(Project $project, ProjectCheckout $checkout): self
    {
        $root = $checkout->root($project);
        if ($root === null) {
            return new self(null, [], [], [], $checkout->refusalOf($project) ?? ProjectFilesNote::of($project, null, [], false));
        }
        $scanner = new ProjectFilesystemScanner();
        $playbooks = $scanner->detectPlaybooks($root);
        $tree = $scanner->buildTree($root, $root);
        $unreadable = $project->status === Project::STATUS_SYNCING ? [] : $scanner->unreadable($root);
        $note = ProjectFilesNote::of($project, $root, $unreadable, $playbooks !== [] || $tree !== []);

        return new self($root, $playbooks, $tree, $unreadable, $note);
    }

    /**
     * The listing with every name, path and the note as valid UTF-8, for an
     * answer in JSON: each byte sequence that is no UTF-8 becomes '?'
     * (mb_scrub()), as the reader names a requested path. The root stays as
     * it is: it is never answered.
     */
    public function scrubbed(): self
    {
        return new self(
            $this->root,
            array_map(self::text(...), $this->playbooks),
            self::scrubbedTree($this->tree),
            array_map(self::text(...), $this->unreadable),
            $this->note === null ? null : self::text($this->note),
        );
    }

    /**
     * @param array<int, array{name: string, rel: string, type: string, children: array<int, mixed>}> $nodes
     * @return array<int, array{name: string, rel: string, type: string, children: array<int, mixed>}>
     */
    private static function scrubbedTree(array $nodes): array
    {
        $scrubbed = [];
        foreach ($nodes as $node) {
            /** @var array<int, array{name: string, rel: string, type: string, children: array<int, mixed>}> $children */
            $children = $node['children'];
            $scrubbed[] = [
                'name' => self::text($node['name']),
                'rel' => self::text($node['rel']),
                'type' => $node['type'],
                'children' => self::scrubbedTree($children),
            ];
        }

        return $scrubbed;
    }

    private static function text(string $text): string
    {
        return mb_scrub($text, 'UTF-8');
    }
}
