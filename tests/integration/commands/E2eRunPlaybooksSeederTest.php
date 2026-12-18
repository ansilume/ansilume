<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\E2eRunPlaybooksSeeder;
use app\commands\E2eTeardownHelper;
use app\components\ProjectCheckout;
use app\helpers\FileHelper;
use app\models\Inventory;
use app\models\Project;
use app\models\TeamProject;
use app\tests\integration\DbTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The fixtures of the E2E specs whose jobs a runner really runs
 * (E2eRunPlaybooksSeeder; the names in tests/e2e/lib/run-helpers.ts): the
 * specs create job templates on e2e-run-project and e2e-run-inventory and
 * wait for a runner to finish their jobs, so the project's directory must be
 * one the claim accepts and its playbooks must be what the specs expect.
 * The directory of these tests is a temporary one, never the runtime
 * directory, which the dev stack's runners read; the rollback removes the
 * rows.
 */
class E2eRunPlaybooksSeederTest extends DbTestCase
{
    private int $adminId;

    private string $dir;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = (int)$this->createUser('admin')->id;
        $this->dir = sys_get_temp_dir() . '/e2e-run-playbooks-test-' . bin2hex(random_bytes(4));
        $this->log = [];
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * The project is manual, synced, in no team and has the directory as
     * its own; the inventory is static with the one local host and no
     * approval rule. A second seed restores what a spec changed, without a
     * second row.
     */
    public function testSeedRecordsRestoresTheProjectAndTheInventoryByName(): void
    {
        $this->seeder()->seedRecords($this->adminId);
        $project = $this->project();
        $inventory = $this->inventory();
        $project->local_path = '/elsewhere';
        $project->status = Project::STATUS_ERROR;
        $project->save(false);
        $inventory->content = "all:\n  hosts: {}\n";
        $inventory->approval_rule_id = $this->createApprovalRule($this->adminId)->id;
        $inventory->save(false);

        $this->seeder()->seedRecords($this->adminId);

        $this->assertSame(1, (int)Project::find()->where(['name' => E2eRunPlaybooksSeeder::PROJECT])->count());
        $this->assertSame(1, (int)Inventory::find()->where(['name' => E2eRunPlaybooksSeeder::INVENTORY])->count());
        $project = $this->project();
        $this->assertSame(Project::SCM_TYPE_MANUAL, $project->scm_type);
        $this->assertSame($this->dir, $project->local_path);
        $this->assertSame(Project::STATUS_SYNCED, $project->status);
        $this->assertFalse(TeamProject::find()->where(['project_id' => $project->id])->exists(), 'every role sees it');
        $inventory = $this->inventory();
        $this->assertSame(Inventory::TYPE_STATIC, $inventory->inventory_type);
        $this->assertSame(E2eRunPlaybooksSeeder::INVENTORY_CONTENT, $inventory->content);
        $this->assertNull($inventory->approval_rule_id, 'no launch waits for an approval');
        $this->assertSame(
            ['all' => ['hosts' => [E2eRunPlaybooksSeeder::HOST => ['ansible_connection' => 'local']]]],
            Yaml::parse((string)$inventory->content)
        );
        $this->assertSame(
            sprintf(
                E2eRunPlaybooksSeeder::RECORDS_RESTORED,
                E2eRunPlaybooksSeeder::PROJECT,
                $project->id,
                E2eRunPlaybooksSeeder::INVENTORY,
                $inventory->id
            ),
            $this->log[1]
        );
        $this->assertDirectoryDoesNotExist($this->dir, 'seedRecords() writes nothing to disk');
    }

    /**
     * The default directory is in the runtime directory, which the app, the
     * queue-worker and the dev runners see at the same path, and is neither
     * a checkout nor the workspace: the claim and the readers accept it.
     */
    public function testTheDefaultDirectoryIsOneTheClaimAccepts(): void
    {
        (new E2eRunPlaybooksSeeder(function (string $msg): void {
            $this->log[] = $msg;
        }))->seedRecords($this->adminId);
        $project = $this->project();
        $runtime = (string)\Yii::getAlias('@runtime');

        $this->assertSame($runtime . '/e2e-run-project', $project->local_path);
        $checkout = \Yii::$app->get('projectCheckout');
        $this->assertInstanceOf(ProjectCheckout::class, $checkout);
        $this->assertNull($checkout->refusalOf($project));
        $this->assertSame($project->local_path, $checkout->jobDirectory($project));
    }

    /**
     * Every playbook is written as PLAYBOOKS has it, also over one a spec
     * changed, readable by the queue-worker and the runners, and plays on
     * every host of the inventory without gathering facts.
     */
    public function testWriteFilesWritesEveryPlaybookAnew(): void
    {
        $this->seeder()->writeFiles();
        file_put_contents($this->dir . '/site.yml', "changed\n");

        $this->seeder()->writeFiles();

        $this->assertSame(['all-hosts.yml', 'fail.yml', 'site.yml', 'slow.yml'], $this->filesOf($this->dir));
        foreach (E2eRunPlaybooksSeeder::PLAYBOOKS as $name => $content) {
            $file = $this->dir . '/' . $name;
            $this->assertSame($content, file_get_contents($file), $name);
            $this->assertSame(0o644, fileperms($file) & 0o777, $name);
            $play = $this->onlyPlay($content);
            $this->assertSame('all', $play['hosts'], $name);
            $this->assertFalse($play['gather_facts'], $name);
        }
        $this->assertSame(sprintf(E2eRunPlaybooksSeeder::FILES_WRITTEN, $this->dir), $this->log[1]);
    }

    /**
     * What the specs rely on: site.yml says SITE_MESSAGE, fail.yml fails
     * with FAIL_MESSAGE, slow.yml pauses SLOW_SECONDS, all-hosts.yml names
     * each host.
     */
    public function testThePlaybooksDoWhatTheSpecsExpect(): void
    {
        $tasks = [];
        foreach (E2eRunPlaybooksSeeder::PLAYBOOKS as $name => $content) {
            $playTasks = $this->onlyPlay($content)['tasks'];
            $this->assertIsArray($playTasks);
            $this->assertCount(1, $playTasks, $name);
            $this->assertIsArray($playTasks[0]);
            $tasks[$name] = $playTasks[0];
        }

        $this->assertSame(['msg' => E2eRunPlaybooksSeeder::SITE_MESSAGE], $tasks['site.yml']['ansible.builtin.debug']);
        $this->assertSame(['msg' => E2eRunPlaybooksSeeder::FAIL_MESSAGE], $tasks['fail.yml']['ansible.builtin.fail']);
        $pause = $tasks['slow.yml']['ansible.builtin.pause'];
        $this->assertSame(['seconds' => E2eRunPlaybooksSeeder::SLOW_SECONDS], $pause);
        $this->assertSame(['msg' => '{{ inventory_hostname }}'], $tasks['all-hosts.yml']['ansible.builtin.debug']);
    }

    /**
     * teardown() removes the directory and says so; a second one finds
     * nothing and says nothing. The e2e- prefix teardown removes the rows.
     */
    public function testTeardownRemovesTheDirectoryAndThePrefixTeardownTheRows(): void
    {
        $this->seeder()->seedRecords($this->adminId);
        $this->seeder()->writeFiles();
        $this->log = [];

        $this->seeder()->teardown();
        $this->seeder()->teardown();

        $this->assertDirectoryDoesNotExist($this->dir);
        $this->assertSame([sprintf(E2eRunPlaybooksSeeder::DIRECTORY_REMOVED, $this->dir)], $this->log);

        (new E2eTeardownHelper('e2e-', static function (string $msg): void {
        }))->teardownDatabase();
        $this->assertNull(Project::findOne(['name' => E2eRunPlaybooksSeeder::PROJECT]));
        $this->assertNull(Inventory::findOne(['name' => E2eRunPlaybooksSeeder::INVENTORY]));
    }

    /**
     * tests/e2e/lib/run-helpers.ts names the fixtures, the playbooks and
     * what they print as the seeder does: a value changed on one side only
     * fails here, not in a browser.
     */
    public function testTheSpecHelpersMirrorTheSeeder(): void
    {
        $file = dirname(__DIR__, 3) . '/tests/e2e/lib/run-helpers.ts';
        $source = file_get_contents($file);
        $this->assertIsString($source, "{$file} cannot be read.");
        preg_match_all("/^export const ([A-Z_]+) = '([^'\\\\]*)';$/m", $source, $strings, PREG_SET_ORDER);
        preg_match_all('/^export const ([A-Z_]+) = (\d+);$/m', $source, $numbers, PREG_SET_ORDER);
        $actual = [];
        foreach (array_merge($strings, $numbers) as $match) {
            $actual[$match[1]] = $match[2];
        }

        $expected = [
            'RUN_PROJECT' => E2eRunPlaybooksSeeder::PROJECT,
            'RUN_INVENTORY' => E2eRunPlaybooksSeeder::INVENTORY,
            'RUN_HOST' => E2eRunPlaybooksSeeder::HOST,
            'SITE_MESSAGE' => E2eRunPlaybooksSeeder::SITE_MESSAGE,
            'FAIL_MESSAGE' => E2eRunPlaybooksSeeder::FAIL_MESSAGE,
            'SLOW_SECONDS' => (string)E2eRunPlaybooksSeeder::SLOW_SECONDS,
        ];
        foreach ($expected as $constant => $value) {
            $this->assertSame($value, $actual[$constant] ?? null, $constant);
        }
        $playbooks = array_values(array_filter(
            $actual,
            static fn (string $constant): bool => str_starts_with($constant, 'PLAYBOOK_'),
            ARRAY_FILTER_USE_KEY
        ));
        sort($playbooks);
        $this->assertSame(['all-hosts.yml', 'fail.yml', 'site.yml', 'slow.yml'], $playbooks);
        $this->assertSame($playbooks, $this->sortedKeys(E2eRunPlaybooksSeeder::PLAYBOOKS));
    }

    /**
     * @param array<string, string> $map
     * @return list<string>
     */
    private function sortedKeys(array $map): array
    {
        $keys = array_keys($map);
        sort($keys);

        return $keys;
    }

    /**
     * The one play of the playbook $content.
     *
     * @return array<mixed>
     */
    private function onlyPlay(string $content): array
    {
        $plays = Yaml::parse($content);
        $this->assertIsArray($plays);
        $this->assertCount(1, $plays);
        $this->assertIsArray($plays[0]);

        return $plays[0];
    }

    private function seeder(): E2eRunPlaybooksSeeder
    {
        return new E2eRunPlaybooksSeeder(function (string $msg): void {
            $this->log[] = $msg;
        }, $this->dir);
    }

    private function project(): Project
    {
        $project = Project::findOne(['name' => E2eRunPlaybooksSeeder::PROJECT]);
        $this->assertInstanceOf(Project::class, $project);

        return $project;
    }

    private function inventory(): Inventory
    {
        $inventory = Inventory::findOne(['name' => E2eRunPlaybooksSeeder::INVENTORY]);
        $this->assertInstanceOf(Inventory::class, $inventory);

        return $inventory;
    }

    /**
     * @return list<string> the names of the files in $dir, sorted
     */
    private function filesOf(string $dir): array
    {
        $names = [];
        foreach (new \FilesystemIterator($dir) as $file) {
            $this->assertInstanceOf(\SplFileInfo::class, $file);
            $names[] = $file->getFilename();
        }
        sort($names);

        return $names;
    }
}
