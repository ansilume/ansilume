<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\components\AnsiblePathRules;
use app\components\ProjectCheckout;
use app\components\SurveyDefinition;
use app\models\ApprovalRequest;
use app\models\Project;
use app\services\CredentialResolutionException;
use app\services\JobClaimRefusedException;
use app\services\JobClaimService;
use PHPUnit\Framework\TestCase;
use yii\db\BaseActiveRecord;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for JobClaimService::buildExecutionPayload() — pure payload assembly logic.
 * claim() is DB-dependent and covered by integration tests.
 *
 * All tests use an anonymous subclass that stubs out the DB lookups
 * (project, SCM, inventory, credentials) so no database is required.
 */
class JobClaimServiceTest extends TestCase
{
    /** The job template of every job makeJob() makes. */
    private const JOB_TEMPLATE_ID = 7;

    /**
     * Default no-DB service: returns a fixed project path, static localhost inventory, and optional credential.
     *
     * @param array{scm_type: string, scm_url: string|null, scm_branch: string|null}|null $scm
     * @param 'ansilume'|'repository' $vaultSource
     */
    private function makeService(
        string $projectPath = '/var/projects/default',
        ?array $inventory = null,
        ?array $credential = null,
        ?array $scm = null,
        string $vaultSource = Project::VAULT_SOURCE_ANSILUME,
    ): JobClaimService {
        $inv = $inventory ?? ['type' => 'static', 'content' => "localhost\n", 'path' => null];
        $scmData = $scm ?? ['scm_type' => 'manual', 'scm_url' => null, 'scm_branch' => null, 'scm_credential' => null];

        return new class ($projectPath, $inv, $credential, $scmData, $vaultSource) extends JobClaimService {
            public function __construct(
                private readonly string $projectPath,
                private readonly array $inv,
                private readonly ?array $cred,
                private readonly array $scmData,
                private readonly string $vaultSource,
            ) {
            }

            protected function checkClaimable(\app\models\Job $job, array $raw): void
            {
                // no approval gate in unit tests (no DB)
            }

            protected function resolveProjectPath(array $payload): string
            {
                return $this->projectPath;
            }

            protected function resolveProjectScm(array $payload): array
            {
                return $this->scmData;
            }

            protected function resolveVaultPasswordSource(array $payload): string
            {
                return $this->vaultSource;
            }

            protected function resolveInventory(array $payload): array
            {
                return $this->inv;
            }

            protected function resolveTemplateCredentials(array $raw): array
            {
                return ['credential' => $this->cred, 'credentials' => $this->cred !== null ? [$this->cred] : []];
            }

            protected function storeExecutionCommand(\app\models\Job $job, array $command): void
            {
                // no-op in unit tests (no DB)
            }
        };
    }

    /**
     * A job whose credential cannot be resolved must not get a payload or a
     * stored command; the exception reaches claimNextPayload(), which fails
     * the job.
     */
    public function testACredentialResolutionFailureStopsThePayload(): void
    {
        $service = new class extends JobClaimService {
            public bool $commandStored = false;

            protected function checkClaimable(\app\models\Job $job, array $raw): void
            {
            }

            protected function resolveInventory(array $payload): array
            {
                return ['type' => 'static', 'content' => "localhost\n", 'path' => null];
            }

            protected function resolveProjectPath(array $payload): string
            {
                return '/var/projects/1';
            }

            protected function resolveTemplateCredentials(array $raw): array
            {
                throw CredentialResolutionException::fromFailures([
                    ['id' => 7, 'name' => 'gone', 'role' => 'primary', 'reason' => CredentialResolutionException::REASON_MISSING],
                ]);
            }

            protected function storeExecutionCommand(\app\models\Job $job, array $command): void
            {
                $this->commandStored = true;
            }
        };

        try {
            $service->buildExecutionPayload($this->makeJob(1, ['credential_id' => 7]));
            $this->fail('expected a CredentialResolutionException');
        } catch (CredentialResolutionException $e) {
            $this->assertStringContainsString('Credential #7 "gone" (primary) no longer exists.', $e->getMessage());
        }
        $this->assertFalse($service->commandStored);
    }

    /**
     * The approval, the inventory and the project's directory are checked
     * before the credentials are resolved, so a job that must not run fails
     * before any credential is decrypted (JobClaimGate,
     * JobClaimService::resolveInventory(), resolveProjectPath()).
     */
    public function testTheClaimChecksTheApprovalThenTheInventoryThenTheDirectoryThenTheCredentials(): void
    {
        $service = $this->spyService(null);

        $payload = $service->buildExecutionPayload($this->makeJob(1, ['inventory_id' => 3, 'credential_id' => 5]));

        $this->assertSame(1, $payload['job_id']);
        $this->assertSame(
            ['checkClaimable', 'resolveInventory', 'resolveProjectPath', 'resolveTemplateCredentials', 'resolveProjectScm'],
            $service->calls
        );
        $this->assertTrue($service->commandStored);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function refusingStepProvider(): array
    {
        return [
            'the approval' => ['checkClaimable', JobClaimRefusedException::REASON_NOT_APPROVED, ['checkClaimable']],
            'the inventory' => [
                'resolveInventory',
                JobClaimRefusedException::REASON_INVENTORY_MISSING,
                ['checkClaimable', 'resolveInventory'],
            ],
            'the project\'s directory' => [
                'resolveProjectPath',
                JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED,
                ['checkClaimable', 'resolveInventory', 'resolveProjectPath'],
            ],
        ];
    }

    /**
     * A refusal of the approval, of the inventory or of the project's
     * directory stops the payload before any credential is resolved, and no
     * command is stored.
     *
     * @param list<string> $calls
     */
    #[DataProvider('refusingStepProvider')]
    public function testARefusalStopsThePayloadBeforeAnyCredentialIsResolved(string $refusingStep, string $reason, array $calls): void
    {
        $service = $this->spyService($refusingStep);

        try {
            $service->buildExecutionPayload($this->makeJob(1, ['inventory_id' => 3, 'credential_id' => 5]));
            $this->fail('expected a JobClaimRefusedException');
        } catch (JobClaimRefusedException $e) {
            $this->assertSame($reason, $e->reason);
        }
        $this->assertSame($calls, $service->calls, 'nothing after the refusal runs, no credential is resolved');
        $this->assertFalse($service->commandStored);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedPlaybookOrLimitProvider(): array
    {
        $playbook = sprintf(JobClaimRefusedException::PLAYBOOK_REFUSED, SurveyDefinition::quote('../2/site.yml'), AnsiblePathRules::PARENT_SEGMENT);
        $limit = sprintf(JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED, SurveyDefinition::quote('@/var/www/.env'), AnsiblePathRules::LIMIT_FILE);

        return [
            'a playbook with a ".." segment' => [['playbook' => '../2/site.yml'], $playbook],
            'a limit that reads a file' => [['playbook' => 'site.yml', 'limit' => '@/var/www/.env'], $limit],
            'both: the playbook first' => [['playbook' => '../2/site.yml', 'limit' => '@/var/www/.env'], $playbook],
        ];
    }

    /**
     * regression: the claim joined a ".." playbook onto the job's directory
     * and handed an "@" limit to --limit. Both are refused after the
     * project's directory is known and before any credential is resolved,
     * and no command is stored.
     *
     * @param array<string, mixed> $raw
     */
    #[DataProvider('refusedPlaybookOrLimitProvider')]
    public function testRegressionAPlaybookOrALimitIsRefusedBeforeAnyCredentialIsResolved(array $raw, string $message): void
    {
        $service = $this->spyService(null);

        try {
            $service->buildExecutionPayload($this->makeJob(1, $raw + ['inventory_id' => 3, 'credential_id' => 5]));
            $this->fail('expected a JobClaimRefusedException');
        } catch (JobClaimRefusedException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame(['checkClaimable', 'resolveInventory', 'resolveProjectPath'], $service->calls);
        $this->assertFalse($service->commandStored);
    }

    /**
     * A refused playbook records the job's template, and so does a refused
     * limit that the job template gave; a refused limit given at launch
     * nothing else.
     */
    public function testTheRefusalsOfThePlaybookAndTheLimitRecordWhatJobFinishedNeeds(): void
    {
        $refusals = [];
        $jobs = [
            $this->makeJob(1, ['playbook' => 'a/../b.yml']),
            $this->makeJob(1, ['limit' => 'web:@x']),
            $this->makeJob(1, ['limit' => 'web:@x'], self::JOB_TEMPLATE_ID, 'web:@x'),
        ];
        foreach ($jobs as $job) {
            try {
                $this->spyService(null)->buildExecutionPayload($job);
            } catch (JobClaimRefusedException $e) {
                $refusals[] = $e->auditContext();
            }
        }

        $this->assertSame(
            [
                ['claim_refusal' => JobClaimRefusedException::REASON_PLAYBOOK_REFUSED, 'job_template_id' => self::JOB_TEMPLATE_ID],
                ['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED, 'job_template_id' => self::JOB_TEMPLATE_ID],
                ['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED],
            ],
            $refusals
        );
    }

    /**
     * Which job a refused limit names: the limit the job was launched with
     * when the job record has one (LIMIT_REFUSED: launch again with another
     * limit); else its job template's, which a schedule, a workflow job step
     * and a launch with an empty limit run with (TEMPLATE_LIMIT_REFUSED:
     * change the job template's Limit). A job without a template records
     * none.
     *
     * regression (review of 2.16.1): every refused limit said to launch
     * again with another limit, which a schedule cannot do.
     *
     * @return array<string, array{0: string|null, 1: int|null, 2: string, 3: array<string, int|string>}>
     */
    public static function refusedLimitSourceProvider(): array
    {
        $reason = ['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED];

        return [
            'given at launch' => ['@/etc/passwd', self::JOB_TEMPLATE_ID, JobClaimRefusedException::LIMIT_REFUSED, $reason],
            'the template\'s: none at launch' => [null, self::JOB_TEMPLATE_ID, JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED, $reason + ['job_template_id' => self::JOB_TEMPLATE_ID]],
            'the template\'s: empty at launch' => ['', self::JOB_TEMPLATE_ID, JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED, $reason + ['job_template_id' => self::JOB_TEMPLATE_ID]],
            'the template\'s, of a job without a template' => [null, null, JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED, $reason],
        ];
    }

    /**
     * @param array<string, int|string> $context
     */
    #[DataProvider('refusedLimitSourceProvider')]
    public function testRegressionARefusedLimitSaysWhereToChangeIt(?string $recorded, ?int $templateId, string $format, array $context): void
    {
        $service = $this->spyService(null);

        try {
            $service->buildExecutionPayload($this->makeJob(1, ['limit' => '@/etc/passwd'], $templateId, $recorded));
            $this->fail('expected a JobClaimRefusedException');
        } catch (JobClaimRefusedException $e) {
            $this->assertSame(sprintf($format, SurveyDefinition::quote('@/etc/passwd'), AnsiblePathRules::LIMIT_FILE), $e->getMessage());
            $this->assertSame($context, $e->auditContext());
        }
        $this->assertSame(['checkClaimable', 'resolveInventory', 'resolveProjectPath'], $service->calls, 'no credential is resolved');
    }

    /**
     * A job without a template (buildExecutionPayload() is public; the
     * claim takes only jobs of a live template) records none.
     */
    public function testARefusedPlaybookOfAJobWithoutATemplateRecordsNone(): void
    {
        try {
            $this->spyService(null)->buildExecutionPayload($this->makeJob(1, ['playbook' => '..'], null));
            $this->fail('expected a JobClaimRefusedException');
        } catch (JobClaimRefusedException $e) {
            $this->assertSame(['claim_refusal' => JobClaimRefusedException::REASON_PLAYBOOK_REFUSED], $e->auditContext());
        }
    }

    /**
     * The project's directory comes before the playbook: a job of a refused
     * manual directory says so, whatever its playbook.
     */
    public function testTheDirectoryIsRefusedBeforeThePlaybook(): void
    {
        $service = $this->spyService('resolveProjectPath');

        try {
            $service->buildExecutionPayload($this->makeJob(1, ['playbook' => '../2/site.yml', 'limit' => '@x']));
            $this->fail('expected a JobClaimRefusedException');
        } catch (JobClaimRefusedException $e) {
            $this->assertSame(JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED, $e->reason);
        }
    }

    /**
     * A limit Ansible reads as host patterns runs as before; an empty one
     * adds no --limit. The default playbook (none recorded) is accepted.
     */
    public function testALimitWithoutAnAtRunsAsBefore(): void
    {
        foreach (['web:!db', '~web[0-9]', 'all', ''] as $limit) {
            $payload = $this->makeService('/var/projects/1')->buildExecutionPayload($this->makeJob(1, ['limit' => $limit]));

            $this->assertSame($limit, $payload['limit']);
            $this->assertSame('/var/projects/1/site.yml', $payload['playbook_path']);
            $flag = array_search('--limit', $payload['command'], true);
            $this->assertSame($limit === '' ? null : $limit, $flag === false ? null : $payload['command'][$flag + 1], $limit);
        }
        // A launch record written by hand may hold a number: it holds no "@".
        $this->assertSame('5', $this->makeService()->buildExecutionPayload($this->makeJob(1, ['limit' => 5]))['limit']);
    }

    /**
     * A playbook with a leading "/" runs from the project root, as before;
     * a ".." inside a segment name is no parent segment.
     */
    public function testAPlaybookWithALeadingSlashRunsFromTheProjectRoot(): void
    {
        $service = $this->makeService('/var/projects/42/');

        $this->assertSame('/var/projects/42/site.yml', $service->buildExecutionPayload($this->makeJob(1, ['playbook' => '/site.yml']))['playbook_path']);
        $this->assertSame('/var/projects/42/a..b/site.yml', $service->buildExecutionPayload($this->makeJob(1, ['playbook' => 'a..b/site.yml']))['playbook_path']);
    }

    /**
     * regression: the runner got a file or dynamic inventory's source path
     * as stored and read it relative to its own working directory, which is
     * not the job's directory when that does not exist on the runner. It
     * gets it joined onto the job's directory, like the playbook, in
     * inventory_path and in the command's -i. (resolveInventory() refuses a
     * source path that leads out, a leading "~" or a "," among them, before.)
     */
    public function testRegressionTheSourcePathOfAnInventoryIsJoinedOntoTheJobsDirectory(): void
    {
        $cases = [
            'inventories/prod.yml' => '/var/projects/1/inventories/prod.yml',
            'inv~/hosts' => '/var/projects/1/inv~/hosts',
            'inv..prod/hosts' => '/var/projects/1/inv..prod/hosts',
        ];
        foreach ($cases as $path => $joined) {
            $service = $this->makeService('/var/projects/1/', ['type' => 'file', 'content' => null, 'path' => $path]);

            $payload = $service->buildExecutionPayload($this->makeJob(1, ['playbook' => 'site.yml']));

            $this->assertSame('file', $payload['inventory_type']);
            $this->assertSame($joined, $payload['inventory_path']);
            $flag = array_search('-i', $payload['command'], true);
            $this->assertNotFalse($flag);
            $this->assertSame($joined, $payload['command'][$flag + 1]);
        }
    }

    /**
     * A dynamic inventory without a source path (its repository names its
     * inventory) still gets no -i: no directory is made its source.
     */
    public function testAnInventoryWithoutASourcePathGetsNoInventoryArgument(): void
    {
        foreach ([null, ''] as $path) {
            $service = $this->makeService('/var/projects/1', ['type' => 'file', 'content' => null, 'path' => $path]);

            $payload = $service->buildExecutionPayload($this->makeJob(1, ['playbook' => 'site.yml']));

            $this->assertSame($path, $payload['inventory_path']);
            $this->assertNotContains('-i', $payload['command']);
        }
    }

    public function testThePayloadCarriesEveryCredentialInOrder(): void
    {
        $primary = ['credential_type' => 'ssh_key', 'username' => 'deploy', 'env_var_name' => null, 'secrets' => ['private_key' => 'k']];
        $token = ['credential_type' => 'token', 'username' => null, 'env_var_name' => 'API_TOKEN', 'secrets' => ['token' => 't']];
        $service = new class ($primary, $token) extends JobClaimService {
            /**
             * @param array<string, mixed> $primary
             * @param array<string, mixed> $token
             */
            public function __construct(private readonly array $primary, private readonly array $token)
            {
            }

            protected function checkClaimable(\app\models\Job $job, array $raw): void
            {
            }

            protected function resolveTemplateCredentials(array $raw): array
            {
                return ['credential' => $this->primary, 'credentials' => [$this->primary, $this->token]];
            }

            protected function resolveProjectPath(array $payload): string
            {
                return '/var/projects/1';
            }

            protected function resolveProjectScm(array $payload): array
            {
                return ['scm_type' => 'manual', 'scm_url' => null, 'scm_branch' => null, 'scm_credential' => null];
            }

            protected function resolveVaultPasswordSource(array $payload): string
            {
                return Project::VAULT_SOURCE_ANSILUME;
            }

            protected function resolveInventory(array $payload): array
            {
                return ['type' => 'static', 'content' => "localhost\n", 'path' => null];
            }

            protected function storeExecutionCommand(\app\models\Job $job, array $command): void
            {
            }
        };

        $payload = $service->buildExecutionPayload($this->makeJob(1, ['credential_id' => 1, 'credential_ids' => [1, 2]]));

        $this->assertSame($primary, $payload['credential']);
        $this->assertSame([$primary, $token], $payload['credentials']);
    }

    public function testPayloadContainsJobId(): void
    {
        $job     = $this->makeJob(1, []);
        $payload = $this->makeService()->buildExecutionPayload($job);
        $this->assertSame(1, $payload['job_id']);
    }

    public function testPayloadDefaultsWhenRunnerPayloadIsEmpty(): void
    {
        $job     = $this->makeJob(5, []);
        $payload = $this->makeService()->buildExecutionPayload($job);
        $this->assertSame(0, $payload['verbosity']);
        $this->assertSame(5, $payload['forks']);
        $this->assertFalse($payload['become']);
        $this->assertSame('sudo', $payload['become_method']);
        $this->assertSame('root', $payload['become_user']);
        $this->assertNull($payload['limit']);
        $this->assertNull($payload['tags']);
        $this->assertNull($payload['skip_tags']);
        $this->assertNull($payload['extra_vars']);
        $this->assertFalse($payload['check_mode']);
    }

    public function testPayloadMapsRunnerPayloadFields(): void
    {
        $raw = [
            'playbook'     => 'deploy.yml',
            'verbosity'    => 2,
            'forks'        => 10,
            'become'       => true,
            'become_method' => 'su',
            'become_user'  => 'deploy',
            'limit'        => 'webservers',
            'tags'         => 'app',
            'skip_tags'    => 'slow',
            'extra_vars'   => '{"env":"prod"}',
        ];
        $job     = $this->makeJob(3, $raw);
        $payload = $this->makeService()->buildExecutionPayload($job);

        $this->assertSame(2, $payload['verbosity']);
        $this->assertSame(10, $payload['forks']);
        $this->assertTrue($payload['become']);
        $this->assertSame('su', $payload['become_method']);
        $this->assertSame('deploy', $payload['become_user']);
        $this->assertSame('webservers', $payload['limit']);
        $this->assertSame('app', $payload['tags']);
        $this->assertSame('slow', $payload['skip_tags']);
        $this->assertSame('{"env":"prod"}', $payload['extra_vars']);
    }

    public function testPlaybookPathCombinesProjectPathAndPlaybook(): void
    {
        $raw     = ['project_id' => 42, 'playbook' => 'site.yml'];
        $job     = $this->makeJob(1, $raw);
        $service = $this->makeService('/var/projects/42');

        $payload = $service->buildExecutionPayload($job);
        $this->assertSame('/var/projects/42/site.yml', $payload['playbook_path']);
    }

    public function testStaticInventoryTypeAndContent(): void
    {
        $raw     = ['inventory_id' => 1, 'playbook' => 'site.yml'];
        $job     = $this->makeJob(1, $raw);
        $service = $this->makeService(
            inventory: ['type' => 'static', 'content' => "web1\nweb2\n", 'path' => null]
        );

        $payload = $service->buildExecutionPayload($job);
        $this->assertSame('static', $payload['inventory_type']);
        $this->assertSame("web1\nweb2\n", $payload['inventory_content']);
        $this->assertNull($payload['inventory_path']);
    }

    public function testPayloadContainsNullCredentialWhenNoCredentialId(): void
    {
        $job = $this->makeJob(1, []);
        $payload = $this->makeService()->buildExecutionPayload($job);
        $this->assertNull($payload['credential']);
    }

    public function testPayloadContainsCredentialDataWhenPresent(): void
    {
        $cred = [
            'credential_type' => 'ssh_key',
            'username' => 'deploy',
            'secrets' => ['private_key' => 'test-key'],
        ];
        $job = $this->makeJob(1, ['credential_id' => 5]);
        $payload = $this->makeService(credential: $cred)->buildExecutionPayload($job);

        $this->assertSame('ssh_key', $payload['credential']['credential_type']);
        $this->assertSame('deploy', $payload['credential']['username']);
        $this->assertSame('test-key', $payload['credential']['secrets']['private_key']);
    }

    public function testPayloadContainsCommandArray(): void
    {
        $raw = ['playbook' => 'site.yml'];
        $job = $this->makeJob(1, $raw);
        $payload = $this->makeService('/var/projects/1')->buildExecutionPayload($job);

        $this->assertIsArray($payload['command']);
        $this->assertSame('ansible-playbook', $payload['command'][0]);
        $this->assertContains('/var/projects/1/site.yml', $payload['command']);
    }

    public function testCommandIncludesAllFlags(): void
    {
        $raw = [
            'playbook' => 'deploy.yml',
            'verbosity' => 2,
            'forks' => 10,
            'become' => true,
            'become_method' => 'su',
            'become_user' => 'deploy',
            'limit' => 'webservers',
            'tags' => 'app',
            'skip_tags' => 'slow',
            'extra_vars' => '{"env":"prod"}',
        ];
        $job = $this->makeJob(1, $raw);
        $service = $this->makeService(
            '/var/projects/1',
            ['type' => 'file', 'content' => null, 'path' => 'inventories/hosts.ini'],
        );
        $payload = $service->buildExecutionPayload($job);
        $cmd = $payload['command'];

        $this->assertContains('-vv', $cmd);
        $this->assertContains('--forks', $cmd);
        $this->assertContains('10', $cmd);
        $this->assertContains('--become', $cmd);
        $this->assertContains('--become-method', $cmd);
        $this->assertContains('su', $cmd);
        $this->assertContains('--become-user', $cmd);
        $this->assertContains('deploy', $cmd);
        $this->assertContains('--limit', $cmd);
        $this->assertContains('webservers', $cmd);
        $this->assertContains('--tags', $cmd);
        $this->assertContains('app', $cmd);
        $this->assertContains('--skip-tags', $cmd);
        $this->assertContains('slow', $cmd);
        $this->assertContains('--extra-vars', $cmd);
        $this->assertContains('{"env":"prod"}', $cmd);
        $this->assertContains('-i', $cmd);
        $this->assertContains('/var/projects/1/inventories/hosts.ini', $cmd);
    }

    public function testCheckModeDefaultsToFalse(): void
    {
        $job = $this->makeJob(1, []);
        $payload = $this->makeService()->buildExecutionPayload($job);
        $this->assertFalse($payload['check_mode']);
        $this->assertNotContains('--check', $payload['command']);
    }

    public function testCheckModeTrueAddsFlags(): void
    {
        $raw = ['playbook' => 'site.yml', 'check_mode' => true];
        $job = $this->makeJob(1, $raw);
        $payload = $this->makeService()->buildExecutionPayload($job);
        $this->assertTrue($payload['check_mode']);
        $this->assertContains('--check', $payload['command']);
        $this->assertContains('--diff', $payload['command']);
    }

    public function testCommandUsesInventoryPlaceholderForStatic(): void
    {
        $raw = ['playbook' => 'site.yml'];
        $job = $this->makeJob(1, $raw);
        $service = $this->makeService(
            inventory: ['type' => 'static', 'content' => "web1\n", 'path' => null],
        );
        $payload = $service->buildExecutionPayload($job);

        $this->assertContains('__INVENTORY_TMP__', $payload['command']);
    }

    public function testPayloadContainsScmFieldsForGitProject(): void
    {
        $job = $this->makeJob(1, []);
        $service = $this->makeService(scm: [
            'scm_type' => 'git',
            'scm_url' => 'https://github.com/example/repo.git',
            'scm_branch' => 'main',
            'scm_credential' => null,
        ]);

        $payload = $service->buildExecutionPayload($job);

        $this->assertSame('git', $payload['scm_type']);
        $this->assertSame('https://github.com/example/repo.git', $payload['scm_url']);
        $this->assertSame('main', $payload['scm_branch']);
        $this->assertNull($payload['scm_credential']);
    }

    public function testPayloadContainsScmFieldsForManualProject(): void
    {
        $job = $this->makeJob(1, []);
        $service = $this->makeService(scm: [
            'scm_type' => 'manual',
            'scm_url' => null,
            'scm_branch' => null,
            'scm_credential' => null,
        ]);

        $payload = $service->buildExecutionPayload($job);

        $this->assertSame('manual', $payload['scm_type']);
        $this->assertNull($payload['scm_url']);
        $this->assertNull($payload['scm_branch']);
    }

    /**
     * Regression: private git repos need the SCM credential to reach the
     * runner. Before this fix the runner received scm_url but no
     * credential, so the clone failed with "Host key verification failed"
     * (SSH) or "Authentication failed" (HTTPS), depending on the repo URL.
     */
    public function testPayloadCarriesScmCredentialForGitProject(): void
    {
        $job = $this->makeJob(1, []);
        $service = $this->makeService(scm: [
            'scm_type' => 'git',
            'scm_url' => 'git@github.com:example/repo.git',
            'scm_branch' => 'main',
            'scm_credential' => [
                'credential_type' => 'ssh_key',
                'username' => 'git',
                'env_var_name' => null,
                'secrets' => ['private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\n…"],
            ],
        ]);

        $payload = $service->buildExecutionPayload($job);

        $this->assertIsArray($payload['scm_credential']);
        $this->assertSame('ssh_key', $payload['scm_credential']['credential_type']);
        $this->assertArrayHasKey('private_key', $payload['scm_credential']['secrets']);
    }

    /**
     * @return array<string, array{0: 'ansilume'|'repository'}>
     */
    public static function vaultSourceProvider(): array
    {
        return [
            'Ansilume only' => [Project::VAULT_SOURCE_ANSILUME],
            'Ansilume and repository' => [Project::VAULT_SOURCE_REPOSITORY],
        ];
    }

    /**
     * The runner learns the project's vault password source from the
     * payload; a runner that does not know the field ignores it.
     *
     * @param 'ansilume'|'repository' $source
     */
    #[DataProvider('vaultSourceProvider')]
    public function testPayloadCarriesTheProjectsVaultPasswordSource(string $source): void
    {
        $payload = $this->makeService(vaultSource: $source)->buildExecutionPayload($this->makeJob(1, ['project_id' => 4]));

        $this->assertSame($source, $payload['vault_password_source']);
    }

    /**
     * Old runners execute `command` verbatim, so the vault mode must never
     * change it: the runner adds its own prefix when it honours the mode.
     */
    public function testTheVaultPasswordSourceLeavesTheServerCommandAlone(): void
    {
        $job = $this->makeJob(1, ['playbook' => 'site.yml']);

        $ansilume = $this->makeService(vaultSource: Project::VAULT_SOURCE_ANSILUME)->buildExecutionPayload($job);
        $repository = $this->makeService(vaultSource: Project::VAULT_SOURCE_REPOSITORY)->buildExecutionPayload($job);

        $this->assertSame($repository['command'], $ansilume['command']);
        $this->assertSame('ansible-playbook', $ansilume['command'][0]);
    }

    /**
     * The clock of the claim budget (CLAIM_BUDGET_SECONDS) counts seconds:
     * counted in milliseconds or nanoseconds, every claim request would stop
     * after its first failure.
     */
    public function testTheClockOfTheClaimBudgetCountsSeconds(): void
    {
        $service = new class extends JobClaimService {
            public function seconds(): float
            {
                return $this->now();
            }
        };

        $before = $service->seconds();
        usleep(50000);
        $elapsed = $service->seconds() - $before;

        $this->assertGreaterThanOrEqual(0.05, $elapsed, '50 ms passed');
        $this->assertLessThan(5.0, $elapsed, 'counted in seconds');
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /**
     * A service that records which steps of the claim ran, in order, and
     * refuses the job at $refusingStep (checkClaimable, resolveInventory or
     * resolveProjectPath; null: never).
     *
     * @return JobClaimService&object{calls: list<string>, commandStored: bool}
     */
    private function spyService(?string $refusingStep): JobClaimService
    {
        return new class ($refusingStep) extends JobClaimService {
            /** @var list<string> */
            public array $calls = [];
            public bool $commandStored = false;

            public function __construct(private readonly ?string $refusingStep)
            {
            }

            protected function checkClaimable(\app\models\Job $job, array $raw): void
            {
                $this->record('checkClaimable');
            }

            protected function resolveInventory(array $payload): array
            {
                $this->record('resolveInventory');

                return ['type' => 'static', 'content' => "web1\n", 'path' => null];
            }

            protected function resolveTemplateCredentials(array $raw): array
            {
                $this->record('resolveTemplateCredentials');

                return ['credential' => null, 'credentials' => []];
            }

            protected function resolveProjectPath(array $payload): string
            {
                $this->record('resolveProjectPath');

                return '/var/projects/1';
            }

            protected function resolveProjectScm(array $payload): array
            {
                $this->record('resolveProjectScm');

                return ['scm_type' => 'manual', 'scm_url' => null, 'scm_branch' => null, 'scm_credential' => null];
            }

            protected function resolveVaultPasswordSource(array $payload): string
            {
                return Project::VAULT_SOURCE_ANSILUME;
            }

            protected function storeExecutionCommand(\app\models\Job $job, array $command): void
            {
                $this->commandStored = true;
            }

            private function record(string $step): void
            {
                $this->calls[] = $step;
                if ($step === $this->refusingStep) {
                    throw match ($step) {
                        'checkClaimable' => JobClaimRefusedException::notApproved(4, ApprovalRequest::REQUIRED_BY_JOB_TEMPLATE, 2, null, null),
                        'resolveInventory' => JobClaimRefusedException::inventoryMissing(3),
                        default => JobClaimRefusedException::projectDirectoryRefused(new Project(['id' => 1, 'name' => 'manual']), ProjectCheckout::OTHER_CHECKOUT),
                    };
                }
            }
        };
    }

    /**
     * A job whose launch record is $rawPayload. Its own limit, the one given
     * at launch, is $limit; null by default, as for a job launched without
     * one, whose launch record holds its job template's limit.
     */
    private function makeJob(int $id, array $rawPayload, ?int $jobTemplateId = self::JOB_TEMPLATE_ID, ?string $limit = null): \app\models\Job
    {
        $job = $this->getStubBuilder(\app\models\Job::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['attributes', 'save'])
            ->getStub();
        $job->method('attributes')->willReturn(['id', 'runner_payload', 'status', 'job_template_id', 'limit']);
        $job->method('save')->willReturn(true);
        $ref = new \ReflectionProperty(BaseActiveRecord::class, '_attributes');
        $ref->setValue($job, [
            'id'             => $id,
            'runner_payload' => empty($rawPayload) ? null : json_encode($rawPayload),
            'status'         => 'running',
            'job_template_id' => $jobTemplateId,
            'limit' => $limit,
        ]);
        return $job;
    }
}
