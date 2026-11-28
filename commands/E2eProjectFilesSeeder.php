<?php

declare(strict_types=1);

namespace app\commands;

use app\components\vault\GitHeadReader;
use app\helpers\FileHelper;
use app\models\Job;
use app\models\JobTask;
use app\models\JobTemplate;
use app\models\Project;
use app\models\Team;
use app\models\TeamMember;
use app\models\TeamProject;
use app\models\User;
use app\services\ProjectService;

/**
 * Fixtures of the project file reader, a job's commit and the rule for the
 * directories of manual projects (projects/file-reader.spec.ts,
 * projects/rbac.spec.ts, jobs/rbac.spec.ts,
 * team-scoping/resource-isolation.spec.ts):
 *
 * - PROJECT: a synced git project without a team, so every role sees it,
 *   whose checkout on the server (ProjectService::localPath(),
 *   runtime/projects/<id>) holds files() and the two symlinks LINK_OUT (to
 *   /etc/passwd) and LINK_IN (to site.yml); its .git directory's HEAD names
 *   BRANCH at COMMIT. Its repository URL leads where nothing listens, so a
 *   sync of it fails at once. TEMPLATE runs its site.yml, and the one job of
 *   TEMPLATE ran COMMIT (job.scm_revision), the commit of the server's copy.
 * - TEAM_PROJECT: a git project of TEAM (e2e-team-alpha, of
 *   E2eTeamScopingSeeder), whose checkout holds site.yml.
 * - REFUSED_PROJECT: a manual project stored with the checkout of PROJECT as
 *   its directory, as an operator could save one before the rule
 *   (ProjectCheckout::OTHER_CHECKOUT): its page lists nothing.
 * - OUTSIDER: an operator in no team, who may read project files, but not
 *   those of TEAM_PROJECT.
 *
 * Two steps. seedProjects() restores the three projects by name, early in
 * the seed: the project list shows the newest first, and the specs look for
 * e2e-project and the team scoping projects on its first page, so these
 * must be older. It writes nothing to disk. seed(), after
 * E2eTeamScopingSeeder, writes both checkouts anew, gives TEAM_PROJECT to
 * TEAM, restores TEMPLATE and OUTSIDER and replaces the job. The checkout
 * files get the owner of the runtime directory when the seeder runs as root,
 * so the user of a dev checkout can still remove them.
 *
 * teardown() removes the checkouts, before the database part of the
 * teardown deletes the projects whose IDs name them, and only those at
 * COMMIT: a symlink, or a checkout at another commit, is no fixture of this
 * seeder (fixtureRefusal()), which teardown() keeps and a seed refuses to
 * write over.
 */
class E2eProjectFilesSeeder
{
    public const PROJECT = 'e2e-files-project';
    public const TEAM_PROJECT = 'e2e-files-team-project';
    public const REFUSED_PROJECT = 'e2e-files-refused-project';
    public const TEMPLATE = 'e2e-files-template';
    public const TEAM = 'e2e-team-alpha';
    public const OUTSIDER = 'e2e-files-outsider';

    /** OUTSIDER's password: a test fixture, not a secret (tests/e2e/lib/session.ts). */
    public const OUTSIDER_PASSWORD = 'E2eFilesOutsiderPass1!';

    /** The commit both checkouts are at, and the one the job ran. */
    public const COMMIT = '0e2ef11e5c0ffee0d15ea5e0f00dfacade000001';

    public const BRANCH = 'main';

    /** Where the projects' repository would be: nothing listens there. */
    public const SCM_URL = 'https://127.0.0.1:1/e2e/files.git';

    /** What marks the job of TEMPLATE. */
    public const JOB_COMMAND = 'e2e-files-job';

    /** A plaintext value of group_vars/all.yml, shown as it is: plaintext secrets belong in Ansible Vault. */
    public const PLAIN_MARKER = 'E2E-FILES-PLAIN-MARKER';

    /** The content of vault_pass.txt and .hidden.yml, which the reader never shows. */
    public const PASSWORD_MARKER = 'E2E-FILES-VAULT-PASSWORD-MARKER';
    public const HIDDEN_MARKER = 'E2E-FILES-HIDDEN-MARKER';

    /** Markup that sets window.__xss should it ever run. */
    public const MARKUP = '<img src=x onerror=window.__xss=1>';

    /** A playbook whose name and content hold MARKUP, which stays text in the tree and on the reader page. */
    public const MARKUP_NAME = self::MARKUP . '.yml';

    /** The size of big.txt, above ProjectFile::MAX_BYTES. */
    public const BIG_BYTES = 600000;

    /** The size of minified.json, one line, above ProjectFileDisplay::HIGHLIGHT_MAX_BYTES. */
    public const MINIFIED_BYTES = 300000;

    public const LINK_OUT = 'link-out';
    public const LINK_IN = 'link-in';

    /** Ansible Vault's header; the rest of an envelope is hex. */
    private const VAULT_HEADER = '$ANSIBLE_VAULT;1.1;AES256';

    /** big.txt repeats this line. */
    private const BIG_LINE = "E2E-FILES big text line\n";

    /** A 1x1 PNG: binary, it has NUL bytes in its first bytes. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** What seedProjects() prints; sprintf(): the three projects' IDs. */
    public const PROJECTS_RESTORED = "  Restored project file projects: " . self::PROJECT . " (ID %d), " . self::TEAM_PROJECT
        . " (ID %d), " . self::REFUSED_PROJECT . " (ID %d).\n";

    /** What seed() prints; sprintf(): the checkout of PROJECT, the job's ID. */
    public const RESTORED = "  Restored project file fixtures: checkout %s, job #%d at " . self::COMMIT . ", user " . self::OUTSIDER . ".\n";

    /** What seed() prints when seedProjects() did not run or the team is missing; sprintf(): what is missing. */
    public const SKIPPED = "  Project file fixtures skipped, missing: %s.\n";

    /** What teardown() prints for a checkout it removed; sprintf(): its path. */
    public const DELETED = "  Deleted project file checkout %s.\n";

    /** Why teardown() keeps a checkout, and a seed refuses to write over it; sprintf(): its path. */
    public const NOT_A_FIXTURE = 'Kept %s: a symlink, or a checkout that is not at ' . self::COMMIT . ', is no fixture of the project file reader.';

    /** @var callable(string): void */
    private $logger;

    /** @param callable(string): void $logger */
    public function __construct(callable $logger)
    {
        $this->logger = $logger;
    }

    /**
     * The three projects, without anything on disk: early in the seed, so
     * that they are older than e2e-project.
     */
    public function seedProjects(int $userId): void
    {
        $project = $this->gitProject(self::PROJECT, $userId);
        $teamProject = $this->gitProject(self::TEAM_PROJECT, $userId);
        $refused = $this->refusedProject($this->projectService()->localPath($project), $userId);

        ($this->logger)(sprintf(self::PROJECTS_RESTORED, $project->id, $teamProject->id, $refused->id));
    }

    /**
     * The checkouts, the team of TEAM_PROJECT, TEMPLATE, its job and
     * OUTSIDER: after seedProjects() and E2eTeamScopingSeeder.
     */
    public function seed(int $userId, int $inventoryId, int $runnerGroupId): void
    {
        $found = $this->found();
        if ($found === null) {
            return;
        }
        [$project, $teamProject, $team] = $found;
        $this->ensureWorkspace();
        $checkout = $this->writeCheckout($project, self::files());
        $this->writeLinks($checkout);
        $this->adopt($checkout);
        $this->adopt($this->writeCheckout($teamProject, ['site.yml' => self::files()['site.yml']]));
        $this->giveTeam($teamProject, $team);
        $template = E2eFixtureHelper::template(self::TEMPLATE, [(int)$project->id, $inventoryId, $runnerGroupId], $userId, null, []);
        $job = $this->job($template, $userId);
        $this->outsider();

        ($this->logger)(sprintf(self::RESTORED, $checkout, $job->id));
    }

    /**
     * Removes the checkouts of PROJECT and TEAM_PROJECT, without following
     * a symlink; the e2e- prefix teardown removes the rows. Call it before
     * that: the checkouts are named by the projects' IDs. It keeps every
     * checkout that is no fixture (fixtureRefusal()) and removes the others.
     *
     * @throws \RuntimeException once, after the loop, naming each checkout it kept (NOT_A_FIXTURE)
     */
    public function teardown(): void
    {
        $refusals = [];
        foreach ([self::PROJECT, self::TEAM_PROJECT] as $name) {
            $project = Project::findOne(['name' => $name]);
            if ($project === null) {
                continue;
            }
            $checkout = $this->projectService()->localPath($project);
            $refusal = self::fixtureRefusal($checkout);
            if ($refusal !== null) {
                $refusals[] = $refusal;
            } elseif (is_dir($checkout)) {
                FileHelper::removeDirectory($checkout);
                ($this->logger)(sprintf(self::DELETED, $checkout));
            }
        }
        if ($refusals !== []) {
            throw new \RuntimeException(implode(' ', $refusals));
        }
    }

    /**
     * Why the entry at $checkout is no fixture of this seeder, which it
     * neither removes nor writes over: NOT_A_FIXTURE for a symlink, or a
     * directory whose .git does not name COMMIT, such as the real checkout
     * of a project of another database with the same ID; null for nothing
     * there, or a checkout this seeder wrote.
     */
    private static function fixtureRefusal(string $checkout): ?string
    {
        if (!is_link($checkout) && !file_exists($checkout)) {
            return null;
        }
        if (is_link($checkout) || !is_dir($checkout) || GitHeadReader::sha($checkout) !== self::COMMIT) {
            return sprintf(self::NOT_A_FIXTURE, $checkout);
        }

        return null;
    }

    /**
     * The files of PROJECT's checkout by their path in it, .git/HEAD and its
     * ref included.
     *
     * @return array<string, string>
     */
    public static function files(): array
    {
        return [
            '.git/HEAD' => 'ref: refs/heads/' . self::BRANCH . "\n",
            '.git/refs/heads/' . self::BRANCH => self::COMMIT . "\n",
            'site.yml' => "---\n- name: E2E files site\n  hosts: all\n  gather_facts: false\n  roles:\n    - web\n",
            'roles/web/tasks/main.yml' => "---\n- name: Render the app config\n  ansible.builtin.template:\n"
                . "    src: app.conf.j2\n    dest: /etc/app.conf\n    mode: \"0644\"\n",
            // The tab after "listen =" is read back in the browser: highlighting keeps it (project-file-view.js).
            'templates/app.conf.j2' => "# {{ ansible_managed }}\nlisten =\t{{ app_port | default(8080) }}\n"
                . "{% for host in groups['all'] %}\nupstream = {{ host }}\n{% endfor %}\n",
            'group_vars/all.yml' => "---\napp_port: 8080\ne2e_plain_value: " . self::PLAIN_MARKER . "\ndb_password: !vault |\n"
                . self::indented(self::envelope('inline'), '  ') . "app_user: deploy\n",
            'secrets.yml' => self::envelope('file'),
            'ansible.cfg' => "[defaults]\nvault_password_file = vault_pass.txt\n",
            'vault_pass.txt' => self::PASSWORD_MARKER . "\n",
            '.hidden.yml' => 'hidden: ' . self::HIDDEN_MARKER . "\n",
            'logo.png' => (string)base64_decode(self::PNG, true),
            'big.txt' => str_repeat(self::BIG_LINE, intdiv(self::BIG_BYTES, strlen(self::BIG_LINE))),
            'minified.json' => self::minified(),
            self::MARKUP_NAME => "---\n- name: \"" . self::MARKUP . "\"\n  hosts: all\n  tasks: []\n",
        ];
    }

    /**
     * PROJECT, TEAM_PROJECT and TEAM; null, and SKIPPED said, when one of
     * them does not exist.
     *
     * @return array{0: Project, 1: Project, 2: Team}|null
     */
    private function found(): ?array
    {
        $project = Project::findOne(['name' => self::PROJECT]);
        $teamProject = Project::findOne(['name' => self::TEAM_PROJECT]);
        $team = Team::findOne(['name' => self::TEAM]);
        if ($project instanceof Project && $teamProject instanceof Project && $team instanceof Team) {
            return [0 => $project, 1 => $teamProject, 2 => $team];
        }
        $rows = [self::PROJECT => $project, self::TEAM_PROJECT => $teamProject, self::TEAM => $team];
        ($this->logger)(sprintf(self::SKIPPED, implode(', ', array_keys(array_filter($rows, static fn (?object $row): bool => $row === null)))));

        return null;
    }

    /**
     * Creates the directory of the checkouts when it is missing, with the
     * owner of the runtime directory, so that the syncs of other projects,
     * as www-data, can still clone into it.
     */
    private function ensureWorkspace(): void
    {
        $workspace = $this->projectService()->workspace();
        if (is_dir($workspace)) {
            return;
        }
        mkdir($workspace, 0o755, true);
        $owner = $this->runtimeOwner();
        if ($owner !== null) {
            chown($workspace, $owner['uid']);
            chgrp($workspace, $owner['gid']);
        }
    }

    /**
     * A git project named $name without a team, synced, its directory its
     * checkout, as its sync would set it.
     */
    private function gitProject(string $name, int $userId): Project
    {
        $project = E2eFixtureHelper::project($name, $userId);
        $project->description = 'E2E fixture of the project file reader';
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = self::SCM_URL;
        $project->scm_branch = self::BRANCH;
        $project->scm_credential_id = null;
        $project->status = Project::STATUS_SYNCED;
        $project->last_synced_at = time();
        $project->last_sync_error = null;
        $project->local_path = $this->projectService()->localPath($project);
        $project->save(false);
        TeamProject::deleteAll(['project_id' => $project->id]);

        return $project;
    }

    /**
     * Writes $files into the project's checkout anew, after removing what
     * was there, a checkout this seeder wrote; the checkout's path.
     *
     * @param array<string, string> $files content by path in the checkout
     * @throws \RuntimeException NOT_A_FIXTURE for an entry there that is no fixture (fixtureRefusal()), which it keeps
     */
    private function writeCheckout(Project $project, array $files): string
    {
        $checkout = $this->projectService()->localPath($project);
        $refusal = self::fixtureRefusal($checkout);
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }
        FileHelper::removeDirectory($checkout);
        $files += array_intersect_key(self::files(), ['.git/HEAD' => true, '.git/refs/heads/' . self::BRANCH => true]);
        foreach ($files as $relative => $content) {
            $path = $checkout . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o755, true);
            }
            file_put_contents($path, $content);
            // php-fpm runs as www-data and the seeder as root.
            chmod($path, 0o644);
        }

        return $checkout;
    }

    private function writeLinks(string $checkout): void
    {
        symlink('/etc/passwd', $checkout . '/' . self::LINK_OUT);
        symlink('site.yml', $checkout . '/' . self::LINK_IN);
    }

    /**
     * Gives $checkout and everything in it the owner of the runtime
     * directory when the seeder runs as root (runtimeOwner());
     * a symlink itself, never what it points at.
     */
    private function adopt(string $checkout): void
    {
        $owner = $this->runtimeOwner();
        if ($owner === null) {
            return;
        }
        chown($checkout, $owner['uid']);
        chgrp($checkout, $owner['gid']);
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($checkout, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        /** @var \SplFileInfo $entry */
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink()) {
                lchown($path, $owner['uid']);
                lchgrp($path, $owner['gid']);
                continue;
            }
            chown($path, $owner['uid']);
            chgrp($path, $owner['gid']);
        }
    }

    private function giveTeam(Project $project, Team $team): void
    {
        $access = new TeamProject();
        $access->team_id = (int)$team->id;
        $access->project_id = (int)$project->id;
        $access->role = TeamProject::ROLE_OPERATOR;
        $access->created_at = time();
        $access->save(false);
    }

    /**
     * A manual project whose stored directory is $checkout, the checkout of
     * another project: saved without validation, as before the rule.
     */
    private function refusedProject(string $checkout, int $userId): Project
    {
        $project = E2eFixtureHelper::project(self::REFUSED_PROJECT, $userId);
        $project->description = 'E2E manual project stored with the checkout of another project as its directory';
        $project->local_path = $checkout;
        $project->status = Project::STATUS_SYNCED;
        $project->save(false);
        TeamProject::deleteAll(['project_id' => $project->id]);

        return $project;
    }

    /**
     * The one job of $template: it ran COMMIT two days ago, launched with
     * the template's project and playbook, as its launch records them.
     */
    private function job(JobTemplate $template, int $userId): Job
    {
        $ids = array_map('intval', Job::find()->select('id')->where(['job_template_id' => (int)$template->id])->column());
        JobTask::deleteAll(['job_id' => $ids]);
        // Logs, host summaries, artifacts and approval requests go with the jobs.
        Job::deleteAll(['id' => $ids]);

        $finishedAt = time() - 2 * 86400;
        $job = new Job();
        $job->setAttributes([
            'job_template_id' => (int)$template->id,
            'launched_by' => $userId,
            'status' => Job::STATUS_SUCCEEDED,
            'execution_command' => self::JOB_COMMAND,
            'exit_code' => 0,
            'check_mode' => 0,
            'timeout_minutes' => 30,
            'has_changes' => 0,
            'queued_at' => $finishedAt - 65,
            'started_at' => $finishedAt - 60,
            'finished_at' => $finishedAt,
            'scm_revision' => self::COMMIT,
            'runner_payload' => (string)json_encode([
                'template_id' => (int)$template->id,
                'template_name' => $template->name,
                'project_id' => (int)$template->project_id,
                'inventory_id' => (int)$template->inventory_id,
                'playbook' => $template->playbook,
            ]),
        ], false);
        $job->save(false);

        return $job;
    }

    /**
     * OUTSIDER: active, with the operator role only, in no team.
     */
    private function outsider(): void
    {
        $user = User::findOne(['username' => self::OUTSIDER]) ?? new User();
        $user->username = self::OUTSIDER;
        $user->email = self::OUTSIDER . '@example.com';
        $user->status = User::STATUS_ACTIVE;
        $user->is_superadmin = false;
        $user->setPassword(self::OUTSIDER_PASSWORD);
        if ($user->isNewRecord) {
            $user->generateAuthKey();
        }
        $user->save(false);
        TeamMember::deleteAll(['user_id' => $user->id]);

        /** @var \yii\rbac\ManagerInterface $auth */
        $auth = \Yii::$app->authManager;
        $auth->revokeAll((int)$user->id);
        $role = $auth->getRole('operator');
        if ($role !== null) {
            $auth->assign($role, (int)$user->id);
        }
    }

    /**
     * A vault envelope of Ansible's format that no password opens: its hex
     * encodes a salt, an HMAC and a "ciphertext" made from $seed.
     */
    private static function envelope(string $seed): string
    {
        $parts = [];
        foreach (['salt', 'hmac', 'cipher'] as $part) {
            $parts[] = hash('sha256', "e2e-files-{$part}-{$seed}");
        }

        return self::VAULT_HEADER . "\n" . chunk_split(bin2hex(implode("\n", $parts)), 80, "\n");
    }

    private static function indented(string $text, string $indent): string
    {
        return $indent . str_replace("\n", "\n" . $indent, rtrim($text, "\n")) . "\n";
    }

    /** One line of JSON of MINIFIED_BYTES bytes. */
    private static function minified(): string
    {
        $prefix = '{"marker":"E2E-FILES-MINIFIED","pad":"';

        return $prefix . str_repeat('x', self::MINIFIED_BYTES - strlen($prefix) - 2) . '"}';
    }

    /**
     * The owner of the runtime directory, which the checkouts get; null
     * unless the seeder runs as root (E2eFixtureHelper::runtimeOwner()).
     *
     * @return array{uid: int, gid: int}|null
     */
    protected function runtimeOwner(): ?array
    {
        return E2eFixtureHelper::runtimeOwner();
    }

    private function projectService(): ProjectService
    {
        /** @var ProjectService $service */
        $service = \Yii::$app->get('projectService');

        return $service;
    }
}
