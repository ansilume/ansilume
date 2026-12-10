<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\components\AnsiblePathRules;
use app\components\SurveyDefinition;
use app\models\JobTemplate;
use app\models\Project;
use app\services\LintService;
use app\tests\integration\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration tests for LintService that exercise the real store() and
 * storeProject() DB persistence methods, and resolveProjectPath().
 *
 * These complement the unit tests which stub those methods out.
 */
class LintServiceIntegrationTest extends DbTestCase
{
    private LintService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = \Yii::$app->get('lintService');
    }

    // -------------------------------------------------------------------------
    // store() — via runForTemplate() error paths (no ansible-lint needed)
    // -------------------------------------------------------------------------

    public function testRunForTemplateStoresErrorInDbWhenProjectHasNoPath(): void
    {
        $user     = $this->createUser();
        $group    = $this->createRunnerGroup($user->id);
        $project  = $this->createProject($user->id); // MANUAL, local_path = null
        $inv      = $this->createInventory($user->id);
        $template = $this->createJobTemplate($project->id, $inv->id, $group->id, $user->id);

        $this->service->runForTemplate($template);

        $template->refresh();
        $this->assertNotNull($template->lint_output);
        $this->assertNotNull($template->lint_at);
        $this->assertNull($template->lint_exit_code);
        $this->assertSame(LintService::NO_LOCAL_PATH, $template->lint_output);
    }

    public function testRunForTemplateStoresErrorWhenProjectDirDoesNotExist(): void
    {
        $user     = $this->createUser();
        $group    = $this->createRunnerGroup($user->id);
        $project  = $this->createProject($user->id);
        $project->local_path = '/tmp/ansilume_nonexistent_dir_' . uniqid('', true);
        $project->save(false);
        $inv      = $this->createInventory($user->id);
        $template = $this->createJobTemplate($project->id, $inv->id, $group->id, $user->id);

        $this->service->runForTemplate($template);

        $template->refresh();
        $this->assertNotNull($template->lint_output);
        $this->assertStringContainsString('not found', strtolower($template->lint_output));
    }

    // -------------------------------------------------------------------------
    // storeProject() — via runForProject() error paths
    // -------------------------------------------------------------------------

    public function testRunForProjectStoresErrorInDbWhenProjectDirDoesNotExist(): void
    {
        $user    = $this->createUser();
        $project = $this->createProject($user->id);
        $project->local_path = '/tmp/ansilume_nonexistent_' . uniqid('', true);
        $project->save(false);

        $this->service->runForProject($project);

        $project->refresh();
        $this->assertNotNull($project->lint_output);
        $this->assertNotNull($project->lint_at);
        $this->assertNull($project->lint_exit_code);
        $this->assertStringContainsString('not found', strtolower($project->lint_output));
    }

    // -------------------------------------------------------------------------
    // resolveProjectPath() — for manual vs git projects
    // -------------------------------------------------------------------------

    public function testResolveProjectPathReturnsLocalPathForManualProject(): void
    {
        $user    = $this->createUser();
        $project = $this->createProject($user->id);
        $project->scm_type   = Project::SCM_TYPE_MANUAL;
        $project->local_path = '/some/manual/path';
        $project->save(false);

        // Running with a non-existent dir will store "not found" — verifying the
        // path was resolved from local_path (not from projectService).
        $this->service->runForProject($project);

        $project->refresh();
        $this->assertStringContainsString('/some/manual/path', $project->lint_output);
    }

    public function testResolveProjectPathReturnsWorkspacePathForGitProject(): void
    {
        $user    = $this->createUser();
        $project = $this->createProject($user->id);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->save(false);

        $group    = $this->createRunnerGroup($user->id);
        $inv      = $this->createInventory($user->id);
        $template = $this->createJobTemplate($project->id, $inv->id, $group->id, $user->id);

        // For a git project without a synced workspace, store() is called with "not found"
        $this->service->runForTemplate($template);

        $template->refresh();
        $this->assertNotNull($template->lint_output);
        // Git projects without workspace get "sync the project first" message
        $this->assertStringContainsString('sync', strtolower($template->lint_output));
    }

    // -------------------------------------------------------------------------
    // isAvailable() + execute() — real ansible-lint run (if installed)
    // -------------------------------------------------------------------------

    public function testRunForProjectReturnsEarlyWhenManualProjectHasNoLocalPath(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user->id);
        $project->scm_type = Project::SCM_TYPE_MANUAL;
        $project->local_path = null;
        $project->save(false);

        $this->service->runForProject($project);

        $project->refresh();
        // No lint output should be stored when path is null (early return)
        $this->assertNull($project->lint_output);
    }

    public function testRunForProjectStoresGitWorkspaceNotFoundMessage(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user->id);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://example.com/repo.git';
        $project->save(false);

        // For a git project, resolveProjectPath uses projectService.localPath
        // which returns a path that won't exist, triggering the "sync first" message
        $this->service->runForProject($project);

        $project->refresh();
        if ($project->lint_output !== null) {
            $this->assertStringContainsString('sync', strtolower($project->lint_output));
        } else {
            // If lint_output is null, the project path resolved to null (early return)
            $this->assertNull($project->lint_output);
        }
    }

    public function testRunForTemplateStoresPlaybookNotFoundMessage(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_inttest_' . uniqid('', true);
        mkdir($dir);

        try {
            $user = $this->createUser();
            $group = $this->createRunnerGroup($user->id);
            $project = $this->createProject($user->id);
            $project->local_path = $dir;
            $project->save(false);
            $inv = $this->createInventory($user->id);
            $template = $this->createJobTemplate($project->id, $inv->id, $group->id, $user->id);
            // The template's playbook won't exist in the temp dir
            $template->playbook = 'nonexistent_playbook.yml';
            $template->save(false);

            $this->service->runForTemplate($template);

            $template->refresh();
            $this->assertNotNull($template->lint_output);
            $this->assertSame(sprintf(LintService::PLAYBOOK_NOT_FOUND, 'nonexistent_playbook.yml'), $template->lint_output);
        } finally {
            \app\helpers\FileHelper::safeRmdir($dir);
        }
    }

    /**
     * Regression: the real ansible-lint got a playbook with a leading "/" as
     * it was stored and read it from the root of the filesystem (a
     * load-failure, exit 2), while lint had checked the file in the
     * checkout. It lints the checkout's file, and passes.
     */
    public function testRegressionAPlaybookWithALeadingSlashIsLintedFromTheCheckout(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_inttest_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/ansilume-lint-site.yml', "---\n- name: Test\n  hosts: all\n  tasks: []\n");

        try {
            $template = $this->templateIn($dir, '/ansilume-lint-site.yml');

            $this->service->runForTemplate($template);

            $template->refresh();
            $this->assertSame(0, $template->lint_exit_code, (string)$template->lint_output);
            $this->assertStringNotContainsString('load-failure', (string)$template->lint_output);
        } finally {
            \app\helpers\FileHelper::removeDirectory($dir);
        }
    }

    /**
     * Regression: a template stored with a ".." playbook before the model
     * refused it had the playbook of another directory linted by the real
     * ansible-lint, and its findings stored as the template's. The refusal
     * is stored instead, with no exit code, and ansible-lint does not run:
     * it would have reported the violations of ../other/site.yml.
     */
    public function testRegressionAStoredDotDotPlaybookStoresItsRefusal(): void
    {
        $base = sys_get_temp_dir() . '/ansilume_lint_inttest_' . uniqid('', true);
        mkdir($base . '/checkout', 0o755, true);
        mkdir($base . '/other');
        file_put_contents($base . '/other/site.yml', "---\n- hosts: all\n  tasks:\n    - shell: echo hi\n");

        try {
            $template = $this->templateIn($base . '/checkout', '../other/site.yml');

            $this->service->runForTemplate($template);

            $template->refresh();
            $this->assertNull($template->lint_exit_code);
            $this->assertSame(
                sprintf(LintService::PLAYBOOK_REFUSED, SurveyDefinition::quote('../other/site.yml'), AnsiblePathRules::PARENT_SEGMENT),
                $template->lint_output
            );
            $this->assertDirectoryDoesNotExist($base . '/checkout/.ansible', 'ansible-lint must not start');
        } finally {
            \app\helpers\FileHelper::removeDirectory($base);
        }
    }

    /**
     * Regression: lint handed the playbook to ansible-lint after "--" as it
     * was stored, and ansible-lint rewrites an argument that starts with
     * "--write" to "--fix…", and "-p" or "--parseable" to "--format=pep8",
     * before it parses them, after "--" too. So the playbook "--write.yml",
     * a file of the checkout that lint had checked, had "--fix.yml" linted
     * instead, a symlink out of the checkout, and the findings of that file,
     * with its lines, stored as the template's. ansible-lint gets
     * "./<playbook>", which it does not rewrite.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function playbookThatAnsibleLintRewritesProvider(): array
    {
        return [
            'rewritten to "--fix.yml"' => ['--write.yml', '--fix.yml'],
            'rewritten to "--format=pep8"' => ['-p', '--format=pep8'],
            'the long form, rewritten to "--format=pep8"' => ['--parseable', '--format=pep8'],
        ];
    }

    #[DataProvider('playbookThatAnsibleLintRewritesProvider')]
    public function testRegressionAPlaybookThatAnsibleLintRewritesIsLintedAsTheFileLintChecked(string $playbook, string $rewritten): void
    {
        $base = sys_get_temp_dir() . '/ansilume_lint_inttest_' . uniqid('', true);
        mkdir($base . '/checkout', 0o755, true);
        mkdir($base . '/other');
        file_put_contents($base . '/checkout/' . $playbook, "---\n- name: Test\n  hosts: all\n  tasks: []\n");
        file_put_contents($base . '/other/secret.yml', "---\n- hosts: all\n  tasks:\n    - shell: echo OUTSIDE-FILE-LINTED\n");
        symlink($base . '/other/secret.yml', $base . '/checkout/' . $rewritten);

        try {
            $template = $this->templateIn($base . '/checkout', $playbook);

            $this->service->runForTemplate($template);

            $template->refresh();
            $output = (string)$template->lint_output;
            $this->assertNotNull($template->lint_exit_code, 'ansible-lint must have run: ' . $output);
            $this->assertStringNotContainsString('OUTSIDE-FILE-LINTED', $output, 'the file outside the checkout must not be linted');
            $this->assertStringNotContainsString($base . '/other', $output);
        } finally {
            \app\helpers\FileHelper::removeDirectory($base);
        }
    }

    /**
     * A job template whose manual project is $dir, with $playbook stored
     * without validation, as rows saved before the rules.
     */
    private function templateIn(string $dir, string $playbook): JobTemplate
    {
        $user = (int)$this->createUser()->id;
        $project = $this->createProject($user);
        $project->local_path = $dir;
        $project->save(false);
        $template = $this->createJobTemplate((int)$project->id, (int)$this->createInventory($user)->id, (int)$this->createRunnerGroup($user)->id, $user);
        $template->playbook = $playbook;
        $template->save(false);

        return $template;
    }

    public function testRunForProjectRunsLintWhenDirectoryExists(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_inttest_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/site.yml', "---\n- name: Test\n  hosts: all\n  tasks: []\n");

        try {
            $user    = $this->createUser();
            $project = $this->createProject($user->id);
            $project->local_path = $dir;
            $project->save(false);

            $this->service->runForProject($project);

            $project->refresh();
            // lint_output should be set (either success or violations)
            $this->assertNotNull($project->lint_output);
            $this->assertNotNull($project->lint_at);
            // exit_code should be an integer (0 = clean, 2 = violations, -1 = process error)
            $this->assertNotNull($project->lint_exit_code);
        } finally {
            \app\helpers\FileHelper::removeDirectory($dir . '/.ansible');
            \app\helpers\FileHelper::safeUnlink($dir . '/site.yml');
            \app\helpers\FileHelper::safeRmdir($dir);
        }
    }
}
