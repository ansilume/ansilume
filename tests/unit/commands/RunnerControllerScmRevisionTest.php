<?php

declare(strict_types=1);

namespace app\tests\unit\commands;

use app\commands\RunnerController;
use app\components\RunnerHttpClient;
use app\components\RunnerVaultMode;
use app\helpers\FileHelper;
use app\tests\unit\GitRemoteFixture;
use PHPUnit\Framework\TestCase;

/**
 * The runner reports the commit a job of a git project ran with the job's
 * completion (scm_revision of POST /api/runner/v1/jobs/<id>/complete): the
 * commit its checkout is at after its own sync, read from the checkout's
 * .git (GitHeadReader). Every completion that follows a successful sync
 * carries it, also one that fails the job before the playbook runs; a
 * manual project, whose directory the runner does not sync, and a failed
 * sync report none, so the body is as before.
 *
 * Runs RunnerController::executeJob with real git against a local
 * repository and a real process (sh instead of ansible-playbook), and
 * records what the runner posts back.
 */
class RunnerControllerScmRevisionTest extends TestCase
{
    private string $dir;

    private GitRemoteFixture $git;

    private string $remote;

    /** @var list<array{path: string, body: array<string, mixed>}> */
    private array $posts = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runner_scm_revision_' . uniqid('', true);
        mkdir($this->dir . '/tmp', 0o700, true);
        $this->git = new GitRemoteFixture($this->dir . '/git');
        $this->remote = $this->dir . '/git/remote.git';
        $this->git->git(['init', '-q', '--bare', '-b', 'main', $this->remote]);
        $this->pushChange("first\n");
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->dir);
    }

    public function testTheCompletionReportsTheCommitOfTheFreshClone(): void
    {
        $this->executeJob($this->controller(), $this->gitPayload());

        $this->assertSame(
            ['exit_code' => 0, 'has_changes' => false, 'timed_out' => false, 'scm_revision' => $this->head()],
            $this->completion()
        );
    }

    /**
     * The next job pulls the commit pushed since, and reports that one, not
     * the one the checkout was at before.
     */
    public function testTheCompletionReportsTheCommitAfterThePull(): void
    {
        $controller = $this->controller();
        $this->executeJob($controller, $this->gitPayload());
        $first = $this->head();
        $this->pushChange("second\n");
        $second = $this->head();
        $this->assertNotSame($first, $second);
        $this->posts = [];

        $this->executeJob($controller, $this->gitPayload());

        $this->assertSame($second, $this->completion()['scm_revision'] ?? null);
        $this->assertSame("second\n", file_get_contents($this->dir . '/checkout/README.md'), 'the job ran the pulled commit');
    }

    /**
     * A git project whose repository is SHA-256 reports its 64 hex digits.
     */
    public function testASha256RepositoryReportsItsLongCommit(): void
    {
        $this->remote = $this->dir . '/git/remote-sha256.git';
        $this->git->git(['init', '-q', '--bare', '-b', 'main', '--object-format=sha256', $this->remote]);
        $this->pushChange("first\n");

        $this->executeJob($this->controller(), $this->gitPayload());

        $commit = $this->completion()['scm_revision'] ?? null;
        $this->assertSame($this->head(), $commit);
        $this->assertIsString($commit);
        $this->assertSame(64, strlen($commit));
    }

    /**
     * A failure after the sync (here: the vault settings cannot be
     * prepared) ends the job before the playbook runs; the checkout was at
     * the commit, so the completion names it.
     */
    public function testAFailureAfterTheSyncReportsTheCommit(): void
    {
        $this->executeJob($this->controller(vaultFailure: 'The vault settings could not be prepared.'), $this->gitPayload());

        $this->assertSame(['exit_code' => 1, 'has_changes' => false, 'scm_revision' => $this->head()], $this->completion());
        $this->assertSame('The vault settings could not be prepared.', $this->postsTo('/api/runner/v1/jobs/7/logs')[0]['content'] ?? null);
    }

    /**
     * The job's private directory cannot be created (RunnerController::
     * JOB_FILES_FAILED): the job fails after the sync, with the commit.
     */
    public function testAJobWhoseFilesCannotBeCreatedReportsTheCommit(): void
    {
        $this->executeJob($this->controller(temp: $this->dir . '/missing'), $this->gitPayload());

        $this->assertSame(['exit_code' => 1, 'has_changes' => false, 'scm_revision' => $this->head()], $this->completion());
        $this->assertSame(RunnerController::JOB_FILES_FAILED, $this->postsTo('/api/runner/v1/jobs/7/logs')[0]['content'] ?? null);
    }

    /**
     * A failed sync reports no commit: the job did not run, and whatever the
     * directory holds is not what it would have run.
     */
    public function testAFailedSyncReportsNoCommit(): void
    {
        $this->executeJob($this->controller(), ['scm_url' => $this->dir . '/git/missing.git'] + $this->gitPayload());

        $this->assertSame(['exit_code' => 1, 'has_changes' => false], $this->completion());
        $this->assertStringContainsString('Git sync failed', (string)($this->postsTo('/api/runner/v1/jobs/7/logs')[0]['content'] ?? ''));
    }

    /**
     * A manual project's directory is not synced, and its commit is not
     * reported, also when the directory is a git checkout.
     */
    public function testAManualProjectReportsNoCommitAlsoWhenItsDirectoryIsACheckout(): void
    {
        $this->git->git(['clone', '-q', $this->remote, $this->dir . '/checkout']);
        $this->assertFileExists($this->dir . '/checkout/.git/HEAD');

        $this->executeJob($this->controller(), ['scm_type' => 'manual'] + $this->gitPayload());

        $this->assertSame(['exit_code' => 0, 'has_changes' => false, 'timed_out' => false], $this->completion());
    }

    /**
     * A git project without a repository URL is not synced, as before
     * (RunnerProjectSync::syncs()), and reports no commit.
     */
    public function testAGitProjectWithoutARepositoryUrlReportsNoCommit(): void
    {
        $this->git->git(['clone', '-q', $this->remote, $this->dir . '/checkout']);

        $this->executeJob($this->controller(), ['scm_url' => ''] + $this->gitPayload());

        $this->assertSame(['exit_code' => 0, 'has_changes' => false, 'timed_out' => false], $this->completion());
    }

    /**
     * A checkout whose commit cannot be read (an unborn branch, as a
     * repository without commits leaves it) reports none rather than a
     * value of another shape.
     */
    public function testACheckoutWithoutACommitReportsNone(): void
    {
        $controller = $this->controller(afterSync: function (): void {
            file_put_contents($this->dir . '/checkout/.git/HEAD', "ref: refs/heads/unborn\n");
        });

        $this->executeJob($controller, $this->gitPayload());

        $this->assertSame(['exit_code' => 0, 'has_changes' => false, 'timed_out' => false], $this->completion());
    }

    // -- Helpers ------------------------------------------------------------------

    /**
     * A runner whose HTTP client records the posts; $vaultFailure makes the
     * vault settings fail with that message, $temp is where the jobs'
     * private directories go, $afterSync runs after a successful sync.
     */
    private function controller(?string $vaultFailure = null, ?string $temp = null, ?\Closure $afterSync = null): RunnerController
    {
        $http = $this->createMock(RunnerHttpClient::class);
        $http->method('post')->willReturnCallback(function (string $path, array $body): array {
            $this->posts[] = ['path' => $path, 'body' => $body];
            return ['ok' => true];
        });

        return new class ('runner', \Yii::$app, $http, $temp ?? $this->dir . '/tmp', $vaultFailure, $afterSync) extends RunnerController {
            public function __construct(
                $id,
                $module,
                RunnerHttpClient $http,
                private readonly string $temp,
                private readonly ?string $vaultFailure,
                private readonly ?\Closure $afterSync
            ) {
                parent::__construct($id, $module);
                $this->http = $http;
            }

            protected function syncProject(#[\SensitiveParameter] array $payload): ?string
            {
                $error = parent::syncProject($payload);
                if ($error === null && $this->afterSync !== null) {
                    ($this->afterSync)();
                }

                return $error;
            }

            protected function vaultMode(#[\SensitiveParameter] array $payload): RunnerVaultMode
            {
                if ($this->vaultFailure !== null) {
                    throw new \RuntimeException($this->vaultFailure);
                }

                return parent::vaultMode($payload);
            }

            protected function tempDirectory(): string
            {
                return $this->temp;
            }

            public function stdout($string): int
            {
                return 0;
            }

            public function stderr($string): int
            {
                return 0;
            }
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function executeJob(RunnerController $controller, array $payload): void
    {
        $method = new \ReflectionMethod(RunnerController::class, 'executeJob');
        $method->invoke($controller, 7, $payload);
    }

    /**
     * A job of a git project whose repository is the local one, checked out
     * to checkout/, whose command exits 0.
     *
     * @return array<string, mixed>
     */
    private function gitPayload(): array
    {
        return [
            'job_id' => 7,
            'scm_type' => 'git',
            'scm_url' => $this->remote,
            'scm_branch' => 'main',
            'project_path' => $this->dir . '/checkout',
            'inventory_type' => 'file',
            'command' => ['sh', '-c', 'exit 0'],
            'credentials' => [],
            'timeout_minutes' => 1,
        ];
    }

    /** The commit the main branch of the local repository is at. */
    private function head(): string
    {
        return trim($this->git->git(['-C', $this->remote, 'rev-parse', 'main']));
    }

    private function pushChange(string $readme): void
    {
        $work = $this->dir . '/git/work-' . uniqid();
        $this->git->git(['clone', '-q', $this->remote, $work]);
        file_put_contents($work . '/README.md', $readme);
        $this->git->git(['-C', $work, 'add', 'README.md']);
        $this->git->git(['-C', $work, 'commit', '-q', '-m', 'change']);
        $this->git->git(['-C', $work, 'push', '-q', 'origin', 'HEAD:main']);
        FileHelper::removeDirectory($work);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function postsTo(string $path): array
    {
        $bodies = [];
        foreach ($this->posts as $post) {
            if ($post['path'] === $path) {
                $bodies[] = $post['body'];
            }
        }

        return $bodies;
    }

    /**
     * The one completion the runner posted.
     *
     * @return array<string, mixed>
     */
    private function completion(): array
    {
        $completions = $this->postsTo('/api/runner/v1/jobs/7/complete');
        $this->assertCount(1, $completions);

        return $completions[0];
    }
}
