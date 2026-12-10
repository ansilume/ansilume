<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\components\AnsiblePathRules;
use app\components\SurveyDefinition;
use app\models\Credential;
use app\models\Inventory;
use app\models\Job;
use app\models\Project;
use app\services\JobClaimRefusedException;
use app\services\ProjectService;
use app\tests\integration\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The values a user chooses that Ansible reads as paths or files stay inside
 * the project at the claim (JobClaimService::buildExecutionPayload(),
 * AnsiblePathRules): the playbook the job was launched with, its limit, and
 * the source path of a file or dynamic inventory. A job whose value the
 * rules refuse fails before execution, before any credential is decrypted;
 * an inventory's source path reaches the runner joined onto the job's
 * directory, like the playbook.
 *
 * regression: the claim joined a playbook "../2/site.yml" onto the job's
 * directory, so the job ran the playbook of project 2's checkout with its
 * own inventory and credentials; it handed a source path "/var/www/.env",
 * "~/x" or "$HOME/x" and a limit "@/var/www/.env" to Ansible as stored,
 * which read a file of the runner and printed its lines into the job log.
 * Values stored before the save refused them, and limits of old jobs, reach
 * the claim as they are: the jobs of this test are written so.
 *
 * regression (review of 2.16.1): the claim joined a source path
 * "~/inventories/prod.yml" (the runner's home directory up to 2.16.0) or a
 * list of hosts "web1,web2," onto the job's directory, so the job succeeded
 * with "no hosts matched", or ran on every host but the first; a job whose
 * project was gone, or whose manual project had no directory, ran in
 * /tmp/ansilume/projects, which a local user of a runner host without
 * Docker can create and fill; and the refusal of a limit that the job
 * template gave told the operator to launch it again with another limit,
 * which a schedule or a workflow job step cannot.
 */
class JobClaimAnsiblePathTest extends DbTestCase
{
    use JobClaimFixtures;

    /** The directory of the template's manual project. */
    private const DIRECTORY = '/opt/playbooks/web';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpClaimFixtures();
    }

    protected function tearDown(): void
    {
        $this->restoreClaimServices();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedPlaybookProvider(): array
    {
        return [
            'another project\'s checkout' => ['../other/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'up from a directory' => ['playbooks/../../2/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'a file of the runner' => ['/../../../../var/www/.env', AnsiblePathRules::PARENT_SEGMENT],
            'a control character' => ["site.yml\nx", AnsiblePathRules::CONTROL_CHARACTER],
        ];
    }

    /**
     * regression: a playbook with a ".." segment ran a playbook outside the
     * project, or made ansible-playbook print a line of a file of the runner.
     */
    #[DataProvider('refusedPlaybookProvider')]
    public function testRegressionAPlaybookThatLeadsOutOfTheProjectIsRefusedBeforeAnyCredential(string $playbook, string $why): void
    {
        $this->manualProject(self::DIRECTORY);
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-playbook-token-4711']);
        $resolver = $this->spyCredentialResolver();
        $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['playbook' => $playbook, 'credential_id' => (int)$credential->id]);

        $this->assertNull($this->claimNext(), 'the runner gets no job');

        $this->assertSame([], $resolver->resolved, 'no credential was resolved, so none was decrypted');
        $this->assertRefused(
            $job,
            sprintf(JobClaimRefusedException::PLAYBOOK_REFUSED, SurveyDefinition::quote($playbook), $why),
            ['claim_refusal' => JobClaimRefusedException::REASON_PLAYBOOK_REFUSED, 'job_template_id' => (int)$this->template->id]
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedLimitProvider(): array
    {
        return [
            'a file' => ['@/etc/passwd'],
            'the runner\'s settings' => ['@/var/www/.env'],
            'after another pattern' => ['web,@/var/www/.env'],
            'after a colon' => ['web:@x'],
        ];
    }

    /**
     * regression: a limit with a pattern that starts with "@" made Ansible
     * read a file of the runner as host patterns and print each line of it
     * into the job log. An old job's limit, given at launch (the job
     * record's limit), reaches the claim as it is: it says to launch again
     * with another limit.
     */
    #[DataProvider('refusedLimitProvider')]
    public function testRegressionALimitThatReadsAFileIsRefusedBeforeAnyCredential(string $limit): void
    {
        $this->manualProject(self::DIRECTORY);
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-limit-token-4711']);
        $resolver = $this->spyCredentialResolver();
        $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['limit' => $limit, 'credential_id' => (int)$credential->id]);
        $job->limit = $limit;
        $job->save(false);

        $this->assertNull($this->claimNext(), 'the runner gets no job');

        $this->assertSame([], $resolver->resolved, 'no credential was resolved, so none was decrypted');
        $this->assertRefused(
            $job,
            sprintf(JobClaimRefusedException::LIMIT_REFUSED, SurveyDefinition::quote($limit), AnsiblePathRules::LIMIT_FILE),
            ['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED]
        );
    }

    /**
     * regression (review of 2.16.1): a job launched without a limit (a
     * schedule, a workflow job step, a launch that left it empty: the job
     * record's limit is null or '') gets its job template's limit in its
     * launch record. Its refusal said "Launch the job template again with
     * another limit", which a schedule cannot do, so every run failed the
     * same way. It names the job template's limit and says to change it,
     * and job.finished records the job template.
     */
    public function testRegressionALimitOfTheJobTemplateIsRefusedWithAFixThatWorks(): void
    {
        $this->manualProject(self::DIRECTORY);
        $this->template->limit = '@/etc/passwd';
        $this->template->save(false);
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-template-limit-token-4711']);
        $resolver = $this->spyCredentialResolver();

        foreach (['NULL' => null, 'empty' => ''] as $case => $recorded) {
            $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['limit' => '@/etc/passwd', 'credential_id' => (int)$credential->id]);
            $job->limit = $recorded;
            $job->save(false);

            $this->assertNull($this->claimNext(), "the runner gets no job: {$case}");

            $this->assertSame([], $resolver->resolved, "no credential was resolved, so none was decrypted: {$case}");
            $this->assertRefused(
                $job,
                sprintf(JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED, SurveyDefinition::quote('@/etc/passwd'), AnsiblePathRules::LIMIT_FILE),
                ['claim_refusal' => JobClaimRefusedException::REASON_LIMIT_REFUSED, 'job_template_id' => (int)$this->template->id]
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function refusedSourcePathProvider(): array
    {
        return [
            'a file inventory with an absolute path' => [Inventory::TYPE_FILE, '/etc/hosts', AnsiblePathRules::ABSOLUTE],
            'a file inventory with a ".." segment' => [Inventory::TYPE_FILE, 'inv/../../x', AnsiblePathRules::PARENT_SEGMENT],
            'a file inventory with a variable' => [Inventory::TYPE_FILE, '$HOME/x', AnsiblePathRules::VARIABLE],
            'a file inventory with a braced variable' => [Inventory::TYPE_FILE, 'inv/${RUNNER_TOKEN}', AnsiblePathRules::VARIABLE],
            'a dynamic inventory with an absolute path' => [Inventory::TYPE_DYNAMIC, '/var/www/.env', AnsiblePathRules::ABSOLUTE],
            'a dynamic inventory with a control character' => [Inventory::TYPE_DYNAMIC, "inv\thosts", AnsiblePathRules::CONTROL_CHARACTER],
            'a file inventory in the runner\'s home directory' => [Inventory::TYPE_FILE, '~/inventories/prod.yml', AnsiblePathRules::HOME],
            'a dynamic inventory with a leading "~"' => [Inventory::TYPE_DYNAMIC, '~inv/hosts', AnsiblePathRules::HOME],
            'a file inventory that lists hosts' => [Inventory::TYPE_FILE, 'web1,web2,', AnsiblePathRules::HOST_LIST],
            'a dynamic inventory that lists one host' => [Inventory::TYPE_DYNAMIC, 'web1,', AnsiblePathRules::HOST_LIST],
        ];
    }

    /**
     * regression: the claim handed a file or dynamic inventory's source path
     * to the runner as stored, and Ansible read "/etc/hosts" from the
     * runner's filesystem and expanded "$HOME"; the save refused only "..",
     * since 2026-04-12, and the claim nothing. regression (review of
     * 2.16.1): a leading "~" and a list of hosts were joined onto the job's
     * directory, and the job succeeded without reaching its hosts.
     */
    #[DataProvider('refusedSourcePathProvider')]
    public function testRegressionAnInventorySourcePathThatLeadsOutIsRefusedBeforeAnyCredential(string $type, string $sourcePath, string $why): void
    {
        $this->manualProject(self::DIRECTORY);
        $this->storeInventory($type, $sourcePath, 'web "eu"');
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-source-token-4711']);
        $resolver = $this->spyCredentialResolver();
        $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['credential_id' => (int)$credential->id]);

        $this->assertNull($this->claimNext(), 'the runner gets no job');

        $this->assertSame([], $resolver->resolved, 'no credential was resolved, so none was decrypted');
        $this->assertRefused(
            $job,
            sprintf(JobClaimRefusedException::INVENTORY_SOURCE_REFUSED, (int)$this->inventory->id, SurveyDefinition::quote('web "eu"'), $why),
            ['claim_refusal' => JobClaimRefusedException::REASON_INVENTORY_SOURCE_REFUSED, 'inventory_id' => (int)$this->inventory->id]
        );
    }

    /**
     * The inventory comes before the playbook and the limit, as the claim
     * checks it before the project's directory: a job with a refused source
     * path, playbook and limit names its inventory; with a refused playbook
     * and limit, its playbook.
     */
    public function testTheInventoryIsRefusedFirstThenThePlaybookThenTheLimit(): void
    {
        $this->manualProject(self::DIRECTORY);
        $this->storeInventory(Inventory::TYPE_FILE, '/etc/hosts', 'hosts');
        $all = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['playbook' => '../x.yml', 'limit' => '@x']);
        $this->assertNull($this->claimNext());
        $this->assertSame(
            [sprintf(JobClaimRefusedException::INVENTORY_SOURCE_REFUSED, (int)$this->inventory->id, '"hosts"', AnsiblePathRules::ABSOLUTE)],
            $this->logLinesOf($all)
        );

        $this->storeInventory(Inventory::TYPE_FILE, 'inventories/prod.yml', 'hosts');
        $both = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['playbook' => '../x.yml', 'limit' => '@x']);
        $this->assertNull($this->claimNext());
        $this->assertSame(
            [sprintf(JobClaimRefusedException::PLAYBOOK_REFUSED, '"../x.yml"', AnsiblePathRules::PARENT_SEGMENT)],
            $this->logLinesOf($both)
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedSourcePathProvider(): array
    {
        return [
            'a file inventory' => [Inventory::TYPE_FILE, 'inventories/prod.yml'],
            'a dynamic inventory' => [Inventory::TYPE_DYNAMIC, 'inventories/aws_ec2.yml'],
            'a "~" inside a name' => [Inventory::TYPE_FILE, 'inv~/hosts'],
            'a ".." inside a name' => [Inventory::TYPE_DYNAMIC, 'inv..prod/hosts.yml'],
        ];
    }

    /**
     * regression: the runner got the source path as stored and read it
     * relative to its working directory. A file or dynamic inventory's
     * source path reaches the runner joined onto the job's directory, like
     * the playbook: in inventory_path, in the command's -i and in the
     * execution_command stored on the job.
     */
    #[DataProvider('acceptedSourcePathProvider')]
    public function testRegressionAnInventorySourcePathIsJoinedOntoTheJobsDirectory(string $type, string $sourcePath): void
    {
        $this->manualProject(self::DIRECTORY . '/');
        $this->storeInventory($type, $sourcePath, 'hosts');
        $job = $this->launchedJob($this->template);

        $payload = $this->claimNext();

        $joined = self::DIRECTORY . '/' . $sourcePath;
        $this->assertIsArray($payload);
        $this->assertSame((int)$job->id, $payload['job_id']);
        $this->assertSame('file', $payload['inventory_type']);
        $this->assertSame($joined, $payload['inventory_path']);
        $this->assertSame($joined, $this->inventoryArgumentOf($payload['command']));
        $this->assertStringContainsString(' -i ' . $joined . ' ', (string)$this->reloadJob($job)->execution_command);
    }

    /**
     * A dynamic inventory without a source path (its repository names its
     * inventory) is neither checked nor joined: the command gets no -i, so
     * no directory becomes its source.
     */
    public function testADynamicInventoryWithoutASourcePathGetsNoInventoryArgument(): void
    {
        $this->manualProject(self::DIRECTORY);
        foreach (['NULL' => null, 'empty' => ''] as $case => $sourcePath) {
            $this->inventory->inventory_type = Inventory::TYPE_DYNAMIC;
            $this->inventory->content = null;
            $this->inventory->source_path = $sourcePath;
            $this->inventory->save(false);
            $this->launchedJob($this->template);

            $payload = $this->claimNext();

            $this->assertIsArray($payload, $case);
            $this->assertSame($sourcePath, $payload['inventory_path'], $case);
            $this->assertNull($this->inventoryArgumentOf($payload['command']), $case);
        }
    }

    /**
     * regression (review of 2.16.1): a job whose project was gone, or whose
     * launch record named none, ran in /tmp/ansilume/projects, which nothing
     * on the runner creates: on a runner host without Docker another local
     * user could create it and put an ansible.cfg, a playbook or an
     * inventory file there, which the job then ran with its credentials.
     * Such a job has no directory to run in, so it is refused before any
     * credential is decrypted; job.finished records the project's ID as
     * recorded, 0 when there is none.
     */
    public function testRegressionAJobWhoseProjectIsGoneIsRefusedBeforeAnyCredential(): void
    {
        $this->storeInventory(Inventory::TYPE_FILE, 'inventories/prod.yml', 'hosts');
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-gone-project-token-4711']);
        $resolver = $this->spyCredentialResolver();
        $gone = (int)Project::find()->max('id') + 1000;
        $cases = ['gone' => [$gone, $gone], 'none recorded' => [null, 0], 'not an ID' => ['abc', 0], 'zero' => [0, 0]];

        foreach ($cases as $case => [$recorded, $projectId]) {
            $payload = [
                'template_id' => (int)$this->template->id,
                'inventory_id' => (int)$this->inventory->id,
                Job::PAYLOAD_INVENTORY_NAME => (string)$this->inventory->name,
                'playbook' => 'site.yml',
                'credential_id' => (int)$credential->id,
            ] + ($recorded === null ? [] : ['project_id' => $recorded]);
            $job = $this->jobWithPayload($this->template, Job::STATUS_QUEUED, $payload);

            $this->assertNull($this->claimNext(), "the runner gets no job: {$case}");

            $this->assertSame([], $resolver->resolved, "no credential was resolved, so none was decrypted: {$case}");
            $this->assertRefused(
                $job,
                sprintf(JobClaimRefusedException::PROJECT_MISSING, $projectId),
                ['claim_refusal' => JobClaimRefusedException::REASON_PROJECT_MISSING, 'project_id' => $projectId]
            );
        }
    }

    /**
     * regression (review of 2.16.1): a manual project whose directory was
     * stored empty ('', as the project form posts none), as none (null, as
     * the API stores it) or as blanks ran its jobs in
     * /tmp/ansilume/projects, where another local user of a runner host
     * without Docker could put a playbook and an ansible.cfg (up to 2.16.0
     * '' made the playbook a path from the runner's filesystem root). Such
     * a job is refused before any credential is decrypted.
     */
    public function testRegressionAJobOfAManualProjectWithoutADirectoryIsRefusedBeforeAnyCredential(): void
    {
        $this->storeInventory(Inventory::TYPE_FILE, 'etc/hosts', 'hosts');
        $credential = $this->storedCredential(Credential::TYPE_TOKEN, ['token' => 'claim-no-directory-token-4711']);
        $resolver = $this->spyCredentialResolver();
        $project = Project::findOne($this->template->project_id);
        $this->assertInstanceOf(Project::class, $project);
        $project->name = 'web "eu"';

        foreach (['NULL' => null, 'empty' => '', 'blanks' => '  '] as $case => $directory) {
            $project->scm_type = Project::SCM_TYPE_MANUAL;
            $project->local_path = $directory;
            $project->save(false);
            $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['playbook' => 'var/www/.env', 'credential_id' => (int)$credential->id]);

            $this->assertNull($this->claimNext(), "the runner gets no job: {$case}");

            $this->assertSame([], $resolver->resolved, "no credential was resolved, so none was decrypted: {$case}");
            $this->assertRefused(
                $job,
                sprintf(JobClaimRefusedException::PROJECT_DIRECTORY_MISSING, (int)$project->id, SurveyDefinition::quote('web "eu"')),
                ['claim_refusal' => JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING, 'project_id' => (int)$project->id]
            );
        }
    }

    /**
     * A git project's job reads the source path from its own checkout.
     */
    public function testAGitProjectsInventoryIsReadFromItsCheckout(): void
    {
        $project = Project::findOne($this->template->project_id);
        $this->assertInstanceOf(Project::class, $project);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/org/playbooks.git';
        $project->save(false);
        $this->storeInventory(Inventory::TYPE_FILE, 'inventories/prod.yml', 'hosts');
        $this->launchedJob($this->template);

        $payload = $this->claimNext();

        /** @var ProjectService $projects */
        $projects = \Yii::$app->get('projectService');
        $this->assertIsArray($payload);
        $this->assertSame($projects->localPath($project) . '/inventories/prod.yml', $payload['inventory_path']);
        $this->assertSame($projects->localPath($project) . '/inventories/prod.yml', $this->inventoryArgumentOf($payload['command']));
    }

    /**
     * A playbook with a leading "/" still runs from the project root, and a
     * limit without "@" reaches --limit as launched.
     */
    public function testAPlaybookWithALeadingSlashStillRunsFromTheProjectRoot(): void
    {
        $this->manualProject(self::DIRECTORY);
        $job = $this->launchedJob($this->template, Job::STATUS_QUEUED, null, ['playbook' => '/playbooks/site.yml', 'limit' => 'web:!db']);

        $payload = $this->claimNext();

        $this->assertIsArray($payload);
        $this->assertSame((int)$job->id, $payload['job_id']);
        $this->assertSame(self::DIRECTORY . '/playbooks/site.yml', $payload['playbook_path']);
        $this->assertSame('web:!db', $payload['limit']);
        $command = $payload['command'];
        $this->assertIsArray($command);
        $flag = array_search('--limit', $command, true);
        $this->assertNotFalse($flag);
        $this->assertSame('web:!db', $command[$flag + 1]);
        $this->assertSame(Job::STATUS_RUNNING, $this->reloadJob($job)->status);
    }

    /**
     * $job failed before execution with exactly $line as its job log, no
     * stored command, and job.finished records $refusal after its exit code,
     * status and reason.
     *
     * @param array<string, int|string> $refusal
     */
    private function assertRefused(Job $job, string $line, array $refusal): void
    {
        $job = $this->reloadJob($job);
        $this->assertSame(Job::STATUS_FAILED, $job->status);
        $this->assertNull($job->execution_command);
        $this->assertSame([$line], $this->logLinesOf($job));
        $this->assertSame(
            ['exit_code' => -1, 'status' => Job::STATUS_FAILED, 'reason' => 'pre_execution_failure'] + $refusal,
            $this->auditContextOf($job)
        );
    }

    /**
     * The template's project becomes a manual project in $directory.
     */
    private function manualProject(string $directory): void
    {
        $project = Project::findOne($this->template->project_id);
        $this->assertInstanceOf(Project::class, $project);
        $project->scm_type = Project::SCM_TYPE_MANUAL;
        $project->local_path = $directory;
        $project->save(false);
    }

    /**
     * The fixtures' inventory becomes a $type inventory with $sourcePath,
     * stored as a save before the rule stored it (save(false)).
     */
    private function storeInventory(string $type, string $sourcePath, string $name): void
    {
        $this->inventory->inventory_type = $type;
        $this->inventory->content = null;
        $this->inventory->source_path = $sourcePath;
        $this->inventory->name = $name;
        $this->inventory->save(false);
    }

    /**
     * The argument of the command's -i; null when it has none.
     */
    private function inventoryArgumentOf(mixed $command): ?string
    {
        $this->assertIsArray($command);
        $flag = array_search('-i', $command, true);

        return $flag === false ? null : (string)$command[$flag + 1];
    }
}
