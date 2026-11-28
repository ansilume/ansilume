<?php

declare(strict_types=1);

namespace app\tests\integration\docs;

use app\models\Project;
use app\tests\integration\DbTestCase;
use app\tests\unit\docs\ProjectFilesUpdateDocsContractTest;
use app\tests\unit\docs\ReadsOperatorDocs;

/**
 * The read-only query that docs/updating.md gives under **Manual projects
 * whose directory is refused** (the update from 2.15.3) runs on the schema
 * of this release, in the test's transaction, and lists what its text says:
 * every manual project by ID, with its directory as stored and the user who
 * created it, so that an admin can open the page of each; not git projects.
 * Up to 2.15.3 operators set the directory of a manual project, which could
 * lie inside the checkout of another team's project; nothing told an admin
 * which projects to check after the update.
 */
class ManualProjectDirectoriesQueryDocsContractTest extends DbTestCase
{
    use ReadsOperatorDocs;

    /** The comment the query starts with. */
    private const COMMENT = '-- Manual projects with their directories';

    /** The columns the query returns, in its order. */
    private const COLUMNS = ['id', 'name', 'local_path', 'created_by', 'creator'];

    public function testTheQueryListsEveryManualProjectWithItsDirectoryAndCreator(): void
    {
        $operator = $this->createUser('docs-manual-operator');
        $other = $this->createProject((int)$operator->id);
        $other->scm_type = Project::SCM_TYPE_GIT;
        $other->scm_url = 'https://git.example.com/team-a/site.git';
        $other->save(false);

        $inside = $this->manualProject((int)$operator->id, '/var/www/runtime/projects/' . $other->id);
        $above = $this->manualProject((int)$operator->id, '@runtime');
        $own = $this->manualProject((int)$operator->id, '/opt/playbooks/web');

        $rows = $this->rowsWhere([(int)$other->id, (int)$inside->id, (int)$above->id, (int)$own->id]);

        $this->assertSame(self::COLUMNS, array_keys($rows[0] ?? []), 'The columns, in the query\'s order.');
        $this->assertSame(
            [
                [(int)$inside->id, (string)$inside->name, '/var/www/runtime/projects/' . $other->id, (int)$operator->id, (string)$operator->username],
                [(int)$above->id, (string)$above->name, '@runtime', (int)$operator->id, (string)$operator->username],
                [(int)$own->id, (string)$own->name, '/opt/playbooks/web', (int)$operator->id, (string)$operator->username],
            ],
            array_map(
                static fn (array $row): array => [(int)$row['id'], $row['name'], $row['local_path'], (int)$row['created_by'], $row['creator']],
                $rows
            ),
            'Every manual project by ID, with its directory as stored and its creator; the git project is not listed.'
        );
    }

    /**
     * A manual project of $createdBy whose stored directory is $directory,
     * saved as a project of an older release was, without the rule.
     */
    private function manualProject(int $createdBy, string $directory): Project
    {
        $project = $this->createProject($createdBy);
        $project->local_path = $directory;
        $project->save(false);

        return $project;
    }

    /**
     * The rows of the section's query whose id is one of $ids, in the
     * query's order.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function rowsWhere(array $ids): array
    {
        preg_match_all('/^```sql\R(.*?)^```/ms', $this->section('docs/updating.md', ProjectFilesUpdateDocsContractTest::UPDATE_SECTION), $blocks);
        $queries = array_values(array_filter($blocks[1], static fn (string $sql): bool => str_starts_with($sql, self::COMMENT . "\n")));
        $this->assertCount(1, $queries, 'The section has one query that starts with ' . self::COMMENT . '.');
        $this->assertSame(
            1,
            preg_match('/^SELECT\b/', trim((string)preg_replace('/^\s*--.*$/m', '', $queries[0]))),
            'The query is a SELECT.'
        );
        /** @var list<array<string, mixed>> $rows */
        $rows = \Yii::$app->db->createCommand(rtrim(trim($queries[0]), ';'))->queryAll();

        return array_values(array_filter($rows, static fn (array $row): bool => in_array((int)$row['id'], $ids, true)));
    }
}
