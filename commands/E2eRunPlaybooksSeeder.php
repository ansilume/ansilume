<?php

declare(strict_types=1);

namespace app\commands;

use app\helpers\FileHelper;
use app\models\Inventory;
use app\models\Project;

/**
 * The fixtures of the E2E specs whose jobs a runner really runs
 * (tests/e2e/lib/run-helpers.ts): the manual project PROJECT, whose
 * directory holds the playbooks of PLAYBOOKS, and the static inventory
 * INVENTORY with the one host localhost, which the runners reach without SSH
 * (ansible_connection: local). Neither has a team, so every role sees them;
 * neither has an approval rule. The specs create their job templates on
 * them, in the runner group default, which runner-1 and runner-2 of the dev
 * stack serve.
 *
 * The playbooks stay out of e2e-project, whose lint result other specs
 * check. The directory lives in the runtime directory (DIRECTORY): the lint
 * runs that a template save queues run in the queue-worker, which does not
 * see the temp directory of the app container, while in a git checkout the
 * app, the queue-worker and the runners of the dev stack bind-mount the
 * repository at /var/www, so a runner finds a manual project's directory at
 * the same path. It is no checkout (runtime/projects/<ID>) and not the
 * workspace (ProjectCheckout). Its files get the owner of the runtime
 * directory when the seeder runs as root (E2eFixtureHelper::runtimeOwner()),
 * so the queue-worker's user may write ansible-lint's cache there and the
 * user of the checkout can remove it.
 *
 * Two steps, as E2eProjectFilesSeeder: seedRecords() restores the project
 * and the inventory by name early in the seed, so that they are older than
 * e2e-project and e2e-inventory, which specs look for on the first page of
 * their lists, newest first; it writes nothing to disk. writeFiles(), at the
 * end of the seed, writes the directory and every playbook anew. teardown()
 * removes the directory; the e2e- prefix teardown removes the rows.
 */
class E2eRunPlaybooksSeeder
{
    public const PROJECT = 'e2e-run-project';
    public const INVENTORY = 'e2e-run-inventory';

    /** Where the project's directory goes by default: seen by the app, the queue-worker and the dev runners. */
    public const DIRECTORY = '@runtime/e2e-run-project';

    /** The one host of INVENTORY, which a runner runs on itself. */
    public const HOST = 'localhost';

    public const INVENTORY_CONTENT = "all:\n  hosts:\n    localhost:\n      ansible_connection: local\n";

    /** The message of the debug task of site.yml, which the job log shows. */
    public const SITE_MESSAGE = 'e2e-run site ok';

    /** The message of the task of fail.yml that fails. */
    public const FAIL_MESSAGE = 'e2e-run failed on purpose';

    /** How long slow.yml pauses, in seconds: long enough to cancel its job while it runs. */
    public const SLOW_SECONDS = 60;

    /**
     * The playbooks by file name:
     *
     * - site.yml: one debug task on every host, which succeeds;
     * - fail.yml: ansible.builtin.fail on every host, so the job fails;
     * - slow.yml: a pause of SLOW_SECONDS, so a spec can cancel the running job;
     * - all-hosts.yml: a debug of inventory_hostname on every host, for
     *   inventories of a spec's own whose hosts the host summary lists.
     *
     * @var array<string, string>
     */
    public const PLAYBOOKS = [
        'site.yml' => "---\n- name: E2E run site\n  hosts: all\n  gather_facts: false\n  tasks:\n"
            . "    - name: Say ok\n      ansible.builtin.debug:\n        msg: \"" . self::SITE_MESSAGE . "\"\n",
        'fail.yml' => "---\n- name: E2E run fail\n  hosts: all\n  gather_facts: false\n  tasks:\n"
            . "    - name: Fail on purpose\n      ansible.builtin.fail:\n        msg: \"" . self::FAIL_MESSAGE . "\"\n",
        'slow.yml' => "---\n- name: E2E run slow\n  hosts: all\n  gather_facts: false\n  tasks:\n"
            . "    - name: Wait\n      ansible.builtin.pause:\n        seconds: " . self::SLOW_SECONDS . "\n",
        'all-hosts.yml' => "---\n- name: E2E run all hosts\n  hosts: all\n  gather_facts: false\n  tasks:\n"
            . "    - name: Name the host\n      ansible.builtin.debug:\n        msg: \"{{ inventory_hostname }}\"\n",
    ];

    public const RECORDS_RESTORED = "  Restored run fixtures: project %s (ID %d), inventory %s (ID %d).\n";
    public const FILES_WRITTEN = "  Wrote the run playbooks to %s.\n";
    public const DIRECTORY_REMOVED = "  Deleted run project directory %s.\n";

    /** @var callable(string): void */
    private $logger;

    /** Where the project's directory goes. */
    private string $dir;

    /**
     * @param callable(string): void $logger
     * @param string|null $dir where the project's directory goes, by default DIRECTORY
     */
    public function __construct(callable $logger, ?string $dir = null)
    {
        $this->logger = $logger;
        $this->dir = $dir ?? (string)\Yii::getAlias(self::DIRECTORY);
    }

    /**
     * Restores PROJECT, with the directory as its own, and INVENTORY by
     * name; touches the database only.
     */
    public function seedRecords(int $userId): void
    {
        $project = E2eFixtureHelper::project(self::PROJECT, $userId);
        $project->description = 'E2E project whose playbooks the runners run';
        $project->local_path = $this->dir;
        $project->status = Project::STATUS_SYNCED;
        $project->save(false);

        $inventory = E2eFixtureHelper::inventory(
            self::INVENTORY,
            Inventory::TYPE_STATIC,
            null,
            $userId,
            self::INVENTORY_CONTENT
        );
        $inventory->description = 'E2E inventory: localhost, run by the runner itself';
        $inventory->approval_rule_id = null;
        $inventory->save(false);

        ($this->logger)(sprintf(self::RECORDS_RESTORED, self::PROJECT, $project->id, self::INVENTORY, $inventory->id));
    }

    /**
     * Writes the directory and every playbook of PLAYBOOKS anew, with the
     * owner of the runtime directory when the seeder runs as root.
     */
    public function writeFiles(): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0o755, true);
        }
        $files = [$this->dir];
        foreach (self::PLAYBOOKS as $name => $content) {
            $file = $this->dir . '/' . $name;
            file_put_contents($file, $content);
            chmod($file, 0o644);
            $files[] = $file;
        }
        $owner = E2eFixtureHelper::runtimeOwner();
        if ($owner !== null) {
            foreach ($files as $file) {
                chown($file, $owner['uid']);
                chgrp($file, $owner['gid']);
            }
        }

        ($this->logger)(sprintf(self::FILES_WRITTEN, $this->dir));
    }

    /**
     * Removes the project's directory, and says so; nothing when it is gone
     * already.
     */
    public function teardown(): void
    {
        if (is_dir($this->dir)) {
            FileHelper::removeDirectory($this->dir);
            ($this->logger)(sprintf(self::DIRECTORY_REMOVED, $this->dir));
        }
    }
}
