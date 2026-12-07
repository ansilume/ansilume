<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\commands\AnsiblePathController;
use app\components\AnsiblePathRules;
use app\components\ProjectCheckout;
use app\components\SurveyDefinition;
use app\controllers\JobController;
use app\controllers\JobTemplateController;
use app\models\Project;
use app\services\JobClaimRefusedException;
use app\services\JobClaimService;
use app\services\LintService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use yii\console\ExitCode;

/**
 * Contract: the update notes of the release after 2.16.0 (docs/updating.md)
 * say what the rules for the playbook of a job template, the source path of
 * a file or dynamic inventory and the limit of a job template or a launch
 * change, in the words of the code: every message of AnsiblePathRules with
 * the value it applies to, in the order the rules apply, where they are
 * checked (save, launch, claim, lint, Parse Inventory) with what each says,
 * the join of the source path onto the job's directory, the jobs of a
 * project that is gone or a manual project without a directory, the check
 * that lists the values to change, what to do, the known limits and the way
 * back; the rollback, troubleshooting.md, runners.md, the Jobs tag of the
 * API spec and CLAUDE.md say the same. Messages are built from their
 * constants, each value quoted with SurveyDefinition::quote() as the code
 * quotes it (the playbook, the inventory's and the project's name, the
 * limit), never copied; the examples are checked against the rules, so the
 * docs cannot call refused what the rules take, or the other way round.
 *
 * Regression (final review of 2.16.1): the docs said that a source path
 * with a leading "~" or a "," was taken and silently meant a path in the
 * job's directory, that jobs of a manual project without a directory ran
 * in /tmp/ansilume/projects, and that a refused limit of the job template
 * was fixed by launching again; they had no fix for a manual project's
 * files in a sibling directory, and read as if launchers and inventory
 * editors were kept off the runner, which extra vars and the variables of a
 * static inventory still reach.
 */
final class AnsiblePathsUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.16.0 or older: playbooks, inventory paths and limits stay inside the project';

    private const SECTION_ANCHOR = 'after-updating-from-2160-or-older-playbooks-inventory-paths-and-limits-stay-inside-the-project';

    private const UPDATING = 'docs/updating.md';

    private const TROUBLESHOOTING = 'docs/troubleshooting.md';

    /** The troubleshooting entry of the claim's three refusals. */
    private const CLAIM_ENTRY = '## Job aborted before execution: the playbook, the limit or the inventory\'s source path is refused';

    /** The troubleshooting entry of the claim's refusals of a gone project or a manual project without a directory. */
    private const PROJECT_ENTRY = '## Job aborted before execution: the project is gone or has no directory';

    /** The troubleshooting entry of the errors of the forms and the API on save. */
    private const SAVE_ENTRY = '## Saving a job template or an inventory is refused: the path must stay inside the project';

    /** The troubleshooting entry of a launch with a limit that names a file. */
    private const LAUNCH_ENTRY = '## Launch or Re-launch refused: the limit names a file';

    /** The troubleshooting entry of the lint messages. */
    private const LINT_ENTRY = '## Lint does not run: the playbook is refused or leads out of the project';

    /** The older troubleshooting entry of the launch's limit, which points to LAUNCH_ENTRY. */
    private const OLDER_LIMIT_ENTRY = '## Launch refused: the limit or the verbosity';

    /** The job template of the examples whose playbook is refused: ID, name. */
    private const EXAMPLE_TEMPLATE = [7, 'deploy'];

    /** The job template of the examples whose limit is refused: ID, name. */
    private const EXAMPLE_LIMIT_TEMPLATE = [9, 'patch'];

    /** The file inventory of the examples whose source path is refused: ID, name. */
    private const EXAMPLE_INVENTORY = [3, 'web-prod'];

    /** The inventory of the check's example kept in a home directory on the runners: ID, name, source path. */
    private const EXAMPLE_HOME_INVENTORY = [5, 'edge', '~/inventories/edge.yml'];

    /** The inventory of the check's example whose source path is a list of hosts: ID, name, source path. */
    private const EXAMPLE_HOST_LIST_INVENTORY = [6, 'lab', 'web1,web2,'];

    /** The project of the examples that is gone. */
    private const EXAMPLE_GONE_PROJECT = 4;

    /** The manual project of the examples without a directory: ID, name. */
    private const EXAMPLE_MANUAL_PROJECT = [12, 'web'];

    private const EXAMPLE_PLAYBOOK = '../2/site.yml';

    private const EXAMPLE_LIMIT = '@/etc/passwd';

    private const EXAMPLE_SOURCE_PATH = '/etc/ansible/hosts';

    /** A playbook of the checkout that is a symlink out of it. */
    private const EXAMPLE_SYMLINK_PLAYBOOK = 'playbooks/site.yml';

    /** A playbook whose path in the checkout starts with "~". */
    private const EXAMPLE_HOME_PLAYBOOK = '~root/site.yml';

    /**
     * The known limit of the update: who keeps reaching the runner's files
     * through extra vars and the variables of a static inventory.
     */
    private const LIMIT_SENTENCE = 'So the rules do not keep whoever may launch a job template, hold its trigger token or'
        . ' change an inventory away from the runner\'s files.';

    /** The fix of the troubleshooting entries for a manual project's files outside its directory. */
    private const MANUAL_PROJECT_FIX = 'A manual project has no repository: for its playbook in a sibling directory'
        . ' (`../shared/site.yml`) or its inventory at an absolute path, either copy the file into the project\'s'
        . ' directory, on the server and on every runner that has it, or have an admin (`project.local-path`) set the'
        . ' project\'s directory to a common parent that holds no checkouts and write the playbooks and source paths'
        . ' relative to it';

    /** The counts of the check's example when it finds nothing: job templates, file and dynamic inventories. */
    private const EXAMPLE_COUNTS = [14, 2];

    /**
     * The section of the release after 2.16.2 comes before it, the one of
     * the release after 2.15.3 follows it, and the rollback links to it
     * under the anchor GitHub gives its heading. A failed build of the
     * manual source update goes back to the release it updated from, 2.16.0
     * first.
     */
    public function testTheSectionFollowsTheReleaseAfter2162(): void
    {
        $this->assertUpdateSectionBetween(Mariadb101120UpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, ProjectFilesUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, self::anchor(self::UPDATE_SECTION), 'The anchor GitHub gives the heading.');
        $this->assertMentions('(#' . self::SECTION_ANCHOR . ')', $this->flat(self::UPDATING, '## Rollback'), 'the rollback');

        $this->assertMentions(
            'go back to the release you updated from until a build gets through (`git checkout v2.16.0` from'
                . ' 2.16.0, `git checkout v2.15.3` from 2.15.3,',
            $this->flat(self::UPDATING, '## Manual update — source (git)'),
            'the manual source update'
        );
    }

    /**
     * Who must act, and why: what each value reached up to 2.16.0, as the
     * plan's root cause found it, and who could do it.
     */
    public function testTheSectionSaysWhoMustActAndWhy(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'the playbook of a job template, the source path of a file or dynamic inventory, and the limit of a job'
                    . ' template or a launch',
                'They are refused on save, at launch, when a runner claims a job, by lint and by Parse Inventory.',
                '**Admins:** run the check after the update and change what it lists (see **Find the values to change**)',
                '**Operators:** a launch with a limit that contains `@` is refused',
                'Nothing else: the update needs no migration, no new setting in `.env`, no new service and no new runner image.',
                'a playbook `../2/site.yml` ran the playbook of project 2\'s checkout with this job\'s inventory and'
                    . ' credentials, on every runner that has that checkout',
                '`../../../../var/www/.env` made ansible-playbook print a line of a file of the runner into the job log,'
                    . ' as its parse error',
                'Ansible read an absolute path (`/var/www/.env`) from the runner\'s own filesystem and expanded `~/x` and'
                    . ' `$HOME/x` there',
                'Parse Inventory took the leading `/` off, so the server parsed another file than the runner read',
                '`[WARNING]: Could not match supplied host pattern, ignoring: <line>`',
                'the limit `@/var/www/.env` put the lines of the `.env` of a runner without Docker, its `RUNNER_TOKEN`'
                    . ' among them, into the job log',
                'one that starts with `-` was read as an option (`-r <dir>` loads rule code, `--write` rewrites files)',
                'Whoever may create or change a job template or an inventory (operators, in the projects of their teams)'
                    . ' could do so, and whoever may launch a job template, through the limit.',
                // Regression (final review of 2.16.1, finding 1): the
                // paragraph read as if these users were kept off the runner.
                'The update closes these three values, and only these: Ansible still evaluates the extra vars of a job and'
                    . ' the variables of a static inventory on the runner, so the same users still reach the runner\'s files'
                    . ' and run commands there in other ways (see **Known limits**).',
                'The check also lists each file or dynamic inventory whose source path starts with `~` (a file in a home'
                    . ' directory on the runners) or contains `,` (a list of hosts typed as a source path), which 2.16.0 took.',
                '**Admins:** a job of a manual project without a directory, or of a project that is gone, now fails before'
                    . ' it runs: set the directory of each manual project that has none and whose job templates are still'
                    . ' launched (see **Jobs of a project without a directory**).',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
    }

    /**
     * Every message of AnsiblePathRules is quoted, each with the value it
     * applies to and in the order the rules apply; what the rules take is
     * named too, and each example is checked against the rules.
     */
    public function testTheSectionNamesEveryRuleWithItsMessageInTheOrderItApplies(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach ((new \ReflectionClass(AnsiblePathRules::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC) as $name => $message) {
            $this->assertIsString($message);
            $this->assertMentions('`' . $message . '`', $section, "the update notes, on AnsiblePathRules::{$name}");
        }

        foreach (
            [
                '- The playbook of a job template: a control character (`' . AnsiblePathRules::CONTROL_CHARACTER
                    . '`), then a `..` segment (`' . AnsiblePathRules::PARENT_SEGMENT . '`).'
                    . ' A leading `/` stays allowed and starts at the root of the project, as before.',
                '- The source path of a file or dynamic inventory: a control character, then a leading `/` (`'
                    . AnsiblePathRules::ABSOLUTE . '`), then a leading `~` (`' . AnsiblePathRules::HOME . '`), then a `..`'
                    . ' segment, then a `$` (`' . AnsiblePathRules::VARIABLE . '`), then a `,` (`'
                    . AnsiblePathRules::HOST_LIST . '`).',
                'A `~` further on is part of a name (`inventories/~prod.yml`); a `,` is refused anywhere.',
                'A static inventory\'s source path is neither read nor checked: its hosts are its content.',
                '- The limit of a job template or a launch: any `@` (`' . AnsiblePathRules::LIMIT_FILE . '`).',
                'Only `/` separates the segments of a path, as on the Linux hosts that run Ansible: a backslash is a'
                    . ' plain character, and `a..b/x.yml` or `..\x` is no `..` segment.',
                'Each value is refused with the first message that applies:',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }

        $this->assertSame(AnsiblePathRules::CONTROL_CHARACTER, AnsiblePathRules::playbookRefusal("../x\n"), 'A control character comes first.');
        $this->assertSame(AnsiblePathRules::CONTROL_CHARACTER, AnsiblePathRules::sourcePathRefusal("/../\$x\t"), 'A control character comes first.');
        $this->assertSame(AnsiblePathRules::ABSOLUTE, AnsiblePathRules::sourcePathRefusal('/~/../$x,'), 'Then a leading "/".');
        $this->assertSame(AnsiblePathRules::HOME, AnsiblePathRules::sourcePathRefusal('~/../$x,'), 'Then a leading "~".');
        $this->assertSame(AnsiblePathRules::PARENT_SEGMENT, AnsiblePathRules::sourcePathRefusal('../$x,'), 'Then a ".." segment.');
        $this->assertSame(AnsiblePathRules::VARIABLE, AnsiblePathRules::sourcePathRefusal('$x,y'), 'Then a "$".');
        $this->assertSame(AnsiblePathRules::HOST_LIST, AnsiblePathRules::sourcePathRefusal('web1,web2,'), 'Then a ",".');
        foreach (['/site.yml', 'a..b/x.yml', '..\x'] as $playbook) {
            $this->assertNull(AnsiblePathRules::playbookRefusal($playbook), "The playbook {$playbook} is taken.");
        }
        $this->assertNull(AnsiblePathRules::sourcePathRefusal('inventories/~prod.yml'), 'A "~" further on is taken.');
        $this->assertSame(AnsiblePathRules::LIMIT_FILE, AnsiblePathRules::limitRefusal('web,@x'), 'Any "@".');
    }

    /**
     * Where the rules are checked and what each place says: the forms and
     * the API on save, the clone and the vault password assignment; the
     * launch form, the API, the trigger and Re-launch; the claim with its
     * log lines, built as the claim builds them, and what job.finished
     * records; lint with each of its messages and how it hands the playbook
     * to ansible-lint; and Parse Inventory.
     */
    public function testTheSectionSaysWhereTheRulesAreCheckedAndWhatEachPlaceSays(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $controller = (string)file_get_contents($this->root() . '/controllers/JobTemplateController.php');
        $this->assertStringContainsString("'Clone failed: ' . implode(' ', \$clone->getFirstErrors()) . ' Fix the source template first.'", $controller, 'The clone says what the section quotes.');

        foreach (
            [
                '**On save.** The job template form shows the message under **Playbook** or **Limit**, the inventory form'
                    . ' under **Source Path** (file and dynamic inventories), and `POST` and `PUT` of'
                    . ' `/api/v1/job-templates` and `/api/v1/inventories` answer `422` with it; nothing is written.',
                'A job template or an inventory stored with such a value before the update saves again only with a value'
                    . ' the rules take, a rename and the assignment of an approval rule included.',
                'Cloning such a job template is refused with `Clone failed: <message> Fix the source template first.`',
                'assigning a vault password to job templates reports it as failed, with the message',
                '**At launch.** A limit that contains `@` is refused before anything is written: the launch form shows `'
                    . sprintf(JobTemplateController::FLASH_LAUNCH_FAILED, AnsiblePathRules::LIMIT_FILE) . '`,'
                    . ' `POST /api/v1/jobs` answers `422` with it in `error.message` and `error.fields.limit`, a job trigger'
                    . ' answers `422` with `{"error": "<message>"}`, and **Re-launch** of a job launched with such a limit'
                    . ' before the update shows `' . sprintf(JobController::RELAUNCH_FAILED, AnsiblePathRules::LIMIT_FILE) . '`',
                'A schedule and a workflow job step pass no limit: they launch with the job template\'s, which the claim checks.',
                '**When a runner claims a job.** After the approval, the claim checks the job\'s inventory, its source path'
                    . ' among the rest, then the directory of its project, then its playbook, then its limit, before any'
                    . ' credential is decrypted.',
                'It catches values stored before the update, and jobs launched before it that are queued or wait for approval.',
                '`' . self::playbookLogLine() . '`',
                '`' . self::inventoryLogLine() . '`',
                '`' . self::limitLogLine() . '`',
                // Regression (final review of 2.16.1, finding 5): the only
                // line of a refused limit said to launch again with another
                // limit, which a schedule cannot do.
                '`' . self::templateLimitLogLine() . '`',
                'The limit\'s line says where to change it. A job launched with a limit of its own gets the first. A job'
                    . ' launched without one runs with its job template\'s **Limit** and gets the second: a schedule, a'
                    . ' workflow job step, a launch through the API or a trigger that gives no limit, and the **Re-launch**'
                    . ' of such a job.',
                'Its `job.finished` audit entry records `claim_refusal: ' . JobClaimRefusedException::REASON_PLAYBOOK_REFUSED
                    . '` with `job_template_id`, `claim_refusal: ' . JobClaimRefusedException::REASON_INVENTORY_SOURCE_REFUSED
                    . '` with `inventory_id`, or `claim_refusal: ' . JobClaimRefusedException::REASON_LIMIT_REFUSED . '`,'
                    . ' with `job_template_id` when the limit is its job template\'s',
                'A workflow job step with such a job goes on as after a failed job.',
                '**Lint.** Lint checks the playbook of a job template before it starts ansible-lint, and stores, in place of'
                    . ' its result:',
                '`' . self::lintRefusal() . '` for a playbook the claim refuses',
                '`' . implode('` (with `', explode("\n", sprintf(LintService::PLAYBOOK_NOT_FOUND, '<playbook>'))) . '`), as before, and'
                    . ' now also for a directory, on which lint ran ansible-lint up to 2.16.0;',
                '`' . sprintf(LintService::PLAYBOOK_OUTSIDE, SurveyDefinition::quote(self::EXAMPLE_SYMLINK_PLAYBOOK)) . '`'
                    . ' for a playbook that is a symlink out of the checkout, or lies in a symlinked directory that leads out of it',
                '`' . self::lintHomeRefusal() . '` for a playbook whose path in the checkout, after every symlink, starts'
                    . ' with `~`, which ansible-lint reads from the home directory of a user in the queue-worker',
                'ansible-lint gets the playbook after `--` and as `./<playbook>`, without a leading `/`',
                'ansible-lint turns an argument that starts with `--write`, or is `-p` or `--parseable`, into another option'
                    . ' even after `--`, which the `./` keeps it from',
                '**Parse Inventory.** The button **Parse Inventory** (**Refresh** once the inventory was parsed) on the'
                    . ' page of a file or dynamic inventory whose source path the rules refuse shows the message as its'
                    . ' error and does not run ansible-inventory',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }

        $playbook = JobClaimRefusedException::playbookRefused(self::EXAMPLE_PLAYBOOK, AnsiblePathRules::PARENT_SEGMENT, self::EXAMPLE_TEMPLATE[0]);
        $this->assertSame(self::playbookLogLine(), $playbook->getMessage(), 'The claim builds the line as the section quotes it.');
        $this->assertSame(
            ['claim_refusal' => JobClaimRefusedException::REASON_PLAYBOOK_REFUSED, 'job_template_id' => self::EXAMPLE_TEMPLATE[0]],
            $playbook->auditContext()
        );
        $limit = JobClaimRefusedException::limitRefused(self::EXAMPLE_LIMIT, AnsiblePathRules::LIMIT_FILE);
        $this->assertSame(self::limitLogLine(), $limit->getMessage(), 'The claim builds the line as the section quotes it.');
        $this->assertSame(['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED], $limit->auditContext());
        $this->assertStringContainsString('"' . self::EXAMPLE_LIMIT . '"', self::limitLogLine(), 'The limit is quoted in the log line.');
        $templateLimit = JobClaimRefusedException::templateLimitRefused(self::EXAMPLE_LIMIT, AnsiblePathRules::LIMIT_FILE, self::EXAMPLE_LIMIT_TEMPLATE[0]);
        $this->assertSame(self::templateLimitLogLine(), $templateLimit->getMessage(), 'The claim builds the line as the section quotes it.');
        $this->assertSame(
            ['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED, 'job_template_id' => self::EXAMPLE_LIMIT_TEMPLATE[0]],
            $templateLimit->auditContext()
        );
    }

    /**
     * The source path reaches the runner joined onto the job's directory,
     * which the job's command shows; a source path that starts with "~" or
     * holds a "," is refused, as 2.16.0 read it from a home directory or as
     * a list of hosts; and the claim refuses a job whose project is gone or
     * whose manual project has no directory, with its log lines built from
     * the constants, where 2.16.0 ran it in /tmp/ansilume/projects.
     */
    public function testTheSectionSaysWhereTheSourcePathAndThePlaybookReachTheRunner(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                '**The source path reaches the runner joined onto the job\'s directory.**',
                'the runner gets `inventory_path` and the command\'s `-i` as `<job directory>/<source path>`',
                '`-i /var/www/runtime/projects/3/inventories/prod/hosts.yml` where they read `-i inventories/prod/hosts.yml`',
                'A dynamic inventory without a source path still gets no `-i`.',
                // Regression (final review of 2.16.1, finding 3): the notes
                // said such a source path was taken and named a directory
                // "~" or a file of the repository now, which the check did
                // not list.
                'Up to 2.16.0 Ansible read a source path that starts with `~` (`~/inventories/prod.yml`) from a home'
                    . ' directory on the runner, and one with a `,` (`web1,web2,`) as a list of hosts.',
                'so the rules refuse both: on save, when a runner claims a job and by Parse Inventory, and the check lists'
                    . ' them. Make such an inventory a file in the repository, or a static inventory with its hosts.',
                // Regression (final review of 2.16.1, finding 2): the notes
                // said such jobs ran in /tmp/ansilume/projects, which a local
                // user of a runner host could create.
                '**Jobs of a project without a directory.** The claim also fails, before any credential is decrypted, a job'
                    . ' whose project is gone or whose launch record names none, and a job of a manual project without a'
                    . ' directory: none (null), empty (`\'\'`, what the project form stores for none) or only blanks.',
                '`' . self::projectMissingLogLine() . '`',
                '`' . self::projectDirectoryMissingLogLine() . '`',
                'Its `job.finished` audit entry records `claim_refusal: ' . JobClaimRefusedException::REASON_PROJECT_MISSING
                    . '` with `project_id` (0 when the launch record names none) or `claim_refusal: '
                    . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING . '` with `project_id` (see'
                    . ' [troubleshooting.md](troubleshooting.md#' . self::anchor(self::PROJECT_ENTRY) . ')).',
                'Up to 2.16.0 such a job ran in `/tmp/ansilume/projects`, which nothing on a runner creates',
                'the playbook `var/www/.env` ran `/var/www/.env`',
                'An admin (`project.local-path`) sets the project\'s directory, and each playbook written from the root of'
                    . ' the filesystem (`opt/x/site.yml`) becomes a path in it (`site.yml` for the directory `/opt/x`).',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
        foreach (
            [
                'runs in `/tmp/ansilume/projects`',
                'NO_PROJECT_PATH',
                'A leading `~` stays allowed',
                '`~/hosts` is a directory `~` in the repository now',
                'The check does not list such a source path',
            ] as $stale
        ) {
            $this->assertStringNotContainsString($stale, $section, 'The update notes no longer say: ' . $stale);
        }
        $this->assertFalse(defined(JobClaimService::class . '::NO_PROJECT_PATH'), 'No job runs in a directory of the claim\'s choosing.');
        $this->assertSame(AnsiblePathRules::HOME, AnsiblePathRules::sourcePathRefusal('~/inventories/prod.yml'));
        $this->assertSame(AnsiblePathRules::HOST_LIST, AnsiblePathRules::sourcePathRefusal('web1,web2,'));

        $gone = JobClaimRefusedException::projectMissing(self::EXAMPLE_GONE_PROJECT);
        $this->assertSame(self::projectMissingLogLine(), $gone->getMessage(), 'The claim builds the line as the section quotes it.');
        $this->assertSame(
            ['claim_refusal' => JobClaimRefusedException::REASON_PROJECT_MISSING, 'project_id' => self::EXAMPLE_GONE_PROJECT],
            $gone->auditContext()
        );
    }

    /**
     * The check that lists the values to change, as www-data in both
     * compose forms, with its output built from its constants and its exit
     * codes; that it reads no jobs; and what to do with each value.
     */
    public function testTheSectionSaysHowToFindAndChangeTheValues(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                '`php yii ansible-path/check` lists every job template that is not deleted and whose playbook or limit the'
                    . ' rules refuse, and every file or dynamic inventory whose source path they refuse, with the reason,'
                    . ' and exits with ' . ExitCode::DATAERR . ' when it lists one:',
                'docker compose exec -u www-data app php yii ansible-path/check',
                'docker compose -f docker-compose.prebuilt.yml exec -u www-data app php yii ansible-path/check',
                'An installation the quickstart made from source adds `-f docker-compose.prebuilt.yml`, as to each'
                    . ' `docker compose` command:',
                self::checkLine(self::EXAMPLE_TEMPLATE, 'playbook', self::EXAMPLE_PLAYBOOK, AnsiblePathRules::PARENT_SEGMENT),
                self::checkLine(self::EXAMPLE_LIMIT_TEMPLATE, 'limit', self::EXAMPLE_LIMIT, AnsiblePathRules::LIMIT_FILE),
                sprintf(
                    AnsiblePathController::CHECK_INVENTORY,
                    self::EXAMPLE_INVENTORY[0],
                    SurveyDefinition::quote(self::EXAMPLE_INVENTORY[1]),
                    SurveyDefinition::quote(self::EXAMPLE_SOURCE_PATH),
                    AnsiblePathRules::ABSOLUTE
                ),
                self::inventoryCheckLine(self::EXAMPLE_HOME_INVENTORY, AnsiblePathRules::HOME),
                self::inventoryCheckLine(self::EXAMPLE_HOST_LIST_INVENTORY, AnsiblePathRules::HOST_LIST),
                sprintf(AnsiblePathController::CHECK_FAILED, 5),
                'With nothing to change it says `' . sprintf(AnsiblePathController::CHECK_PASSED, ...self::EXAMPLE_COUNTS)
                    . '` and exits with ' . ExitCode::OK . '.',
                'It reads the job templates and the inventories, not the jobs: a job launched before the update with a'
                    . ' value the rules refuse, queued or waiting for approval, fails when a runner claims it.',
                'It does not list the manual projects without a directory: the query under **Manual projects whose'
                    . ' directory is refused** in [After updating from 2.15.3 or older]'
                    . '(#after-updating-from-2153-or-older-project-files-a-jobs-commit-manual-project-directories) lists every'
                    . ' manual project with its directory, and one whose `local_path` is empty, only blanks or `NULL` has none.',
                '- A playbook outside the project: put it into the project\'s repository and set its path there as the job'
                    . ' template\'s playbook',
                '- An inventory outside the project, such as a file on the runners named by an absolute source path, with'
                    . ' `~` or with `$HOME`:',
                'An inventory that exists only on the runners becomes a static inventory or a file in the repository.',
                '- A list of hosts typed as a source path (`web1,web2,`): make it a static inventory with these hosts, or a'
                    . ' file in the repository.',
                // Regression (final review of 2.16.1, finding 4): a manual
                // project's files in a sibling directory had no fix.
                '- A manual project whose playbook lies in a sibling directory (`../shared/site.yml`) or whose inventory is'
                    . ' at an absolute path (`/srv/ansible/inventories/prod.yml`); a manual project has no repository, so'
                    . ' either:',
                '- copy the file into the project\'s directory, on the server and on every runner that has it, and set its'
                    . ' path there; or',
                '- have an admin (`project.local-path`) set the project\'s directory to a common parent that holds no'
                    . ' checkouts, such as `/srv/ansible` for `/srv/ansible/app` and `/srv/ansible/shared` (never'
                    . ' `runtime/projects` or a directory above it: `' . ProjectCheckout::HOLDS_CHECKOUTS . '`), and write'
                    . ' the playbooks and source paths relative to it (`app/site.yml`, `shared/site.yml`,'
                    . ' `inventories/prod.yml`).',
                '- A limit that contains `@`: write the host patterns into the limit (`web1,web2`), or put the hosts into'
                    . ' a group of the inventory and limit the job to the group.',
                'A limit that the job template stores is changed in its **Limit**: its schedules and workflow job steps'
                    . ' launch with it.',
                '- A manual project without a directory: an admin (`project.local-path`) sets its directory. A job'
                    . ' template whose project is gone gets another project.',
                'A save of a job template queues its lint run; click **Parse Inventory** (**Refresh** once it was parsed)'
                    . ' on the page of each inventory you changed to parse it anew.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
        $this->assertNull(AnsiblePathRules::sourcePathRefusal('inventories/prod/hosts.yml'), 'The example of the join is taken.');
        $this->assertSame(AnsiblePathRules::ABSOLUTE, AnsiblePathRules::sourcePathRefusal(self::EXAMPLE_SOURCE_PATH));
        $this->assertSame(AnsiblePathRules::HOME, AnsiblePathRules::sourcePathRefusal(self::EXAMPLE_HOME_INVENTORY[2]));
        $this->assertSame(AnsiblePathRules::HOST_LIST, AnsiblePathRules::sourcePathRefusal(self::EXAMPLE_HOST_LIST_INVENTORY[2]));
        $this->assertSame(AnsiblePathRules::PARENT_SEGMENT, AnsiblePathRules::playbookRefusal('../shared/site.yml'), 'The sibling playbook is refused.');
        $this->assertSame(AnsiblePathRules::ABSOLUTE, AnsiblePathRules::sourcePathRefusal('/srv/ansible/inventories/prod.yml'));
        foreach (['app/site.yml', 'shared/site.yml'] as $playbook) {
            $this->assertNull(AnsiblePathRules::playbookRefusal($playbook), "The playbook {$playbook} relative to the parent is taken.");
        }
        $this->assertNull(AnsiblePathRules::sourcePathRefusal('inventories/prod.yml'), 'The source path relative to the parent is taken.');
        $this->assertSame(AnsiblePathRules::PARENT_SEGMENT, AnsiblePathRules::playbookRefusal(self::EXAMPLE_PLAYBOOK));
        $this->assertSame(AnsiblePathRules::LIMIT_FILE, AnsiblePathRules::limitRefusal(self::EXAMPLE_LIMIT));
        $this->assertSame(65, ExitCode::DATAERR);
    }

    /**
     * The known limits (decision 6 of the plan: a symlink in the repository
     * is followed on the runner, and why that is no boundary), and the way
     * back without a migration; the rollback says the same.
     */
    public function testTheSectionAndTheRollbackNameTheKnownLimitsAndTheWayBack(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                '**Known limits.** A symlink in the repository is followed on the runner',
                'The rules read the paths as they are written, not where a symlink leads.',
                'a repository\'s playbooks run code on the runner (`hosts: localhost`), and lint runs code of the repository'
                    . ' in the queue-worker (see [After updating from 2.4.5 or older]'
                    . '(#after-updating-from-245-or-older-playbook-environment-and-exposed-secrets)), so such a symlink'
                    . ' reaches nothing the repository\'s author could not reach with code.',
                'Lint does not follow a symlink out of the checkout, nor does the reader of project files.',
                '**Going back.** The update has no migration: pin 2.16.0 (`ANSILUME_IMAGE_TAG=2.16.0`, see [Rollback](#rollback))',
                'goes back with `git checkout v2.16.0` and step 3 of [Manual update — source (git)](#manual-update--source-git),'
                    . ' and the deploy role with `ansilume_version: "v2.16.0"`.',
                'Runners need nothing: they run the commands they get.',
                '2.16.0 runs such values again: the playbooks of other projects\' checkouts, and files of the runners read'
                    . ' through the source path and the limit. Pin it only for as long as you must.',
                // Regression (final review of 2.16.1, finding 1): the known
                // limits named only symlinks, as if the rules kept launchers
                // and inventory editors away from the runner's files.
                'These rules close the three values Ansible reads as paths, nothing more.',
                'Ansible evaluates extra vars on the runner: those of a launch, of a trigger\'s body, of a schedule, survey'
                    . ' answers and the job template\'s own. It does the same with the variables of a static inventory.',
                'A Jinja lookup there (`{{ lookup(\'file\', \'/var/www/.env\') }}`) reads a file of the runner, which a value'
                    . ' such as `ansible_host` then prints into the job log, and connection variables (`ansible_connection`,'
                    . ' `ansible_*_interpreter`, `ansible_ssh_common_args`, such as a `ProxyCommand`) run commands on the'
                    . ' runner.',
                self::LIMIT_SENTENCE,
                'Nor do they stop a repository: its playbooks run code on the runner (`hosts: localhost`), and whoever may'
                    . ' create a project chooses its repository.',
                'A runner is no boundary between the teams of its group: a documented limit, as a runner already holds every'
                    . ' credential of the jobs of its group (see [Who manages runners](runners.md#who-manages-runners)).',
                'This is not new in this release, and the update does not change it.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }

        $this->assertMentions(
            'To roll back from the update after 2.16.0 (the rules for playbooks, the source paths of inventories and'
                . ' limits; no migration), pin 2.16.0: it needs nothing else.',
            $this->flat(self::UPDATING, '## Rollback'),
            '## Rollback'
        );
        $this->assertMentions(
            '2.16.0 runs the playbooks of other projects\' checkouts and reads files of the runners through the source'
                . ' path and the limit again: pin it only for as long as you must.',
            $this->flat(self::UPDATING, '## Rollback'),
            '## Rollback'
        );
    }

    /**
     * Regression (release pipeline of 2.16.1): its nginx image did not
     * build, so 2.16.1 has no release. The section says so, names the fix of
     * the image and that 2.16.2 has 2.16.1's changes; docs/releasing.md says
     * why the upgrade leaves nginx alone.
     */
    public function testTheSectionSaysThat2161HasNoRelease(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                '**2.16.1 has no release.** Its nginx image did not build: Alpine 3.24 got an nginx package of the same'
                    . ' version as the one nginx.org builds into `nginx:1.30-alpine-slim` (1.30.8-r1), and the image\'s'
                    . ' `apk upgrade` replaced nginx.org\'s nginx with Alpine\'s, which reads `/etc/nginx/http.d` instead of'
                    . ' `/etc/nginx/conf.d`.',
                'The prebuilt nginx image now upgrades every package of its Alpine branch but nginx'
                    . ' (`apk upgrade --no-cache --ignore nginx`)',
                '2.16.1 has no GitHub release and no images, and `latest` stayed on 2.16.0. Do not install or pin 2.16.1;'
                    . ' 2.16.2 has its changes.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
        $this->assertMentions(
            'nginx itself stays nginx.org\'s, which no repository of the image has',
            $this->flat('docs/releasing.md', '### Vulnerability scan'),
            'docs/releasing.md'
        );
    }

    /**
     * troubleshooting.md has an entry for each message of the change that an
     * operator meets, quoting it from its constant, and each says what to
     * do; the update notes link to them, and the older entry of the
     * launch's limit points to the new one.
     */
    public function testTroubleshootingHasAnEntryForEachMessage(): void
    {
        $claim = $this->flat(self::TROUBLESHOOTING, self::CLAIM_ENTRY);
        foreach (
            [
                '`' . self::playbookLogLine() . '`',
                '`' . self::inventoryLogLine() . '`',
                '`' . self::limitLogLine() . '`',
                '`' . self::templateLimitLogLine() . '`',
                '`claim_refusal: ' . JobClaimRefusedException::REASON_PLAYBOOK_REFUSED . '` and `job_template_id`',
                '`claim_refusal: ' . JobClaimRefusedException::REASON_INVENTORY_SOURCE_REFUSED . '` and `inventory_id`',
                '`claim_refusal: ' . JobClaimRefusedException::REASON_LIMIT_REFUSED . '`, with `job_template_id` when the limit'
                    . ' is its job template\'s.',
                'dynamic inventory does (a leading `/` or `~`, a `..` segment, a `$`, a `,`, a control character)',
                'its job template\'s **Limit**: the log line says which.',
                'Make an inventory kept in a home directory on the runners (`~/…`), or a list of hosts typed as a source'
                    . ' path (`web1,web2,`), a file in the repository or a static inventory.',
                self::MANUAL_PROJECT_FIX,
                '`php yii ansible-path/check`',
                '**Fix:**',
                '(#' . self::anchor(self::SAVE_ENTRY) . ')',
                // Regression (review of the docs): the Fix said only to launch
                // again with another limit, and that Re-launch is refused.
                // A limit the job template stores comes back with every
                // schedule run, and the Re-launch of a job that took it is
                // launched and refused at the claim again.
                'For a limit the job template stores, change the job template\'s **Limit**: a schedule and a workflow job'
                    . ' step launch with it, and so does a launch through the API or a trigger that gives no limit, and'
                    . ' each of them fails at the claim again until it is changed, a **Re-launch** of the job too.',
                'For a limit given at launch, launch the job template again with another limit: **Re-launch** repeats it'
                    . ' and is refused (see [Launch or Re-launch refused: the limit names a file](#'
                    . self::anchor(self::LAUNCH_ENTRY) . ')).',
            ] as $needle
        ) {
            $this->assertMentions($needle, $claim, self::CLAIM_ENTRY);
        }
        $this->assertStringNotContainsString('repeats the refused limit and is refused', $claim, 'A Re-launch of a job that took the job template\'s limit is not refused at launch.');
        $this->assertStringContainsString(
            "'limit' => \$job->limit ?? \$template->limit,",
            (string)file_get_contents($this->root() . '/services/JobLaunchService.php'),
            'A launch without a limit hands the claim the job template\'s, as the entry says.'
        );
        $this->assertStringContainsString(
            "\$cached !== null ? 'Refresh' : 'Parse Inventory'",
            (string)file_get_contents($this->root() . '/views/inventory/view.php'),
            'The button is Parse Inventory until the inventory was parsed, then Refresh, as the docs name it.'
        );

        $save = $this->flat(self::TROUBLESHOOTING, self::SAVE_ENTRY);
        foreach ((new \ReflectionClass(AnsiblePathRules::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC) as $message) {
            $this->assertIsString($message);
            $this->assertMentions('`' . $message . '`', $save, self::SAVE_ENTRY);
        }
        foreach (['`422`', '**Playbook**', '**Limit**', '**Source Path**', '`Clone failed: <message> Fix the source template first.`', '**Parse Inventory** (**Refresh** once it was parsed)', '**Fix:**', '`php yii ansible-path/check`'] as $needle) {
            $this->assertMentions($needle, $save, self::SAVE_ENTRY);
        }
        foreach (
            [
                '`' . AnsiblePathRules::HOME . '` (source path)',
                '`' . AnsiblePathRules::HOST_LIST . '` (source path)',
                'A source path that starts with `~` is refused; a `~` further on is part of a name (`inventories/~prod.yml`).',
                'one kept in a home directory on the runners (`~/…`) or a list of hosts typed as a source path (`web1,web2,`)'
                    . ' a static inventory or a file in the repository',
                self::MANUAL_PROJECT_FIX,
            ] as $needle
        ) {
            $this->assertMentions($needle, $save, self::SAVE_ENTRY);
        }
        $this->assertStringNotContainsString('which names a file in the repository, not a home directory', $save, 'A leading "~" is refused, not taken.');

        $project = $this->flat(self::TROUBLESHOOTING, self::PROJECT_ENTRY);
        foreach (
            [
                '`' . self::projectMissingLogLine() . '`',
                '`' . self::projectDirectoryMissingLogLine() . '`',
                '`claim_refusal: ' . JobClaimRefusedException::REASON_PROJECT_MISSING . '` and `project_id` (0 when the launch'
                    . ' record names none)',
                '`claim_refusal: ' . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING . '` and `project_id`',
                'none (null), empty (`\'\'`, what the project form stores for none) or only blanks',
                'For a project that is gone, give the job template another project on its edit form, then launch it again.',
                'For a manual project without a directory, ask an admin (`project.local-path`, see',
                '**Fix:**',
            ] as $needle
        ) {
            $this->assertMentions($needle, $project, self::PROJECT_ENTRY);
        }
        $manual = new Project();
        $manual->id = self::EXAMPLE_MANUAL_PROJECT[0];
        $manual->name = self::EXAMPLE_MANUAL_PROJECT[1];
        $directory = JobClaimRefusedException::projectDirectoryMissing($manual);
        $this->assertSame(self::projectDirectoryMissingLogLine(), $directory->getMessage(), 'The claim builds the line as the entry quotes it.');
        $this->assertSame(
            ['claim_refusal' => JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING, 'project_id' => self::EXAMPLE_MANUAL_PROJECT[0]],
            $directory->auditContext()
        );

        $launch = $this->flat(self::TROUBLESHOOTING, self::LAUNCH_ENTRY);
        foreach (
            [
                '`' . AnsiblePathRules::LIMIT_FILE . '`',
                '`' . sprintf(JobTemplateController::FLASH_LAUNCH_FAILED, AnsiblePathRules::LIMIT_FILE) . '`',
                '`error.fields.limit`',
                '`{"error": "<message>"}`',
                '`' . sprintf(JobController::RELAUNCH_FAILED, AnsiblePathRules::LIMIT_FILE) . '`',
                '**Fix:**',
            ] as $needle
        ) {
            $this->assertMentions($needle, $launch, self::LAUNCH_ENTRY);
        }
        $this->assertMentions('(#' . self::anchor(self::LAUNCH_ENTRY) . ')', $this->flat(self::TROUBLESHOOTING, self::OLDER_LIMIT_ENTRY), self::OLDER_LIMIT_ENTRY);

        $lint = $this->flat(self::TROUBLESHOOTING, self::LINT_ENTRY);
        foreach (
            [
                '`' . self::lintRefusal() . '`',
                '`' . sprintf(LintService::PLAYBOOK_OUTSIDE, SurveyDefinition::quote(self::EXAMPLE_SYMLINK_PLAYBOOK)) . '`',
                '`' . self::lintHomeRefusal() . '`',
                '`Playbook not found: <playbook>`',
                '**Fix:**',
            ] as $needle
        ) {
            $this->assertMentions($needle, $lint, self::LINT_ENTRY);
        }
        $this->assertStringStartsWith("Playbook not found: %s\n", LintService::PLAYBOOK_NOT_FOUND, 'The entry quotes the first line of PLAYBOOK_NOT_FOUND.');

        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach ([self::CLAIM_ENTRY, self::PROJECT_ENTRY, self::SAVE_ENTRY, self::LAUNCH_ENTRY, self::LINT_ENTRY] as $entry) {
            $this->assertMentions('(troubleshooting.md#' . self::anchor($entry) . ')', $section, 'the update notes');
        }
    }

    /**
     * The Jobs tag of the API spec names the new reasons of claim_refusal,
     * besides the older ones, which it keeps, and says that the job's
     * command names the source path with the job's directory.
     */
    public function testTheApiSpecNamesTheNewRefusals(): void
    {
        $spec = Yaml::parseFile($this->root() . '/web/openapi.yaml');
        $this->assertIsArray($spec);
        $jobs = array_values(array_filter(
            (array)($spec['tags'] ?? []),
            static fn (mixed $tag): bool => is_array($tag) && ($tag['name'] ?? null) === 'Jobs'
        ));
        $this->assertCount(1, $jobs);
        $this->assertIsArray($jobs[0]);
        $text = trim((string)preg_replace('/\s+/', ' ', (string)($jobs[0]['description'] ?? '')));

        foreach (
            [
                'A job whose playbook, limit or inventory source path leads out of the project fails the same way: `'
                    . JobClaimRefusedException::REASON_PLAYBOOK_REFUSED . '` for a playbook with a `..` segment or a'
                    . ' control character, `' . JobClaimRefusedException::REASON_INVENTORY_SOURCE_REFUSED . '` for the'
                    . ' source path of a file or dynamic inventory with a leading `/` or `~`, a `..` segment, a `$`, a `,` or a'
                    . ' control character, and `' . JobClaimRefusedException::REASON_LIMIT_REFUSED . '` for a limit with `@`',
                'The log of a `' . JobClaimRefusedException::REASON_LIMIT_REFUSED . '` job says to change the job template\'s'
                    . ' Limit when the job was launched without a limit of its own',
                'The `-i` of a file or dynamic inventory in `execution_command` names its source path joined onto the'
                    . ' job\'s directory, as the playbook is.',
                'A job whose project is gone, or whose launch record names none, fails the same way, with `'
                    . JobClaimRefusedException::REASON_PROJECT_MISSING . '`: give the job template another project first.',
                'A job of a manual project without a directory (none, empty or only blanks) fails the same way, with `'
                    . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING . '`: an administrator sets its directory first.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $text, 'the Jobs tag of web/openapi.yaml');
        }
        $this->assertStringNotContainsString('/tmp/ansilume/projects', $text, 'No job runs in /tmp/ansilume/projects.');
    }

    /**
     * runners.md names the new refusals of the claim where it names the
     * others, and CLAUDE.md, which guides the work on Ansilume, has the
     * rule as security rule 19 and the claim's refusals in its Ansible
     * execution rules.
     */
    public function testRunnersMdAndClaudeMdNameTheRules(): void
    {
        $runners = $this->flat('docs/runners.md', '## Network Requirements');
        $this->assertMentions(
            'or whose playbook, limit or inventory source path leads out of the project',
            $runners,
            'runners.md'
        );
        $this->assertMentions('[the update after 2.16.0](updating.md#' . self::SECTION_ANCHOR . ')', $runners, 'runners.md');
        $this->assertMentions(
            'The source path of a file or dynamic inventory reaches the runner joined onto the job\'s directory, as the'
                . ' playbook does; runners of every release run the command as they get it.',
            $runners,
            'runners.md'
        );
        $this->assertMentions('or whose project is gone or, when manual, has no directory', $runners, 'runners.md');
        $managers = $this->flat('docs/runners.md', RunnerManagementDocsContractTest::RUNNERS_SECTION);
        foreach (
            [
                'A runner is no boundary between the teams of its group. Ansible evaluates a job\'s extra vars on the runner:'
                    . ' those of a launch, of a trigger\'s body, of a schedule, survey answers and the job template\'s own.',
                'So whoever may launch a job template of the group, hold its trigger token or change an inventory its jobs'
                    . ' use reaches the runner\'s files and runs commands there',
                'close only the three values Ansible reads as paths: a documented limit.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $managers, 'runners.md, on who manages runners,');
        }
        $this->assertMentions(
            'So can a job\'s extra vars and the variables of its static inventory, which Ansible evaluates on the runner',
            $this->flat('docs/runners.md', '## Security Considerations'),
            'runners.md, on shared runners,'
        );

        $rule = $this->securityRule(19);
        foreach (
            [
                '`AnsiblePathRules`',
                '`AnsiblePathValidator`',
                'the playbook of a job template',
                'the source path of a file or dynamic inventory',
                'the limit of a job template or a launch',
                'on save (`AnsiblePathValidator`',
                'at the claim',
                'in lint',
                'in Parse Inventory',
                'New code that hands such a value to Ansible checks it there.',
                '`php yii ansible-path/check`',
                'a documented limit',
                'a leading `/`, a leading `~`, a `..` segment, a `$`, a `,`',
                '(`AnsiblePathRules::HOME`, `HOST_LIST`)',
                'The rules close only these three values: Ansible evaluates extra vars on the runner (those of a launch, a'
                    . ' trigger\'s body, a schedule, survey answers and the job template\'s own), and the variables of a static'
                    . ' inventory',
                'the rules do not keep whoever may launch a job template, hold its trigger token or change an inventory away'
                    . ' from the runner\'s files',
                'A runner is no boundary between the teams of its group: a documented limit',
            ] as $needle
        ) {
            $this->assertMentions($needle, $rule, 'security rule 19 of CLAUDE.md');
        }
        $this->assertStringNotContainsString('so Ansible never expands a leading `~`', $rule, 'A leading "~" is refused, not joined.');

        $execution = $this->flat('CLAUDE.md', '## Ansible Execution Rules');
        foreach (
            [
                JobClaimRefusedException::REASON_PLAYBOOK_REFUSED,
                JobClaimRefusedException::REASON_INVENTORY_SOURCE_REFUSED,
                JobClaimRefusedException::REASON_LIMIT_REFUSED,
            ] as $reason
        ) {
            $this->assertMentions('`' . $reason . '`', $execution, 'the Ansible execution rules of CLAUDE.md');
        }
        foreach (
            [
                '`' . JobClaimRefusedException::REASON_PROJECT_MISSING . '`',
                '`' . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING . '`',
                '`JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED`',
                'a manual project\'s job in its directory, and no job in a directory of the claim\'s choosing',
            ] as $needle
        ) {
            $this->assertMentions($needle, $execution, 'the Ansible execution rules of CLAUDE.md');
        }
        $this->assertStringNotContainsString('NO_PROJECT_PATH', $execution, 'The constant is gone.');
        $this->assertMentions(
            'the claim payload a runner receives stays the same. It keeps its keys; only the value of `inventory_path`'
                . ' and the command\'s `-i` changed: the source path of a file or dynamic inventory reaches the runner'
                . ' joined onto the job\'s directory, as the playbook does (`playbook_path`).',
            $execution,
            'the Ansible execution rules of CLAUDE.md'
        );
    }

    /**
     * The claim's log line of the example job template's playbook.
     */
    private static function playbookLogLine(): string
    {
        return sprintf(
            JobClaimRefusedException::PLAYBOOK_REFUSED,
            SurveyDefinition::quote(self::EXAMPLE_PLAYBOOK),
            AnsiblePathRules::PARENT_SEGMENT
        );
    }

    /**
     * The claim's log line of the example inventory's source path.
     */
    private static function inventoryLogLine(): string
    {
        return sprintf(
            JobClaimRefusedException::INVENTORY_SOURCE_REFUSED,
            self::EXAMPLE_INVENTORY[0],
            SurveyDefinition::quote(self::EXAMPLE_INVENTORY[1]),
            AnsiblePathRules::ABSOLUTE
        );
    }

    /**
     * The claim's log line of the example limit, which it quotes.
     */
    private static function limitLogLine(): string
    {
        return sprintf(
            JobClaimRefusedException::LIMIT_REFUSED,
            SurveyDefinition::quote(self::EXAMPLE_LIMIT),
            AnsiblePathRules::LIMIT_FILE
        );
    }

    /**
     * The claim's log line of the example limit of a job template, for a job
     * launched without a limit of its own.
     */
    private static function templateLimitLogLine(): string
    {
        return sprintf(
            JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED,
            SurveyDefinition::quote(self::EXAMPLE_LIMIT),
            AnsiblePathRules::LIMIT_FILE
        );
    }

    /**
     * The claim's log line of a job of the example project that is gone.
     */
    private static function projectMissingLogLine(): string
    {
        return sprintf(JobClaimRefusedException::PROJECT_MISSING, self::EXAMPLE_GONE_PROJECT);
    }

    /**
     * The claim's log line of a job of the example manual project without a
     * directory.
     */
    private static function projectDirectoryMissingLogLine(): string
    {
        return sprintf(
            JobClaimRefusedException::PROJECT_DIRECTORY_MISSING,
            self::EXAMPLE_MANUAL_PROJECT[0],
            SurveyDefinition::quote(self::EXAMPLE_MANUAL_PROJECT[1])
        );
    }

    /**
     * A line of the check's output for the example inventory $inventory.
     *
     * @param array{0: int, 1: string, 2: string} $inventory the ID, the name and the source path
     */
    private static function inventoryCheckLine(array $inventory, string $why): string
    {
        return sprintf(
            AnsiblePathController::CHECK_INVENTORY,
            $inventory[0],
            SurveyDefinition::quote($inventory[1]),
            SurveyDefinition::quote($inventory[2]),
            $why
        );
    }

    /**
     * What lint stores for the example playbook, which the claim refuses.
     */
    private static function lintRefusal(): string
    {
        return sprintf(LintService::PLAYBOOK_REFUSED, SurveyDefinition::quote(self::EXAMPLE_PLAYBOOK), AnsiblePathRules::PARENT_SEGMENT);
    }

    /**
     * What lint stores for the example playbook whose path in the checkout
     * starts with "~": the playbook and that path, here the same.
     */
    private static function lintHomeRefusal(): string
    {
        $quoted = SurveyDefinition::quote(self::EXAMPLE_HOME_PLAYBOOK);

        return sprintf(LintService::PLAYBOOK_HOME, $quoted, $quoted);
    }

    /**
     * A line of the check's output for the job template $template.
     *
     * @param array{0: int, 1: string} $template the ID and the name
     */
    private static function checkLine(array $template, string $field, string $value, string $why): string
    {
        return sprintf(
            AnsiblePathController::CHECK_TEMPLATE,
            $template[0],
            SurveyDefinition::quote($template[1]),
            $field,
            SurveyDefinition::quote($value),
            $why
        );
    }

    /**
     * The rule $number of CLAUDE.md's security requirements, on one line.
     */
    private function securityRule(int $number): string
    {
        foreach ($this->units('CLAUDE.md', '## Security Requirements') as $unit) {
            if (str_starts_with($unit, $number . '. ')) {
                return $unit;
            }
        }
        $this->fail("CLAUDE.md has no security rule {$number}.");
    }

    /**
     * The anchor GitHub gives a heading.
     */
    private static function anchor(string $heading): string
    {
        return str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim($heading, '# '))));
    }
}
