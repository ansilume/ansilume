<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\components\JobCommit;
use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFileDisplay;
use app\components\ProjectFileLink;
use app\components\VaultValueMasker;
use app\components\vault\AnsibleCfgVaultReader;
use app\components\vault\VaultFindings;
use app\controllers\ProjectFileController;
use app\models\AuditLog;
use app\models\Project;
use app\services\JobClaimRefusedException;
use app\services\JobRevision;
use app\services\LocalPathPolicy;
use app\services\ProjectFileReader;
use app\services\RoleGrantPolicy;
use app\services\UserChangePolicy;
use PHPUnit\Framework\TestCase;

/**
 * Contract: the update notes of the release after 2.15.3 (docs/updating.md)
 * say what the project file reader, a job's commit and the rule for the
 * directories of manual projects change, in the words of the code: both
 * permissions with the roles the migration grants them to, every outcome of
 * the reader with its HTTP status and each reason as ProjectFile words it,
 * what the page shows and what it never does, the audit action, the API,
 * the known limits, the commit of a job with what the job page says, what
 * operators lose, the messages of the directory rule and of the claim, how
 * an admin finds the manual projects to fix, the migrations and the way
 * back; the rollback, runners.md, troubleshooting.md, README.md and
 * CLAUDE.md say the same. Messages are built from their constants, never
 * copied; the limits from the classes that enforce them.
 * ManualProjectDirectoriesQueryDocsContractTest runs the section's query.
 */
final class ProjectFilesUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.15.3 or older: project files, a job\'s commit, manual project directories';

    private const SECTION_ANCHOR = 'after-updating-from-2153-or-older-project-files-a-jobs-commit-manual-project-directories';

    private const UPDATING = 'docs/updating.md';

    private const TROUBLESHOOTING = 'docs/troubleshooting.md';

    /** The troubleshooting entry of a refused directory. */
    private const DIRECTORY_ENTRY = '## Saving a manual project is refused: the directory belongs to other projects';

    /** The troubleshooting entry of the disabled directory field. */
    private const REFUSED_ENTRY = '## The Local Path of a manual project is disabled: only administrators set it';

    /** The troubleshooting entry of the claim refusal. */
    private const CLAIM_ENTRY = '## Job aborted before execution: the directory of the manual project is refused';

    /** The troubleshooting entry of cfg_unreadable. */
    private const CFG_ENTRY = '## Reading a project file: the repository\'s ansible.cfg cannot be read';

    /** The migrations of the release, which `migrate/down 2` reverts, newest first. */
    private const MIGRATIONS = [
        'm000097_000000_add_job_scm_revision',
        'm000096_000000_add_project_file_permissions',
    ];

    /** The size of the too-large file the section's table names. */
    private const EXAMPLE_SIZE = 600000;

    /** The ID and the quoted name of the manual project in the section's claim refusal. */
    private const EXAMPLE_PROJECT = [12, '"web"'];

    /**
     * The reason constants of ProjectFile for each refusal outcome, as the
     * section's table names them, in its order.
     */
    private const REASONS = [
        ProjectFile::OUTCOME_INVALID_PATH => ['PATH_NOT_TEXT', 'PATH_EMPTY', 'PATH_TOO_LONG', 'PATH_CONTROL_CHARACTER', 'PATH_PARENT_SEGMENT'],
        ProjectFile::OUTCOME_HIDDEN_PATH => ['HIDDEN_NAME'],
        ProjectFile::OUTCOME_OUTSIDE => ['LEAVES_CHECKOUT'],
        ProjectFile::OUTCOME_PASSWORD_SOURCE => ['PASSWORD_SOURCE'],
        ProjectFile::OUTCOME_NOT_FOUND => ['FILE_NOT_FOUND'],
        ProjectFile::OUTCOME_UNREADABLE => ['FILE_UNREADABLE'],
        ProjectFile::OUTCOME_NOT_A_FILE => ['NOT_REGULAR_FILE'],
        ProjectFile::OUTCOME_TOO_LARGE => ['FILE_TOO_LARGE'],
        ProjectFile::OUTCOME_BINARY => ['BINARY_FILE'],
        ProjectFile::OUTCOME_NOT_SYNCED => ['MANUAL_PROJECT', 'NO_CHECKOUT'],
        ProjectFile::OUTCOME_SYNCING => ['SYNC_RUNNING', 'CHECKOUT_CHANGED'],
        ProjectFile::OUTCOME_CFG_UNREADABLE => ['CFG_UNREADABLE'],
    ];

    /**
     * The section follows the one of the release after 2.16.0, the one of
     * the update to PHP 8.5.13 follows it, and the rollback links to it
     * under the anchor GitHub gives its heading. A failed build of the
     * manual source update goes back to the release it updated from, 2.15.3
     * among them.
     */
    public function testTheSectionFollowsTheReleaseAfter2160(): void
    {
        $this->assertUpdateSectionBetween(AnsiblePathsUpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, Php8513UpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, self::anchor(self::UPDATE_SECTION), 'The anchor GitHub gives the heading.');
        $this->assertMentions('(#' . self::SECTION_ANCHOR . ')', $this->flat(self::UPDATING, '## Rollback'), 'the rollback');

        $this->assertMentions(
            '`git checkout v2.15.3` from 2.15.3, `git checkout v2.15.1` from 2.15.1,',
            $this->flat(self::UPDATING, '## Manual update — source (git)'),
            'the manual source update: the release this section updates from'
        );
    }

    /**
     * Both permissions, with the description and the roles the migration
     * grants them to, as the classes that check them name them; viewers do
     * not read files, custom roles get neither.
     */
    public function testTheSectionNamesBothPermissionsAndTheirRoles(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $permissions = self::migration()::PERMISSIONS;

        $this->assertSame([ProjectFileLink::PERMISSION, LocalPathPolicy::PERMISSION], array_keys($permissions));
        $this->assertSame(['operator', 'admin'], $permissions[ProjectFileLink::PERMISSION]['roles']);
        $this->assertSame(['admin'], $permissions[LocalPathPolicy::PERMISSION]['roles']);
        foreach (
            [
                'Reading needs the new permission `' . ProjectFileLink::PERMISSION . '` ("'
                    . $permissions[ProjectFileLink::PERMISSION]['description'] . '"), which the update grants to operator'
                    . ' and admin, not to viewer, the default role of every signed-in user',
                'need the new permission `' . LocalPathPolicy::PERMISSION . '` ("'
                    . $permissions[LocalPathPolicy::PERMISSION]['description'] . '"), which the update grants to admin only.',
                '`403` with `' . ProjectFileController::NO_ACCESS . '` on the page and `Forbidden.` from the API.',
                '**Custom roles.** The update grants `' . ProjectFileLink::PERMISSION . '` to operator and admin and `'
                    . LocalPathPolicy::PERMISSION . '` to admin, and changes no other role.',
                'A custom role that holds `project.create` or `project.update` no longer creates manual projects or sets'
                    . ' their directories',
                'A custom role whose users should read the files of projects needs `' . ProjectFileLink::PERMISSION . '`.',
                'A role that contains the operator role reads files too.',
                'A custom role that held every permission of the operator role without containing it, such as a help'
                    . ' desk\'s that manages operators, can no longer assign `operator` (`'
                    . sprintf(RoleGrantPolicy::ROLE_REFUSED, 'operator') . '`) or change or delete the users who hold it (`'
                    . UserChangePolicy::CHANGE_REFUSED . '`) until an admin adds `' . ProjectFileLink::PERMISSION . '` to it,'
                    . ' which also lets its users read the files of the projects they see.',
                '**Admins:** a custom role that assigns the operator role, or changes the users who hold it, without'
                    . ' containing it needs `' . ProjectFileLink::PERMISSION . '` to keep doing so (see **Custom roles**).',
                '**Admins:** check the repositories of git projects for plaintext secrets before the update: afterwards'
                    . ' operators read every file of the projects they see (see **Known limits of the reader**).',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
    }

    /**
     * Every outcome of the reader has its row with the HTTP status it is
     * answered with, and every reason of ProjectFile is quoted in the row of
     * its outcome as ProjectFile words it, with the limits filled in. A new
     * outcome or reason fails here until the section names it.
     */
    public function testTheSectionNamesEveryRefusalWithItsStatusAndItsReason(): void
    {
        $outcomes = array_values(array_filter(
            (new \ReflectionClass(ProjectFile::class))->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'OUTCOME_'),
            ARRAY_FILTER_USE_KEY
        ));
        $refusals = array_values(array_diff($outcomes, [ProjectFile::OUTCOME_SHOWN, ProjectFile::OUTCOME_VAULT_FILE]));
        sort($refusals);
        $documented = array_keys(self::REASONS);
        sort($documented);
        $this->assertSame($refusals, $documented, 'The table has a row for every refusal of ProjectFile.');

        $reasons = array_merge(['WHOLE_FILE_VAULT'], ...array_values(self::REASONS));
        $this->assertEqualsCanonicalizing(self::reasonConstants(), $reasons, 'Every reason of ProjectFile is quoted.');

        $rows = array_values(array_filter(
            $this->units(self::UPDATING, self::UPDATE_SECTION),
            static fn (string $unit): bool => str_starts_with($unit, '| `')
        ));
        $this->assertSame(
            array_keys(self::REASONS),
            array_map(static fn (string $row): string => (string)preg_replace('/^\| `([a-z_]+)`.*$/', '$1', $row), $rows),
            'The rows of the table, in its order.'
        );
        $rows = array_combine(array_keys(self::REASONS), $rows);
        foreach ($rows as $outcome => $row) {
            $this->assertStringStartsWith(
                '| `' . $outcome . '` | ' . ProjectFile::STATUSES[$outcome] . ' | ',
                $row,
                "The row of {$outcome} names its status."
            );
            foreach (self::REASONS[$outcome] as $name) {
                $this->assertMentions('`' . self::reason($name) . '`', $row, "the row of {$outcome}");
            }
        }
        $passwordRow = $rows[ProjectFile::OUTCOME_PASSWORD_SOURCE];
        $names = (new \ReflectionClassConstant(VaultFindings::class, 'PASSWORD_FILE_NAMES'))->getValue();
        $this->assertIsArray($names);
        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            $this->assertIsString($name);
            $this->assertMentions('`' . $name . '`', $passwordRow, 'the row of password_source');
        }
        $this->assertMentions('the `vault_password_file` and every source of `vault_identity_list` of the root `ansible.cfg`, files and scripts', $passwordRow, 'the row of password_source');
        $this->assertMentions('`.git/config` holds the remote URL with its credentials', $rows[ProjectFile::OUTCOME_HIDDEN_PATH], 'the row of hidden_path');
        $this->assertMentions(
            'a symlinked file is shown when it leads to a file inside the checkout whose path there has no segment that'
                . ' starts with `.` (else `' . ProjectFile::OUTCOME_HIDDEN_PATH . '`)',
            $rows[ProjectFile::OUTCOME_OUTSIDE],
            'the row of outside'
        );
        $this->assertMentions('also a file in a directory it may list but not enter, which the listing marks unreadable', $rows[ProjectFile::OUTCOME_UNREADABLE], 'the row of unreadable');
        $this->assertMentions('also before the first sync of a git project, whatever directory is at its path', $rows[ProjectFile::OUTCOME_NOT_SYNCED], 'the row of not_synced');
    }

    /**
     * What the page shows, in the words of the page: the version sentence,
     * the masking of vault values, the highlighting limits, an empty file;
     * that it never decrypts or runs anything, has no editor or download and
     * does not sync when it opens; the audit action of every read, and the
     * API.
     */
    public function testTheSectionSaysWhatTheReaderShowsAndWhatItNeverDoes(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $cfgLimit = (new \ReflectionClassConstant(AnsibleCfgVaultReader::class, 'MAX_BYTES'))->getValue();
        $this->assertIsInt($cfgLimit);

        foreach (
            [
                '`/project-file/view?id=<project>&path=<file>`',
                'Git stays the only way to change a file: there is no editor and no download.',
                'The page shows the server\'s copy from the last sync and does not sync when it opens; a user who may'
                    . ' sync the project (`project.update` and operator access to it) gets a **Sync** button.',
                '`' . sprintf(ProjectFileController::VERSION_NOTE, '<branch>') . '`',
                'Manual projects are not read in this release: `' . ProjectFile::MANUAL_PROJECT . '`',
                'The file as the checkout holds it, never decrypted; the reader runs nothing either:',
                'a whole-file vault as an **Ansible Vault** badge with `' . ProjectFile::WHOLE_FILE_VAULT . '` and no content',
                'each inline vault value as `' . VaultValueMasker::MARKER . '` on its first line',
                'a `!vault |` or `!vault >` block, and every other `$ANSIBLE_VAULT;` envelope at the start of a value, in a'
                    . ' single- or double-quoted value (YAML or JSON, `{"__ansible_vault": "$ANSIBLE_VAULT;…"}` included, in'
                    . ' flow mappings and sequences too) up to its closing quote, and in a plain value, such as after the'
                    . ' verbatim tag `!<!vault> |`, to the end of its line with the lines of hex digits after it; a mention'
                    . ' of `ANSIBLE_VAULT` without the envelope stays',
                'so that every line keeps its number, under a note such as `'
                    . sprintf(ProjectFileController::MASKED_VALUES, 2, VaultValueMasker::MARKER) . '`',
                'the credentials of URLs (`https://user:token@git.example.com/...`) redacted',
                'a file of more than ' . ProjectFileDisplay::HIGHLIGHT_MAX_BYTES . ' bytes or '
                    . ProjectFileDisplay::HIGHLIGHT_MAX_LINES . ' lines is shown without, with `'
                    . sprintf(ProjectFileController::HIGHLIGHT_SKIPPED, ProjectFileDisplay::HIGHLIGHT_MAX_BYTES, ProjectFileDisplay::HIGHLIGHT_MAX_LINES) . '`',
                'An empty file shows `' . ProjectFileController::EMPTY_FILE . '`',
                'a file larger than ' . $cfgLimit . ' bytes or one the web server\'s user may not read',
                'writes one `' . AuditLog::ACTION_PROJECT_FILE_READ . '` audit entry, refusals included: the project,'
                    . ' the user, the path, the commit, the size, the outcome and `via` (`' . ProjectFileReader::VIA_WEB
                    . '` or `' . ProjectFileReader::VIA_API . '`), never the content.',
                '`GET /api/v1/projects/{id}/files` (`project.view` and view access to the project, as the project page; not audited)',
                '`GET /api/v1/projects/{id}/files/content?path=<file>` (`' . ProjectFileLink::PERMISSION . '` and view access)',
                '`{"error": {"message": "<reason>", "outcome": "<outcome>"}}`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
        $this->assertMentions(
            '(troubleshooting.md#' . self::anchor(self::CFG_ENTRY) . ')',
            $section,
            'the update notes, on cfg_unreadable'
        );
    }

    /**
     * The known limits: plaintext secrets are shown as committed, the page
     * shows the server's copy, and a double swap between the reader's two
     * checks stays possible without openat()/O_NOFOLLOW; data a manual
     * project read before the update stays until it is read again; and the
     * rule cannot see a runner's filesystem.
     */
    public function testTheSectionNamesTheKnownLimits(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'Plaintext secrets committed to a repository are shown as they are committed',
                'They belong in Ansible Vault: encrypt them, and change a secret that was committed in plaintext, as'
                    . ' the repository\'s history keeps it.',
                'A job fetches the head of the branch when it starts, which can be newer',
                'and refuses it with `' . ProjectFile::CHECKOUT_CHANGED . '`',
                'A sync that swaps it and swaps it back between those two checks remains possible: PHP offers no'
                    . ' `openat()` or `O_NOFOLLOW` that would close the gap.',
                'The rule cannot see a runner\'s own filesystem: a manual project\'s directory that is a symlink into a'
                    . ' checkout only on a runner, where the server cannot follow it, is not refused there.',
                'What such a project read before the update stays where it was stored: the hosts that Parse Inventory'
                    . ' stored for its file inventories, its vault entries, and the lint output of the project and its'
                    . ' job templates.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
    }

    /**
     * Who sets a manual project's directory now, what operators lose, the
     * rule for everyone with both messages, where it is checked, the claim
     * refusal with its log line and audit code, the directory of a git
     * project's job, and how an admin finds and fixes the projects.
     */
    public function testTheSectionSaysWhatChangesForTheDirectoriesOfManualProjects(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $claim = JobClaimRefusedException::projectDirectoryRefused(self::exampleProject(), ProjectCheckout::OTHER_CHECKOUT);
        $this->assertSame(['claim_refusal' => JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED, 'project_id' => self::EXAMPLE_PROJECT[0]], $claim->auditContext());

        foreach (
            [
                'Setting or changing the directory of a manual project, making a project manual (a new manual project'
                    . ' included) and changing the `local_path` of a git project need the new permission',
                'Operators no longer create manual projects.',
                'the **Local Path** field is disabled for them, with the hint `' . LocalPathPolicy::REFUSED . '`, and'
                    . ' their save keeps the stored directory; the **Type** of the form offers them no **Manual (no SCM)**,'
                    . ' except on the edit form of a manual project.',
                'the API answers `403` with it to `POST /api/v1/projects` of a manual project and to a `PUT` that makes a'
                    . ' project manual; nothing is saved',
                'For everyone, admins included, a manual project\'s directory may not lie inside the checkout of another'
                    . ' project (`' . ProjectCheckout::OTHER_CHECKOUT . '`)',
                '(`' . ProjectCheckout::HOLDS_CHECKOUTS . '`)',
                'such as `runtime`, `@runtime` or `/var/www`',
                '(`' . ProjectCheckout::OTHER_CHECKOUT . '`), which is `runtime/projects/<ID>` of another project',
                'A directory in `runtime/projects` whose name is no number, such as `runtime/projects/playbooks`, is no'
                    . ' checkout and is allowed.',
                'copy the files it should hold to a directory outside `runtime/projects/<ID>` of another project, mounted'
                    . ' into the app and the queue-worker or kept in `runtime/projects` under a name that is no number',
                'a directory in the checkout of another project is refused by its name even where the server does not have'
                    . ' it, as a runner may.',
                'It is checked on every save, as the error of the **Local Path** field or the `422` of'
                    . ' `PUT /api/v1/projects/{id}`, and whenever the directory is read: the project page says it instead'
                    . ' of listing files, and Parse Inventory, lint and the vault scan say it instead of reading',
                '`' . $claim->getMessage() . '`',
                'its `job.finished` audit entry records `claim_refusal: '
                    . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED . '` and `project_id`',
                'A job of a git project runs in the project\'s checkout (`runtime/projects/<id>`), whatever `local_path`'
                    . ' the project had stored, before its first sync too: up to 2.15.3 such a job ran in'
                    . ' `/tmp/ansilume/projects`',
                '-- Manual projects with their directories',
                'Give such a project a directory of its own',
                'Click **Refresh** (Parse Inventory) on each of its file inventories, **Rescan** and **Run Lint** on the'
                    . ' project page, and **Run Lint** on each of its job templates (or save each): each stores the refusal'
                    . ' in place of what it read.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
    }

    /**
     * A job's commit: what the runner reports, what the job page says with
     * its messages, the API fields, when a job has none, the requeue, and
     * that runners of older releases keep working without; runners.md says
     * the same.
     */
    public function testTheSectionAndRunnersMdSayWhatAJobsCommitIs(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'A runner of this release reads the commit of its checkout of a git project after its sync and reports it'
                    . ' with the job\'s completion (`' . JobRevision::FIELD . '`), also when the job fails after the sync.',
                '`' . JobCommit::SERVER_SAME . '`',
                '`' . sprintf(JobCommit::SERVER_DIFFERS, '<commit>') . '`',
                '(**' . JobCommit::VIEW_PLAYBOOK . '**)',
                'Every job of the API has `' . JobRevision::FIELD . '`',
                'one job, not the list, adds `playbook`, `project_id` (null for a caller who may not see it) and'
                    . ' `server_commit`',
                'A job has no commit when it ran before the update, in a manual project, on a runner of an older'
                    . ' release, or when its sync failed',
                'A job put back in the queue (`JOB_RECLAIM_MODE=requeue`) loses the commit of its stuck run.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }

        $runners = $this->flat('docs/runners.md', '## Network Requirements');
        foreach (
            [
                'the commit its checkout of a git project was at after its sync (`' . JobRevision::FIELD . '`)',
                'Runners of 2.15.3 and older report none and keep working: their jobs show no commit until you update them.',
                'A server of 2.15.3 or older ignores the field.',
                'or whose manual project\'s directory lies inside the checkout of another project or holds the checkouts'
                    . ' of all projects',
            ] as $needle
        ) {
            $this->assertMentions($needle, $runners, 'runners.md');
        }
    }

    /**
     * The migrations of the release and the way back: revert both with this
     * release before 2.15.3 starts, what that drops, how 2.15.3 treats a
     * runner of this release, what going back brings back, and the counts
     * for going back further. The rollback says the same. The notes are
     * history: that 2.15.3 ignores scm_revision was read from its tag (its
     * actionComplete() reads only exit_code, has_changes and timed_out of
     * the body); here the test pins that this release's completion is where
     * the field is read.
     */
    public function testTheSectionAndTheRollbackSayHowToGoBack(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $root = dirname(__DIR__, 3);
        $ofTheRelease = array_map(
            static fn (string $file): string => basename($file, '.php'),
            array_filter(
                glob($root . '/migrations/m0000*.php') ?: [],
                static fn (string $file): bool => strcmp(basename($file), 'm000096') >= 0 && strcmp(basename($file), 'm000098') < 0
            )
        );
        rsort($ofTheRelease);
        $this->assertSame(self::MIGRATIONS, $ofTheRelease, '`migrate/down 2` reverts every migration of the release.');

        foreach (
            [
                '`' . self::MIGRATIONS[1] . '`: the permissions `' . ProjectFileLink::PERMISSION . '` and `'
                    . LocalPathPolicy::PERMISSION . '`, with their grants.',
                '`' . self::MIGRATIONS[0] . '`: the column `' . JobRevision::FIELD . '` of `job` (`VARCHAR(64)`, null)',
                '**Going back.** To go back to 2.15.3, first revert the migrations of this release, with this release'
                    . ' and before you start 2.15.3: once it runs it cannot revert them, as it has not their code.'
                    . ' `migrate/down 2` reverts `m000097` and `m000096`:',
                'docker compose exec -u www-data app php yii migrate/down 2 --interactive=0',
                'It drops the commits that jobs recorded and removes both permissions with their grants, from custom'
                    . ' roles too: updating again grants `' . ProjectFileLink::PERMISSION . '` to operator and admin and `'
                    . LocalPathPolicy::PERMISSION . '` to admin only.',
                'Runners of this release keep working with 2.15.3: it ignores the `' . JobRevision::FIELD . '` of their'
                    . ' completions and completes the job as before.',
                'Going back also brings back what this release fixes: operators set the directories of manual projects'
                    . ' again',
                'Going back to 2.15.1 needs the same `migrate/down 2`.',
                '`migrate/down 7` with this release reverts these two migrations, `m000095` and the four of 2.15.0, as'
                    . ' going back to 2.14.0 needs, and `migrate/down 8` `m000090` too, as going back to 2.13.1 or older'
                    . ' needs',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes, on going back');
        }

        $completion = $this->between(
            (string)file_get_contents($root . '/controllers/api/runner/JobsController.php'),
            'public function actionComplete(',
            'public function actionTasks('
        );
        $this->assertStringContainsString(
            'JobRevision::record(',
            $completion,
            'This release stores the commit with the completion of a job.'
        );

        $rollback = $this->flat(self::UPDATING, '## Rollback');
        $this->assertMentions(
            'To roll back from the update after 2.15.3 (the reader of project files, a job\'s commit and the directories'
                . ' of manual projects; the migrations `m000096` and `m000097`), revert its migrations with that release'
                . ' before you start 2.15.3: `migrate/down 2` reverts `m000097` and `m000096`, which 2.15.3 cannot revert'
                . ' once it runs.',
            $rollback,
            '## Rollback'
        );
        $this->assertMentions(
            '`migrate/down 7` there reverts `m000095` and the four migrations of 2.15.0 as well, as going back to 2.14.0'
                . ' needs, and `migrate/down 8` `m000090` too, as going back to 2.13.1 or older needs.',
            $rollback,
            '## Rollback'
        );
        $this->assertMentions('2.15.3 lets operators set the directories of manual projects again: pin it only for as long as you must.', $rollback, '## Rollback');
    }

    /**
     * troubleshooting.md has an entry for each message of the change that an
     * operator meets, quoting it from its constant, and each says what to
     * do; the update notes link to them.
     */
    public function testTroubleshootingHasAnEntryForEachMessage(): void
    {
        $directory = $this->flat(self::TROUBLESHOOTING, self::DIRECTORY_ENTRY);
        foreach (
            [
                '`' . ProjectCheckout::OTHER_CHECKOUT . '`',
                '`' . ProjectCheckout::HOLDS_CHECKOUTS . '`',
                '`422`',
                '**Fix:**',
                '(`runtime/projects/<ID>` of another project)',
                'A directory in `runtime/projects` whose name is no number, such as `runtime/projects/playbooks`, is no'
                    . ' checkout and is allowed.',
                '**Run Lint** on each of its job templates (or save each)',
            ] as $needle
        ) {
            $this->assertMentions($needle, $directory, self::DIRECTORY_ENTRY);
        }
        $older = $this->flat(self::TROUBLESHOOTING, '## Project page: the web server cannot read paths');
        $this->assertMentions('A manual project\'s directory is a directory on the server that an admin chose, outside the checkouts of other projects', $older, 'the older entry of the project page');
        $this->assertMentions('(#' . self::anchor(self::DIRECTORY_ENTRY) . ')', $older, 'the older entry of the project page');
        $this->assertMentions(
            'a manual project\'s directory may not lie inside `runtime/projects/<ID>` of another project',
            $this->flat('docs/deployment.md', '## Architecture'),
            'deployment.md, Architecture'
        );
        $refused = $this->flat(self::TROUBLESHOOTING, self::REFUSED_ENTRY);
        foreach (['`' . LocalPathPolicy::REFUSED . '`', '`' . LocalPathPolicy::PERMISSION . '`', '`403`', '**Fix:**', 'offers no **Manual (no SCM)**, except on the edit form of a manual project'] as $needle) {
            $this->assertMentions($needle, $refused, self::REFUSED_ENTRY);
        }
        $claim = $this->flat(self::TROUBLESHOOTING, self::CLAIM_ENTRY);
        $message = JobClaimRefusedException::projectDirectoryRefused(self::exampleProject(), ProjectCheckout::HOLDS_CHECKOUTS)->getMessage();
        foreach (['`' . $message . '`', '`claim_refusal: ' . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED . '`', '**Fix:**'] as $needle) {
            $this->assertMentions($needle, $claim, self::CLAIM_ENTRY);
        }
        $cfg = $this->flat(self::TROUBLESHOOTING, self::CFG_ENTRY);
        foreach (['`' . ProjectFile::CFG_UNREADABLE . '`', '`' . ProjectFile::OUTCOME_CFG_UNREADABLE . '`', '`' . ProjectFile::STATUSES[ProjectFile::OUTCOME_CFG_UNREADABLE] . '`', '**Fix:**'] as $needle) {
            $this->assertMentions($needle, $cfg, self::CFG_ENTRY);
        }

        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach ([self::DIRECTORY_ENTRY, self::REFUSED_ENTRY, self::CLAIM_ENTRY] as $entry) {
            $this->assertMentions('(troubleshooting.md#' . self::anchor($entry) . ')', $section, 'the update notes');
        }
    }

    /**
     * README.md names the reader and the commit, and CLAUDE.md, which
     * guides the work on Ansilume, names the reader, the commit, the column,
     * both permissions, the directory rule and the claim refusal where its
     * other rules of the kind are.
     */
    public function testTheReadmeAndClaudeMdNameTheChange(): void
    {
        $readme = $this->flat('README.md', '### Inventory, projects & credentials');
        $this->assertMentions('**Project files in the browser**', $readme, 'README.md');
        $this->assertMentions('each job records the commit it ran', $readme, 'README.md');

        $this->assertMentions(
            'only admins set the server directory of a manual project (`' . LocalPathPolicy::PERMISSION . '`), which never lies'
                . ' inside another project\'s checkout; reading project files needs `' . ProjectFileLink::PERMISSION . '`'
                . ' (operators and admins, not viewers) and view access to the project, and every read is audited',
            $this->flat('README.md', '## Security'),
            'the security notes of README.md'
        );

        $state = $this->flat('CLAUDE.md', '## Current State');
        $this->assertMentions('`ProjectFileReader`', $state, 'the current state of CLAUDE.md');
        $this->assertMentions(
            '(`ProjectFileReader`: the page `project-file/view` and `GET /api/v1/projects/{id}/files/content`;'
                . ' `GET /api/v1/projects/{id}/files` lists what the project page lists, `ProjectFilesListing`)',
            $state,
            'the current state of CLAUDE.md'
        );
        $roadmap = $this->flat('CLAUDE.md', '## Roadmap Focus');
        $this->assertMentions('13. ~~**Project files, a job\'s commit, manual project directories**~~', $roadmap, 'the roadmap of CLAUDE.md');
        $this->assertMentions('the local path is admin-only since `LocalPathPolicy`', $roadmap, 'the roadmap of CLAUDE.md');
        $this->assertStringNotContainsString('SCM credential, local path,', $roadmap, 'the local path is no lock still to come');
        $this->assertMentions('`job.scm_revision`', $state, 'the current state of CLAUDE.md');

        $language = $this->flat('CLAUDE.md', '## Domain Language');
        $this->assertMentions('- **Project File**', $language, 'the domain language of CLAUDE.md');
        $this->assertMentions('- **Commit** (of a job, `job.scm_revision`)', $language, 'the domain language of CLAUDE.md');

        $this->assertMentions('`scm_revision`', $this->between($this->flat('CLAUDE.md', '## Data Model'), '- `job` ', '- `job_log`'), 'the data model of CLAUDE.md');

        $security = $this->flat('CLAUDE.md', '## Security Requirements');
        foreach (
            [
                '`' . ProjectFileLink::PERMISSION . '`',
                '`' . LocalPathPolicy::PERMISSION . '`',
                'never decrypts or runs anything',
                '`ProjectCheckout::OTHER_CHECKOUT`',
                '`HOLDS_CHECKOUTS`',
                'shows plaintext secrets as committed',
                'every other `$ANSIBLE_VAULT;` envelope at the start of a quoted or plain value, `VaultEnvelopeMasker`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $security, 'the security requirements of CLAUDE.md');
        }
        $this->assertMentions('`' . JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED . '`', $this->flat('CLAUDE.md', '## Ansible Execution Rules'), 'the Ansible execution rules of CLAUDE.md');
        $this->assertMentions('`ProjectFilePath::resolve()`', $this->flat('CLAUDE.md', '### PHP'), 'the PHP coding rules of CLAUDE.md');
    }

    /**
     * The class of the migration of the permissions, which no autoloader knows.
     *
     * @return class-string
     */
    private static function migration(): string
    {
        require_once dirname(__DIR__, 3) . '/migrations/' . self::MIGRATIONS[1] . '.php';

        return \m000096_000000_add_project_file_permissions::class;
    }

    /**
     * The names of the reason constants of ProjectFile: its strings but the
     * outcomes and NOT_A_REFUSAL, which no user meets.
     *
     * @return list<string>
     */
    private static function reasonConstants(): array
    {
        $names = [];
        foreach ((new \ReflectionClass(ProjectFile::class))->getConstants() as $name => $value) {
            if (is_string($value) && !str_starts_with($name, 'OUTCOME_') && $name !== 'NOT_A_REFUSAL') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The reason $name of ProjectFile as the page shows it, with its numbers:
     * the path limit, the example size and the reader's limit, the probe.
     */
    private static function reason(string $name): string
    {
        $text = (new \ReflectionClassConstant(ProjectFile::class, $name))->getValue();
        self::assertIsString($text);

        return match ($name) {
            'PATH_TOO_LONG' => sprintf($text, ProjectFile::MAX_PATH_BYTES),
            'FILE_TOO_LARGE' => sprintf($text, self::EXAMPLE_SIZE, ProjectFile::MAX_BYTES),
            'BINARY_FILE' => sprintf($text, ProjectFile::BINARY_PROBE_BYTES),
            default => $text,
        };
    }

    /**
     * The manual project of the section's examples, not saved.
     */
    private static function exampleProject(): Project
    {
        $project = new Project();
        $project->id = self::EXAMPLE_PROJECT[0];
        $project->name = trim(self::EXAMPLE_PROJECT[1], '"');

        return $project;
    }

    /**
     * The anchor GitHub gives a heading.
     */
    private static function anchor(string $heading): string
    {
        return str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim($heading, '# '))));
    }
}
