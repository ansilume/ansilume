<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\components\AnsiblePathRules;
use app\components\ProcessStarter;
use app\components\SurveyDefinition;
use app\models\JobTemplate;
use app\models\Project;
use app\services\LintService;
use app\tests\unit\ProcessStartFailure;
use PHPUnit\Framework\TestCase;
use yii\db\BaseActiveRecord;

/**
 * Tests for LintService guard-clause paths and core logic.
 *
 * Uses an anonymous subclass to stub out isAvailable() and execute() so that
 * no real ansible-lint process is spawned. store() and storeProject() are also
 * overridden to capture what would be persisted without hitting the database.
 */
class LintServiceTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeService(bool $available = true, string $execOutput = 'ok', int $execExit = 0): LintService
    {
        return new class ($available, $execOutput, $execExit) extends LintService {
            public array $stored         = [];
            public array $storedProjects = [];
            /** @var list<int> the times up to which runs that stored nothing ended the requests */
            public array $cleared = [];
            /** @var list<string|null> the playbook of each start of ansible-lint */
            public array $executed = [];

            public function __construct(
                private readonly bool $available,
                private readonly string $execOutput,
                private readonly int $execExit,
            ) {
            }

            protected function isAvailable(): bool
            {
                return $this->available;
            }

            protected function execute(?string $playbook, string $cwd): array
            {
                $this->executed[] = $playbook;

                return [$this->execOutput, $this->execExit];
            }

            protected function store(JobTemplate $template, ?int $exitCode, string $output, int $servedUpTo): void
            {
                $this->stored[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
            }

            protected function storeProject(Project $project, ?int $exitCode, string $output, int $servedUpTo): void
            {
                $this->storedProjects[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
            }

            protected function clearQueued(JobTemplate|Project $record, int $servedUpTo): void
            {
                $this->cleared[] = $servedUpTo;
            }
        };
    }

    private function makeTemplate(array $attributes, ?Project $project = null): JobTemplate
    {
        $t = $this->getMockBuilder(JobTemplate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['save'])
            ->getMock();
        $t->method('save')->willReturn(true);

        $ref = new \ReflectionProperty(BaseActiveRecord::class, '_attributes');
        $ref->setValue($t, $attributes);

        $relRef = new \ReflectionProperty(BaseActiveRecord::class, '_related');
        $relRef->setValue($t, ['project' => $project]);

        return $t;
    }

    private function makeProject(string $scmType, ?string $localPath): Project
    {
        $p = $this->getMockBuilder(Project::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['save'])
            ->getMock();
        $p->method('save')->willReturn(true);

        $ref = new \ReflectionProperty(BaseActiveRecord::class, '_attributes');
        $ref->setValue($p, ['scm_type' => $scmType, 'local_path' => $localPath]);

        return $p;
    }

    // -------------------------------------------------------------------------
    // runForTemplate — guard clauses
    // -------------------------------------------------------------------------

    public function testRunForTemplateStoresErrorWhenProjectIsNull(): void
    {
        $svc      = $this->makeService();
        $template = $this->makeTemplate(['playbook' => 'site.yml'], null);

        $svc->runForTemplate($template);

        $this->assertCount(1, $svc->stored);
        $this->assertNull($svc->stored[0]['exitCode']);
        $this->assertSame(LintService::NO_PROJECT, $svc->stored[0]['output']);
    }

    public function testRunForTemplateStoresErrorWhenManualProjectHasNoLocalPath(): void
    {
        $svc      = $this->makeService();
        $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, null);
        $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

        $svc->runForTemplate($template);

        $this->assertCount(1, $svc->stored);
        $this->assertNull($svc->stored[0]['exitCode']);
        $this->assertSame(LintService::NO_LOCAL_PATH, $svc->stored[0]['output']);
    }

    public function testRunForTemplateStoresErrorWhenManualProjectPathNotFound(): void
    {
        $svc      = $this->makeService();
        $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, '/tmp/ansilume_test_nonexistent_path_xyz');
        $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

        $svc->runForTemplate($template);

        $this->assertCount(1, $svc->stored);
        $this->assertNull($svc->stored[0]['exitCode']);
        $this->assertSame(sprintf(LintService::PATH_NOT_FOUND, '/tmp/ansilume_test_nonexistent_path_xyz'), $svc->stored[0]['output']);
    }

    public function testRunForTemplateStoresErrorWhenPlaybookNotFound(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_test_' . uniqid('', true);
        mkdir($dir);

        try {
            $svc      = $this->makeService();
            $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);
            $template = $this->makeTemplate(['playbook' => 'missing_playbook.yml'], $project);

            $svc->runForTemplate($template);

            $this->assertCount(1, $svc->stored);
            $this->assertNull($svc->stored[0]['exitCode']);
            $this->assertSame(sprintf(LintService::PLAYBOOK_NOT_FOUND, 'missing_playbook.yml'), $svc->stored[0]['output']);
        } finally {
            rmdir($dir);
        }
    }

    public function testRunForTemplateSkipsWhenAnsibleLintNotAvailable(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_test_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/site.yml', "---\n- hosts: all\n");

        try {
            $svc      = $this->makeService(available: false);
            $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);
            $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

            $svc->runForTemplate($template, 1700000000);

            // Nothing stored — silent skip; the requests up to 1700000000 end all the same.
            $this->assertCount(0, $svc->stored);
            $this->assertSame([1700000000], $svc->cleared);
        } finally {
            unlink($dir . '/site.yml');
            rmdir($dir);
        }
    }

    public function testRunForTemplateStoresResultOnSuccess(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_test_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/site.yml', "---\n- hosts: all\n");

        try {
            $svc      = $this->makeService(available: true, execOutput: 'Passed: 5', execExit: 0);
            $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);
            $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

            $svc->runForTemplate($template);

            $this->assertCount(1, $svc->stored);
            $this->assertSame(0, $svc->stored[0]['exitCode']);
            $this->assertSame('Passed: 5', $svc->stored[0]['output']);
        } finally {
            unlink($dir . '/site.yml');
            rmdir($dir);
        }
    }

    public function testRunForTemplateStoresIssuesWhenExitCodeNonZero(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_test_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/site.yml', "---\n- hosts: all\n");

        try {
            $svc      = $this->makeService(available: true, execOutput: 'Rule violation: name', execExit: 2);
            $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);
            $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

            $svc->runForTemplate($template);

            $this->assertCount(1, $svc->stored);
            $this->assertSame(2, $svc->stored[0]['exitCode']);
            $this->assertStringContainsString('violation', $svc->stored[0]['output']);
        } finally {
            unlink($dir . '/site.yml');
            rmdir($dir);
        }
    }

    // -------------------------------------------------------------------------
    // runForTemplate — a playbook that leads out of the project
    // -------------------------------------------------------------------------

    /**
     * Regression: lint handed the stored playbook to ansible-lint as it was,
     * in the queue-worker with the checkout as its working directory, so a
     * ".." playbook linted a file of another checkout or of the server. It is
     * refused as the claim refuses it (AnsiblePathRules::playbookRefusal()),
     * before lint looks for the file, and ansible-lint never starts. Every
     * file but missing.yml exists, so the old code linted it.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedPlaybookProvider(): array
    {
        return [
            'into another checkout' => ['../other/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'out of a subdirectory' => ['playbooks/../../other/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'back into the checkout' => ['playbooks/../site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'with a leading slash' => ['/../other/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'to a file that is not there' => ['../other/missing.yml', AnsiblePathRules::PARENT_SEGMENT],
            'with a line break' => ["site.yml\n", AnsiblePathRules::CONTROL_CHARACTER],
        ];
    }

    /**
     * @dataProvider refusedPlaybookProvider
     */
    public function testRegressionAPlaybookThatTheClaimRefusesIsNotLinted(string $playbook, string $why): void
    {
        $base = $this->checkoutWithNeighbours();
        try {
            $svc = $this->lintIn($base . '/checkout', $playbook);

            $this->assertSame(
                [['exitCode' => null, 'output' => sprintf(LintService::PLAYBOOK_REFUSED, SurveyDefinition::quote($playbook), $why), 'servedUpTo' => 1700000000]],
                $svc->stored
            );
            $this->assertSame([], $svc->executed, 'ansible-lint must not start');
        } finally {
            $this->removeDir($base);
        }
    }

    /**
     * Regression: lint checked only that the playbook existed, so a playbook
     * that is a symlink out of the checkout, or lies in a symlinked
     * directory, linted the file it leads to. The claim joins the playbook
     * onto the job's directory and Ansible follows such a link on the runner
     * (a documented limit); lint does not follow it.
     *
     * @return array<string, array{0: string}>
     */
    public static function playbookOutsideProvider(): array
    {
        return [
            'a symlinked file' => ['linked.yml'],
            'a file in a symlinked directory' => ['shared/site.yml'],
            'a symlinked file with a leading slash' => ['/linked.yml'],
            'a symlink into a checkout that shares the prefix' => ['sibling.yml'],
        ];
    }

    /**
     * @dataProvider playbookOutsideProvider
     */
    public function testRegressionAPlaybookThatLeadsOutThroughASymlinkIsNotLinted(string $playbook): void
    {
        $base = $this->checkoutWithNeighbours();
        try {
            $this->assertFileExists($base . '/checkout/' . ltrim($playbook, '/'), 'the playbook must exist, or the test proves nothing');

            $svc = $this->lintIn($base . '/checkout', $playbook);

            $this->assertSame(
                [['exitCode' => null, 'output' => sprintf(LintService::PLAYBOOK_OUTSIDE, SurveyDefinition::quote($playbook)), 'servedUpTo' => 1700000000]],
                $svc->stored
            );
            $this->assertSame([], $svc->executed, 'ansible-lint must not start');
        } finally {
            $this->removeDir($base);
        }
    }

    /**
     * Found while fixing the ".." playbook: ansible-lint resolves the path
     * of a playbook relative to its working directory and then expands a
     * leading "~" (Lintable: name.resolve(), relative_to(cwd),
     * expanduser()), so a checkout file "~root/site.yml" was linted as
     * /root/site.yml of the queue-worker, whatever lint had checked. The
     * path that counts is the one in the checkout after every symlink.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function playbookInAHomeDirectoryProvider(): array
    {
        return [
            'a directory named like a home' => ['~root/site.yml', '~root/site.yml'],
            'the same after "./"' => ['./~root/site.yml', '~root/site.yml'],
            'the same with a leading slash' => ['/~root/site.yml', '~root/site.yml'],
            'a symlink to it' => ['home-link.yml', '~root/site.yml'],
            'a file named like a home' => ['~site.yml', '~site.yml'],
        ];
    }

    /**
     * @dataProvider playbookInAHomeDirectoryProvider
     */
    public function testRegressionAPlaybookThatAnsibleLintReadsFromAHomeDirectoryIsNotLinted(string $playbook, string $inCheckout): void
    {
        $base = $this->checkoutWithNeighbours();
        try {
            $svc = $this->lintIn($base . '/checkout', $playbook);

            $this->assertSame(
                [['exitCode' => null, 'output' => sprintf(LintService::PLAYBOOK_HOME, SurveyDefinition::quote($playbook), SurveyDefinition::quote($inCheckout)), 'servedUpTo' => 1700000000]],
                $svc->stored
            );
            $this->assertSame([], $svc->executed, 'ansible-lint must not start');
        } finally {
            $this->removeDir($base);
        }
    }

    /**
     * What stays inside the checkout is linted, by the path it was stored
     * with, without a leading "/": a symlink that stays inside, a "~" that
     * does not start the path, and a "~" directory that is a symlink into
     * the checkout.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function playbookInsideProvider(): array
    {
        return [
            'a file' => ['site.yml', 'site.yml'],
            'a nested file' => ['playbooks/site.yml', 'playbooks/site.yml'],
            'a symlink that stays inside' => ['inner-link.yml', 'inner-link.yml'],
            'a "~" inside the path' => ['inner/~site.yml', 'inner/~site.yml'],
            'a "~" directory that is a symlink into the checkout' => ['~inner/site.yml', '~inner/site.yml'],
            'a name like an option' => ['-r', '-r'],
        ];
    }

    /**
     * @dataProvider playbookInsideProvider
     */
    public function testAPlaybookInsideTheCheckoutIsLinted(string $playbook, string $linted): void
    {
        $base = $this->checkoutWithNeighbours();
        try {
            $svc = $this->lintIn($base . '/checkout', $playbook);

            $this->assertSame([$linted], $svc->executed);
            $this->assertSame([['exitCode' => 0, 'output' => 'ok', 'servedUpTo' => 1700000000]], $svc->stored);
        } finally {
            $this->removeDir($base);
        }
    }

    /**
     * Regression: ansible-lint got a playbook with a leading "/" as it was
     * stored and read it from the root of the queue-worker's filesystem,
     * while lint had checked the file in the checkout, and the claim runs
     * the one in the checkout. It lints the file of the checkout.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function leadingSlashProvider(): array
    {
        return [
            'one slash' => ['/site.yml', 'site.yml'],
            'two slashes, nested' => ['//playbooks/site.yml', 'playbooks/site.yml'],
        ];
    }

    /**
     * @dataProvider leadingSlashProvider
     */
    public function testRegressionAPlaybookWithALeadingSlashIsLintedFromTheCheckout(string $playbook, string $linted): void
    {
        $base = $this->checkoutWithNeighbours();
        try {
            $svc = $this->lintIn($base . '/checkout', $playbook);

            $this->assertSame([$linted], $svc->executed);
        } finally {
            $this->removeDir($base);
        }
    }

    /**
     * Regression: lint asked file_exists(), so a directory named like the
     * playbook was handed to ansible-lint, which linted every file in it as
     * the template's playbook. A symlink that leads nowhere is missing too.
     *
     * @return array<string, array{0: string}>
     */
    public static function playbookThatIsNoFileProvider(): array
    {
        return [
            'a directory' => ['playbooks'],
            'a directory with a leading slash' => ['/playbooks'],
            'a symlink that leads nowhere' => ['dangling.yml'],
        ];
    }

    /**
     * @dataProvider playbookThatIsNoFileProvider
     */
    public function testRegressionAPlaybookThatIsNoFileIsNotFound(string $playbook): void
    {
        $base = $this->checkoutWithNeighbours();
        try {
            $svc = $this->lintIn($base . '/checkout', $playbook);

            $this->assertSame(
                [['exitCode' => null, 'output' => sprintf(LintService::PLAYBOOK_NOT_FOUND, $playbook), 'servedUpTo' => 1700000000]],
                $svc->stored
            );
            $this->assertSame([], $svc->executed, 'ansible-lint must not start');
        } finally {
            $this->removeDir($base);
        }
    }

    /**
     * The order of the checks: no project, then no directory, before a
     * refused playbook; a refused playbook before a missing one (in the
     * provider above), and a missing one before a symlink.
     */
    public function testTheProjectAndItsDirectoryAreCheckedBeforeThePlaybook(): void
    {
        $missing = sys_get_temp_dir() . '/ansilume_lint_no_dir_' . uniqid('', true);
        $svc = $this->makeService();

        $svc->runForTemplate($this->makeTemplate(['playbook' => '../other/site.yml'], null), 1700000000);
        $svc->runForTemplate($this->makeTemplate(['playbook' => '../other/site.yml'], $this->makeProject(Project::SCM_TYPE_MANUAL, $missing)), 1700000000);

        $this->assertSame(LintService::NO_PROJECT, $svc->stored[0]['output']);
        $this->assertSame(sprintf(LintService::PATH_NOT_FOUND, $missing), $svc->stored[1]['output']);
        $this->assertSame([], $svc->executed);
    }

    /**
     * A service that lints $playbook of a template whose manual project is
     * $checkout, with the requests up to 1700000000.
     */
    private function lintIn(string $checkout, string $playbook): LintService
    {
        $svc = $this->makeService();
        $svc->runForTemplate($this->makeTemplate(['playbook' => $playbook], $this->makeProject(Project::SCM_TYPE_MANUAL, $checkout)), 1700000000);

        return $svc;
    }

    /**
     * A checkout (<base>/checkout) with playbooks inside it, links that stay
     * inside or lead out, and its neighbours: <base>/other and
     * <base>/checkout2, whose name shares the checkout's prefix. Returns
     * <base>.
     */
    private function checkoutWithNeighbours(): string
    {
        $base = sys_get_temp_dir() . '/ansilume_lint_paths_' . uniqid('', true);
        $play = "---\n- name: Test\n  hosts: all\n  tasks: []\n";
        foreach (['other', 'checkout2', 'checkout/playbooks', 'checkout/inner', 'checkout/~root'] as $dir) {
            mkdir($base . '/' . $dir, 0o755, true);
        }
        $files = ['other/site.yml', 'checkout2/site.yml', 'checkout/site.yml', "checkout/site.yml\n", 'checkout/playbooks/site.yml',
            'checkout/inner/site.yml', 'checkout/inner/~site.yml', 'checkout/~root/site.yml', 'checkout/~site.yml', 'checkout/-r'];
        foreach ($files as $file) {
            file_put_contents($base . '/' . $file, $play);
        }
        $links = [
            'checkout/linked.yml' => $base . '/other/site.yml',
            'checkout/shared' => $base . '/other',
            'checkout/sibling.yml' => $base . '/checkout2/site.yml',
            'checkout/dangling.yml' => $base . '/other/missing.yml',
            'checkout/inner-link.yml' => 'inner/site.yml',
            'checkout/home-link.yml' => '~root/site.yml',
            'checkout/~inner' => 'inner',
        ];
        foreach ($links as $link => $target) {
            symlink($target, $base . '/' . $link);
        }

        return $base;
    }

    /**
     * A run serves the requests up to the time it is given, the mark of the
     * request whose job it is; the early paths too.
     */
    public function testARunServesTheRequestsUpToTheTimeItIsGiven(): void
    {
        $svc = $this->makeService();

        $svc->runForTemplate($this->makeTemplate(['playbook' => 'site.yml'], null), 1700000000);
        $svc->runForProject($this->makeProject(Project::SCM_TYPE_MANUAL, '/tmp/ansilume_test_no_such_dir_' . uniqid('', true)), 1700000001);

        $this->assertSame(1700000000, $svc->stored[0]['servedUpTo']);
        $this->assertSame(1700000001, $svc->storedProjects[0]['servedUpTo']);
        $this->assertSame([], $svc->cleared);
    }

    /**
     * Without a time, as in the lint phase of a sync, a run serves the
     * requests up to the time it started.
     */
    public function testARunWithoutATimeServesTheRequestsUpToItsStart(): void
    {
        $svc = $this->makeService(available: false);
        $before = time();

        $svc->runForTemplate($this->makeTemplate(['playbook' => 'site.yml'], null));
        $svc->runForProject($this->makeProject(Project::SCM_TYPE_MANUAL, null));

        $after = time();
        $this->assertGreaterThanOrEqual($before, $svc->stored[0]['servedUpTo']);
        $this->assertLessThanOrEqual($after, $svc->stored[0]['servedUpTo']);
        $this->assertCount(1, $svc->cleared);
        $this->assertGreaterThanOrEqual($before, $svc->cleared[0]);
        $this->assertLessThanOrEqual($after, $svc->cleared[0]);
    }

    // -------------------------------------------------------------------------
    // runForProject — guard clauses
    // -------------------------------------------------------------------------

    public function testRunForProjectSkipsEarlyWhenManualProjectHasNoPath(): void
    {
        $svc     = $this->makeService();
        $project = $this->makeProject(Project::SCM_TYPE_MANUAL, null);

        $svc->runForProject($project, 1700000000);

        $this->assertCount(0, $svc->storedProjects);
        $this->assertSame([1700000000], $svc->cleared, 'the requests end although nothing is stored');
    }

    public function testRunForProjectSkipsEarlyWhenManualProjectHasEmptyPath(): void
    {
        $svc     = $this->makeService();
        $project = $this->makeProject(Project::SCM_TYPE_MANUAL, '');

        $svc->runForProject($project, 1700000000);

        $this->assertCount(0, $svc->storedProjects);
        $this->assertSame([1700000000], $svc->cleared);
    }

    public function testRunForProjectStoresErrorWhenPathNotFound(): void
    {
        $svc     = $this->makeService();
        $project = $this->makeProject(Project::SCM_TYPE_MANUAL, '/tmp/ansilume_test_no_such_dir_xyz');

        $svc->runForProject($project);

        $this->assertCount(1, $svc->storedProjects);
        $this->assertNull($svc->storedProjects[0]['exitCode']);
        $this->assertSame(sprintf(LintService::PATH_NOT_FOUND, '/tmp/ansilume_test_no_such_dir_xyz'), $svc->storedProjects[0]['output']);
    }

    public function testRunForProjectSkipsWhenAnsibleLintNotAvailable(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_proj_' . uniqid('', true);
        mkdir($dir);

        try {
            $svc     = $this->makeService(available: false);
            $project = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);

            $svc->runForProject($project, 1700000000);

            $this->assertCount(0, $svc->storedProjects);
            $this->assertSame([1700000000], $svc->cleared);
        } finally {
            rmdir($dir);
        }
    }

    public function testRunForProjectStoresResultOnSuccess(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_proj_' . uniqid('', true);
        mkdir($dir);

        try {
            $svc     = $this->makeService(available: true, execOutput: 'All good', execExit: 0);
            $project = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);

            $svc->runForProject($project);

            $this->assertCount(1, $svc->storedProjects);
            $this->assertSame(0, $svc->storedProjects[0]['exitCode']);
            $this->assertSame('All good', $svc->storedProjects[0]['output']);
        } finally {
            rmdir($dir);
        }
    }

    // -------------------------------------------------------------------------
    // runForProject — git project workspace not found
    // -------------------------------------------------------------------------

    public function testRunForProjectStoresGitWorkspaceNotFoundMessage(): void
    {
        // Create a service subclass that also stubs resolveProjectPath for git
        $svc = new class extends LintService {
            public array $stored         = [];
            public array $storedProjects = [];

            protected function isAvailable(): bool
            {
                return true;
            }

            protected function execute(?string $playbook, string $cwd): array
            {
                return ['ok', 0];
            }

            protected function resolveProjectPath(Project $project): ?string
            {
                // Simulate git project with a resolved but non-existent path
                return '/tmp/ansilume_nonexistent_workspace_' . uniqid('', true);
            }

            protected function store(JobTemplate $template, ?int $exitCode, string $output, int $servedUpTo): void
            {
                $this->stored[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
            }

            protected function storeProject(Project $project, ?int $exitCode, string $output, int $servedUpTo): void
            {
                $this->storedProjects[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
            }
        };

        $project = $this->makeProject(Project::SCM_TYPE_GIT, null);
        $svc->runForProject($project);

        $this->assertCount(1, $svc->storedProjects);
        $this->assertNull($svc->storedProjects[0]['exitCode']);
        $this->assertSame(LintService::WORKSPACE_NOT_FOUND, $svc->storedProjects[0]['output']);
    }

    // -------------------------------------------------------------------------
    // runForTemplate — empty execute output gets "(no output)"
    // -------------------------------------------------------------------------

    public function testRunForTemplateStoresNoOutputFallbackWhenExecuteReturnsEmpty(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_test_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/site.yml', "---\n- hosts: all\n");

        try {
            $svc      = $this->makeService(available: true, execOutput: '', execExit: 0);
            $project  = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);
            $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

            $svc->runForTemplate($template);

            $this->assertCount(1, $svc->stored);
            $this->assertSame(0, $svc->stored[0]['exitCode']);
            $this->assertSame('(no output)', $svc->stored[0]['output']);
        } finally {
            unlink($dir . '/site.yml');
            rmdir($dir);
        }
    }

    public function testRunForProjectStoresNoOutputFallbackWhenExecuteReturnsEmpty(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_proj_' . uniqid('', true);
        mkdir($dir);

        try {
            $svc     = $this->makeService(available: true, execOutput: '', execExit: 0);
            $project = $this->makeProject(Project::SCM_TYPE_MANUAL, $dir);

            $svc->runForProject($project);

            $this->assertCount(1, $svc->storedProjects);
            $this->assertSame(0, $svc->storedProjects[0]['exitCode']);
            $this->assertSame('(no output)', $svc->storedProjects[0]['output']);
        } finally {
            rmdir($dir);
        }
    }

    // -------------------------------------------------------------------------
    // runForTemplate — git project "sync first" message
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Regression: issue #16 — ansible-lint cache dir must be writable
    // -------------------------------------------------------------------------

    /**
     * Regression test for issue #16: ansible-lint emits warnings about
     * /.ansible not being writable. The execute() method must create a
     * writable .ansible dir in the CWD and pass it as ANSIBLE_HOME.
     */
    public function testExecuteCreatesWritableCacheDirInCwd(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3) . '/services/LintService.php'
        );
        $this->assertNotFalse($source);

        $this->assertStringContainsString(
            'ANSIBLE_HOME',
            $source,
            'execute() must set ANSIBLE_HOME so ansible-lint has a writable cache dir'
        );

        // The .ansible dir must be created inside $cwd before proc_open
        $this->assertStringContainsString(
            "/.ansible",
            $source,
            'execute() must create .ansible cache dir inside project CWD'
        );

        // ProcessStarter::open (proc_open) must receive an env argument (5th parameter)
        $this->assertMatchesRegularExpression(
            '/ProcessStarter::open\s*\(\s*\$cmd\s*,\s*\$descriptors\s*,\s*\$pipes\s*,\s*\$cwd\s*,\s*\$env\s*,/',
            $source,
            'ProcessStarter::open in execute() must pass $env as 5th argument'
        );
    }

    /**
     * Regression test for issue #16: verify that execute() creates .ansible
     * dir inside the CWD so ansible-compat does not warn about /.ansible.
     */
    public function testExecuteCreatesDotAnsibleDirInCwd(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_' . uniqid('', true);
        mkdir($dir);

        try {
            // Use a subclass that exposes execute() as public
            $svc = new class extends LintService {
                public array $stored = [];
                public array $storedProjects = [];

                /** @return array{0: string, 1: int} */
                public function callExecute(?string $playbook, string $cwd): array
                {
                    return $this->execute($playbook, $cwd);
                }

                protected function store(JobTemplate $template, ?int $exitCode, string $output, int $servedUpTo): void
                {
                    $this->stored[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
                }

                protected function storeProject(Project $project, ?int $exitCode, string $output, int $servedUpTo): void
                {
                    $this->storedProjects[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
                }
            };

            // Before execute, .ansible should not exist
            $this->assertDirectoryDoesNotExist($dir . '/.ansible');

            // execute() will try to run ansible-lint (may or may not be installed),
            // but the key assertion is that it creates the .ansible cache dir
            $svc->callExecute(null, $dir);

            $this->assertDirectoryExists(
                $dir . '/.ansible',
                'execute() must create .ansible cache dir in CWD to prevent ansible-compat warnings'
            );
        } finally {
            // Recursively clean up — ansible-lint may create nested dirs
            $this->removeDir($dir);
        }
    }

    public function testRunForTemplateStoresGitWorkspaceNotFoundMessage(): void
    {
        // Use a subclass that stubs resolveProjectPath to return a non-existent dir
        // to hit the git "sync the project first" branch in runForTemplate
        $svc = new class extends LintService {
            public array $stored         = [];
            public array $storedProjects = [];

            protected function isAvailable(): bool
            {
                return true;
            }

            protected function execute(?string $playbook, string $cwd): array
            {
                return ['ok', 0];
            }

            protected function resolveProjectPath(Project $project): ?string
            {
                return '/tmp/ansilume_nonexistent_ws_' . uniqid('', true);
            }

            protected function store(JobTemplate $template, ?int $exitCode, string $output, int $servedUpTo): void
            {
                $this->stored[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
            }

            protected function storeProject(Project $project, ?int $exitCode, string $output, int $servedUpTo): void
            {
                $this->storedProjects[] = ['exitCode' => $exitCode, 'output' => $output, 'servedUpTo' => $servedUpTo];
            }
        };

        $project  = $this->makeProject(Project::SCM_TYPE_GIT, null);
        $template = $this->makeTemplate(['playbook' => 'site.yml'], $project);

        $svc->runForTemplate($template);

        $this->assertCount(1, $svc->stored);
        $this->assertNull($svc->stored[0]['exitCode']);
        $this->assertSame(LintService::WORKSPACE_NOT_FOUND, $svc->stored[0]['output']);
    }

    // -------------------------------------------------------------------------
    // Regression: ensureCacheDir must survive an unusable .ansible path
    //
    // Original bug: queue-worker ran as root, synced an SCM project, and its
    // auto-lint-after-sync created $cwd/.ansible owned by root mode 755.
    // When the web (www-data) user later clicked "Run Lint" it hit
    //   CRITICAL:root:Unhandled exception when retrieving 'DEFAULT_LOCAL_TMP':
    //   [Errno 13] Permission denied: '.../.ansible/tmp/ansible-local-…'
    // The infrastructure fix drops worker to www-data so both sides are the
    // same user. These tests pin the defensive fallback in ensureCacheDir:
    // if the CWD-local cache dir can't be used, it must fall back to a
    // unique, writable temp dir instead of returning an unusable path.
    //
    // The regression scenario (dir exists but is not writable by the current
    // user) relies on is_writable(), which is bypassed for root. To get
    // coverage that actually executes in every environment we use a regular
    // file at $cwd/.ansible — mkdir fails for both root and www-data in that
    // case, exercising the same fallback branch.
    // -------------------------------------------------------------------------
    public function testEnsureCacheDirFallsBackWhenDotAnsiblePathIsBlockedByFile(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_blocked_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/.ansible', '');
        $result = '';

        try {
            $svc = new class extends LintService {
                public function callEnsureCacheDir(string $cwd): string
                {
                    return $this->ensureCacheDir($cwd);
                }
            };

            $result = $svc->callEnsureCacheDir($dir);

            $this->assertNotSame(
                $dir . '/.ansible',
                $result,
                'ensureCacheDir must not return the CWD-local path when mkdir cannot succeed there.'
            );
            $this->assertTrue(
                is_dir($result) && is_writable($result),
                'Fallback cache dir must exist and be writable: ' . $result
            );
            $this->assertStringStartsWith(
                sys_get_temp_dir() . '/ansilume-ansible-',
                $result,
                'Fallback should live under sys_get_temp_dir() with a deterministic prefix.'
            );
        } finally {
            unlink($dir . '/.ansible');
            rmdir($dir);
            self::removeFallback($result);
        }
    }

    /**
     * The same scenario chmod-0 a real pre-existing cache dir produces in
     * production (non-root worker inherits a root-owned .ansible). Covered
     * only when running as an unprivileged user, since root bypasses mode.
     */
    public function testEnsureCacheDirFallsBackWhenDotAnsibleDirIsNotWritable(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('is_writable() returns true for root regardless of perms.');
        }

        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_ro_' . uniqid('', true);
        mkdir($dir);
        $cache = $dir . '/.ansible';
        mkdir($cache);
        chmod($cache, 0);
        $result = '';

        try {
            $svc = new class extends LintService {
                public function callEnsureCacheDir(string $cwd): string
                {
                    return $this->ensureCacheDir($cwd);
                }
            };

            $result = $svc->callEnsureCacheDir($dir);

            $this->assertNotSame(
                $cache,
                $result,
                'ensureCacheDir must not return the CWD-local .ansible when it is not writable.'
            );
            $this->assertStringStartsWith(sys_get_temp_dir() . '/ansilume-ansible-', $result);
        } finally {
            chmod($cache, 0o755);
            rmdir($cache);
            rmdir($dir);
            self::removeFallback($result);
        }
    }

    /**
     * The exact scenario the E2E test caught: a CWD owned by another user
     * with no .ansible yet. mkdir would fail with a PHP warning that Yii
     * promotes to an exception — the defensive code must detect an
     * unwritable parent and skip straight to the fallback.
     */
    public function testEnsureCacheDirFallsBackWhenParentCwdIsNotWritable(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('is_writable() returns true for root regardless of perms.');
        }

        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_parent_' . uniqid('', true);
        mkdir($dir);
        chmod($dir, 0o555); // readable+executable, not writable — parent blocks mkdir
        $result = '';

        try {
            $svc = new class extends LintService {
                public function callEnsureCacheDir(string $cwd): string
                {
                    return $this->ensureCacheDir($cwd);
                }
            };

            $result = $svc->callEnsureCacheDir($dir);

            $this->assertStringStartsWith(
                sys_get_temp_dir() . '/ansilume-ansible-',
                $result,
                'ensureCacheDir must fall back without raising when the parent CWD is not writable.'
            );
            $this->assertFileDoesNotExist($dir . '/.ansible', 'No leftover .ansible should have been attempted in the parent.');
        } finally {
            chmod($dir, 0o755);
            rmdir($dir);
            self::removeFallback($result);
        }
    }

    public function testEnsureCacheDirUsesCwdLocalDirWhenWritable(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_rw_' . uniqid('', true);
        mkdir($dir);

        try {
            $svc = new class extends LintService {
                public function callEnsureCacheDir(string $cwd): string
                {
                    return $this->ensureCacheDir($cwd);
                }
            };

            $result = $svc->callEnsureCacheDir($dir);

            $this->assertSame(
                $dir . '/.ansible',
                $result,
                'When CWD is writable ensureCacheDir must return $cwd/.ansible (keeps cache per-project).'
            );
            $this->assertDirectoryExists($result);
            $this->assertTrue(is_writable($result));
        } finally {
            if (is_dir($dir . '/.ansible')) {
                rmdir($dir . '/.ansible');
            }
            rmdir($dir);
        }
    }

    /**
     * Regression: a checkout whose .ansible is a symlink that leads nowhere
     * made mkdir() warn ("File exists"), and Run Lint and the save of a job
     * template answered 500.
     */
    public function testRegressionEnsureCacheDirIgnoresADanglingDotAnsibleSymlink(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_dangling_' . uniqid('', true);
        mkdir($dir);
        symlink($dir . '/nowhere', $dir . '/.ansible');
        $result = '';

        try {
            $result = $this->ensureCacheDirOf($dir);

            $this->assertStringStartsWith(sys_get_temp_dir() . '/ansilume-ansible-', $result);
            $this->assertTrue(is_link($dir . '/.ansible') && !file_exists($dir . '/nowhere'), 'nothing was created through the link');
        } finally {
            unlink($dir . '/.ansible');
            rmdir($dir);
            self::removeFallback($result);
        }
    }

    /**
     * Review finding: a .ansible symlink that leads out of the checkout was
     * the cache, and ansible-lint wrote there.
     */
    public function testEnsureCacheDirIgnoresADotAnsibleSymlinkOutOfTheCheckout(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_link_' . uniqid('', true);
        mkdir($dir . '/checkout', 0o755, true);
        mkdir($dir . '/outside');
        symlink($dir . '/outside', $dir . '/checkout/.ansible');
        $result = '';

        try {
            $result = $this->ensureCacheDirOf($dir . '/checkout');

            $this->assertStringStartsWith(sys_get_temp_dir() . '/ansilume-ansible-', $result);
            $this->assertSame(['.', '..'], scandir($dir . '/outside'));
        } finally {
            unlink($dir . '/checkout/.ansible');
            rmdir($dir . '/checkout');
            rmdir($dir . '/outside');
            rmdir($dir);
            self::removeFallback($result);
        }
    }

    /**
     * Review finding: execute() caught only a RuntimeException, so a warning
     * while it prepared the environment, as of a cache directory that
     * cannot be created, failed Run Lint with a server error. Lint did not
     * run, and the output says why.
     */
    public function testAWarningWhilePreparingTheEnvironmentIsNotRun(): void
    {
        $svc = new class extends LintService {
            /** @return array{0: string, 1: int} */
            public function callExecute(string $cwd): array
            {
                return $this->execute(null, $cwd);
            }

            protected function buildProcessEnv(string $cwd, array $vaultOverrides = []): array
            {
                throw new \yii\base\ErrorException('mkdir(): File exists');
            }
        };

        $this->assertSame([sprintf(LintService::NOT_RUN, 'mkdir(): File exists'), -1], $svc->callExecute(sys_get_temp_dir()));
    }

    private function ensureCacheDirOf(string $cwd): string
    {
        $svc = new class extends LintService {
            public function callEnsureCacheDir(string $cwd): string
            {
                return $this->ensureCacheDir($cwd);
            }
        };

        return $svc->callEnsureCacheDir($cwd);
    }

    public function testEnsureCacheDirFallbackIsDeterministicPerCwd(): void
    {
        $dir = sys_get_temp_dir() . '/ansilume_lint_cache_det_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/.ansible', '');
        $first = '';

        try {
            $svc = new class extends LintService {
                public function callEnsureCacheDir(string $cwd): string
                {
                    return $this->ensureCacheDir($cwd);
                }
            };

            $first  = $svc->callEnsureCacheDir($dir);
            $second = $svc->callEnsureCacheDir($dir);

            $this->assertSame(
                $first,
                $second,
                'Fallback must hash the CWD so repeat calls reuse the same cache dir.'
            );
        } finally {
            unlink($dir . '/.ansible');
            rmdir($dir);
            self::removeFallback($first);
        }
    }

    /**
     * Regression (PHP 8.3): proc_open() reports an ansible-lint it cannot
     * start, or a project directory it may not enter, with a warning
     * (posix_spawn), which threw: the Lint action answered 500. For the
     * directory PHP 8.2 ran ansible-lint in PHP's own working directory and
     * stored the findings of Ansilume's own files as the project's. Lint now
     * did not run, and the output says why.
     */
    public function testAnAnsibleLintThatCannotStartDidNotRun(): void
    {
        $cwd = sys_get_temp_dir() . '/ansilume_lint_not_started_' . uniqid('', true);
        mkdir($cwd);
        $svc = new class extends LintService {
            /** @return array{0: string, 1: int} */
            public function lint(string $cwd): array
            {
                return $this->execute(null, $cwd);
            }
        };

        $path = ProcessStartFailure::emptyPath();
        try {
            $result = $svc->lint($cwd);
        } finally {
            $path->restore();
            $this->removeDir($cwd);
        }

        $this->assertSame([sprintf(LintService::NOT_RUN, sprintf(ProcessStarter::NOT_STARTED, 'ansible-lint', ProcessStartFailure::NO_SUCH_FILE)), -1], $result);
    }

    /**
     * Review finding: the tests left the fallback cache directory that
     * ensureCacheDir() made for their checkout in the temporary directory,
     * a new one on every run. $result is the directory it returned.
     */
    private static function removeFallback(string $result): void
    {
        if (str_starts_with($result, sys_get_temp_dir() . '/ansilume-ansible-') && is_dir($result)) {
            rmdir($result);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            // A symlink is removed, never followed: it can lead out of $dir.
            is_dir($path) && !is_link($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
