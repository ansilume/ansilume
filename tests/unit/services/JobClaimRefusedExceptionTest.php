<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\components\AnsiblePathRules;
use app\components\ProjectCheckout;
use app\components\SurveyDefinition;
use app\models\ApprovalRequest;
use app\models\Inventory;
use app\models\Project;
use app\services\JobClaimRefusedException;
use PHPUnit\Framework\TestCase;

/**
 * The claim's refusals (JobClaimRefusedException): each factory's job log
 * line as frozen in the contract, its reason, and the context job.finished
 * records. Every text says that the job did not run and that no credential
 * was decrypted or sent to the runner: the claim's job.started entry exists
 * by then.
 */
class JobClaimRefusedExceptionTest extends TestCase
{
    private const NOT_RUN = ' The job did not run: no credentials were decrypted or sent to the runner.';

    public function testItIsAFinalRuntimeExceptionWithoutAPreviousOne(): void
    {
        $class = new \ReflectionClass(JobClaimRefusedException::class);
        $this->assertTrue($class->isFinal());
        $this->assertTrue($class->isSubclassOf(\RuntimeException::class));
        $this->assertTrue($class->getConstructor()?->isPrivate(), 'only the factories create it');

        $refusal = JobClaimRefusedException::inventoryNotRecorded();
        $this->assertNull($refusal->getPrevious());
        $this->assertSame(0, $refusal->getCode());
    }

    public function testAJobThatItsTemplatesRuleGatesWasNeverApproved(): void
    {
        $refusal = JobClaimRefusedException::notApproved(7, ApprovalRequest::REQUIRED_BY_JOB_TEMPLATE, 12, null, null);

        $this->assertSame(JobClaimRefusedException::REASON_NOT_APPROVED, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: its job template #12 requires an approval (approval rule #7), and this job '
            . 'was never approved. Launch it again (Re-launch on the job page): the new job waits for approval.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(
            ['claim_refusal' => 'not_approved', 'approval_rule_id' => 7, 'required_by' => 'job_template', 'job_template_id' => 12],
            $refusal->auditContext()
        );
    }

    /**
     * The inventory's ID is recorded only when the inventory's rule requires
     * the approval; the template's own rule comes first.
     */
    public function testAJobThatItsTemplatesRuleGatesNamesNoInventory(): void
    {
        $refusal = JobClaimRefusedException::notApproved(7, ApprovalRequest::REQUIRED_BY_JOB_TEMPLATE, 12, 4, ['id' => 31, 'status' => 'canceled']);

        $this->assertStringStartsWith('Job aborted before execution: its job template #12 requires', $refusal->getMessage());
        $this->assertSame(
            [
                'claim_refusal' => 'not_approved',
                'approval_rule_id' => 7,
                'required_by' => 'job_template',
                'job_template_id' => 12,
                'approval_request_id' => 31,
                'approval_request_status' => 'canceled',
            ],
            $refusal->auditContext()
        );
    }

    public function testAJobThatAnInventorysRuleGatesWasNeverApproved(): void
    {
        $refusal = JobClaimRefusedException::notApproved(7, ApprovalRequest::REQUIRED_BY_INVENTORY, 12, 4, ['id' => 31, 'status' => 'pending']);

        $this->assertSame(
            'Job aborted before execution: inventory #4 requires an approval (approval rule #7), and this job was '
            . 'never approved. Launch it again (Re-launch on the job page): the new job waits for approval.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(
            [
                'claim_refusal' => 'not_approved',
                'approval_rule_id' => 7,
                'required_by' => 'inventory',
                'job_template_id' => 12,
                'inventory_id' => 4,
                'approval_request_id' => 31,
                'approval_request_status' => 'pending',
            ],
            $refusal->auditContext()
        );
    }

    public function testAJobWithoutATemplateRecordsNoTemplate(): void
    {
        $refusal = JobClaimRefusedException::notApproved(7, ApprovalRequest::REQUIRED_BY_INVENTORY, null, 4, null);

        $this->assertSame(
            ['claim_refusal' => 'not_approved', 'approval_rule_id' => 7, 'required_by' => 'inventory', 'inventory_id' => 4],
            $refusal->auditContext()
        );
    }

    public function testTheInventoryTheJobWasLaunchedWithIsGone(): void
    {
        $refusal = JobClaimRefusedException::inventoryMissing(9);

        $this->assertSame(JobClaimRefusedException::REASON_INVENTORY_MISSING, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: inventory #9, which the job was launched with, no longer exists, so its '
            . 'hosts are unknown. Launch the job template again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'inventory_missing', 'inventory_id' => 9], $refusal->auditContext());
    }

    public function testTheLaunchRecordNamesNoInventory(): void
    {
        $refusal = JobClaimRefusedException::inventoryNotRecorded();

        $this->assertSame(JobClaimRefusedException::REASON_INVENTORY_NOT_RECORDED, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: its launch record names no inventory, so its hosts are unknown. Launch '
            . 'the job template again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'inventory_not_recorded'], $refusal->auditContext());
    }

    public function testAStaticInventoryWithoutContent(): void
    {
        $refusal = JobClaimRefusedException::inventoryEmpty($this->inventory(5, 'web-servers'));

        $this->assertSame(JobClaimRefusedException::REASON_INVENTORY_EMPTY, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: static inventory #5 "web-servers" has no content, so it names no hosts. '
            . 'Add its hosts, then launch the job template again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'inventory_empty', 'inventory_id' => 5], $refusal->auditContext());
    }

    public function testAFileInventoryWithoutASourcePath(): void
    {
        $refusal = JobClaimRefusedException::inventoryWithoutSource($this->inventory(6, 'from-repo'));

        $this->assertSame(JobClaimRefusedException::REASON_INVENTORY_NO_SOURCE, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: file inventory #6 "from-repo" names no source path, so its hosts are '
            . 'unknown. Set its source path, then launch the job template again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'inventory_no_source', 'inventory_id' => 6], $refusal->auditContext());
    }

    /**
     * A manual project whose directory lies inside the checkout of another
     * project, or holds the checkouts, is named by its ID and quoted name,
     * with the reason of ProjectCheckout.
     */
    public function testTheDirectoryOfAManualProjectIsRefused(): void
    {
        $project = new Project();
        $project->id = 8;
        $project->name = "web \"eu\"\nnext";

        $refusal = JobClaimRefusedException::projectDirectoryRefused($project, ProjectCheckout::OTHER_CHECKOUT);

        $this->assertSame(JobClaimRefusedException::REASON_PROJECT_DIRECTORY_REFUSED, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: the directory of manual project #8 "web \"eu\"\nnext" is refused: The '
            . 'directory lies inside the checkout of another project. Ask an administrator to set another directory in '
            . 'the project settings, then launch the job template again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'project_directory_refused', 'project_id' => 8], $refusal->auditContext());
        $this->assertStringContainsString(
            'is refused: ' . ProjectCheckout::HOLDS_CHECKOUTS . ' Ask',
            JobClaimRefusedException::projectDirectoryRefused($project, ProjectCheckout::HOLDS_CHECKOUTS)->getMessage()
        );
    }

    /**
     * regression (review of 2.16.1): a job whose project was gone ran in
     * /tmp/ansilume/projects. The refusal names the project's ID as the
     * launch record holds it, 0 when it holds none, and says what to do.
     */
    public function testTheProjectTheJobWasLaunchedWithIsGone(): void
    {
        $refusal = JobClaimRefusedException::projectMissing(14);

        $this->assertSame(JobClaimRefusedException::REASON_PROJECT_MISSING, $refusal->reason);
        $this->assertSame('project_missing', $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: project #14, which the job was launched with, no longer exists, so it has '
            . 'no directory to run in. Give the job template another project, then launch it again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(sprintf(JobClaimRefusedException::PROJECT_MISSING, 14), $refusal->getMessage());
        $this->assertSame(['claim_refusal' => 'project_missing', 'project_id' => 14], $refusal->auditContext());
        $this->assertSame(['claim_refusal' => 'project_missing', 'project_id' => 0], JobClaimRefusedException::projectMissing(0)->auditContext());
    }

    /**
     * regression (review of 2.16.1): a job of a manual project without a
     * directory ran in /tmp/ansilume/projects. The refusal names the
     * project by its ID and quoted name.
     */
    public function testAManualProjectWithoutADirectory(): void
    {
        $project = new Project();
        $project->id = 8;
        $project->name = "web \"eu\"\nnext";

        $refusal = JobClaimRefusedException::projectDirectoryMissing($project);

        $this->assertSame(JobClaimRefusedException::REASON_PROJECT_DIRECTORY_MISSING, $refusal->reason);
        $this->assertSame('project_directory_missing', $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: manual project #8 "web \\"eu\\"\\nnext" has no directory. Ask an '
            . 'administrator to set its directory in the project settings, then launch the job template again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(
            sprintf(JobClaimRefusedException::PROJECT_DIRECTORY_MISSING, 8, SurveyDefinition::quote("web \"eu\"\nnext")),
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'project_directory_missing', 'project_id' => 8], $refusal->auditContext());
    }

    /**
     * regression: the claim joined a playbook with a ".." segment onto the
     * job's directory, so "../2/site.yml" ran the playbook of another
     * project's checkout. The refusal names the playbook as launched, quoted,
     * and why (AnsiblePathRules); job.finished records the job's template.
     */
    public function testAPlaybookThatLeadsOutOfTheProjectIsRefused(): void
    {
        $refusal = JobClaimRefusedException::playbookRefused('../other/site.yml', AnsiblePathRules::PARENT_SEGMENT, 12);

        $this->assertSame(JobClaimRefusedException::REASON_PLAYBOOK_REFUSED, $refusal->reason);
        $this->assertSame('playbook_refused', $refusal->reason);
        $this->assertSame(
            sprintf(JobClaimRefusedException::PLAYBOOK_REFUSED, SurveyDefinition::quote('../other/site.yml'), AnsiblePathRules::PARENT_SEGMENT),
            $refusal->getMessage()
        );
        $this->assertStringStartsWith('Job aborted before execution: ', $refusal->getMessage());
        $this->assertStringContainsString('"../other/site.yml", is refused: ' . AnsiblePathRules::PARENT_SEGMENT . ' Set', $refusal->getMessage());
        $this->assertStringEndsWith(self::NOT_RUN, $refusal->getMessage());
        $this->assertSame(['claim_refusal' => 'playbook_refused', 'job_template_id' => 12], $refusal->auditContext());
    }

    /**
     * A job without a template (its template was purged) records no
     * template for a refused playbook.
     */
    public function testARefusedPlaybookOfAJobWithoutATemplateRecordsNoTemplate(): void
    {
        $refusal = JobClaimRefusedException::playbookRefused("site.yml\nx", AnsiblePathRules::CONTROL_CHARACTER, null);

        $this->assertSame(['claim_refusal' => 'playbook_refused'], $refusal->auditContext());
        $this->assertStringContainsString('"site.yml\\nx", is refused: ' . AnsiblePathRules::CONTROL_CHARACTER, $refusal->getMessage());
    }

    /**
     * regression: a limit "@/var/www/.env" made Ansible read a file of the
     * runner as host patterns and print its lines into the job log. The
     * refusal names the limit as launched, quoted, and why; job.finished
     * records nothing else.
     */
    public function testALimitThatReadsAFileIsRefused(): void
    {
        $refusal = JobClaimRefusedException::limitRefused('web,@/etc/passwd', AnsiblePathRules::LIMIT_FILE);

        $this->assertSame(JobClaimRefusedException::REASON_LIMIT_REFUSED, $refusal->reason);
        $this->assertSame('limit_refused', $refusal->reason);
        $this->assertSame(
            sprintf(JobClaimRefusedException::LIMIT_REFUSED, SurveyDefinition::quote('web,@/etc/passwd'), AnsiblePathRules::LIMIT_FILE),
            $refusal->getMessage()
        );
        $this->assertStringContainsString('"web,@/etc/passwd", is refused: ' . AnsiblePathRules::LIMIT_FILE . ' Launch', $refusal->getMessage());
        $this->assertStringEndsWith(self::NOT_RUN, $refusal->getMessage());
        $this->assertSame(['claim_refusal' => 'limit_refused'], $refusal->auditContext());
    }

    /**
     * regression (review of 2.16.1): the refusal of a limit that the job
     * template gave (a schedule or a workflow job step launches without
     * one) said to launch again with another limit, which they cannot. It
     * names the job template's limit and says to change it; job.finished
     * records the job template, the reason stays limit_refused.
     */
    public function testALimitOfTheJobTemplateThatReadsAFileIsRefused(): void
    {
        $refusal = JobClaimRefusedException::templateLimitRefused('@/etc/passwd', AnsiblePathRules::LIMIT_FILE, 12);

        $this->assertSame(JobClaimRefusedException::REASON_LIMIT_REFUSED, $refusal->reason);
        $this->assertSame(
            'Job aborted before execution: the limit of its job template, "@/etc/passwd", is refused: '
            . AnsiblePathRules::LIMIT_FILE . ' Change the Limit of the job template, then launch it again.' . self::NOT_RUN,
            $refusal->getMessage()
        );
        $this->assertSame(
            sprintf(JobClaimRefusedException::TEMPLATE_LIMIT_REFUSED, SurveyDefinition::quote('@/etc/passwd'), AnsiblePathRules::LIMIT_FILE),
            $refusal->getMessage()
        );
        $this->assertSame(['claim_refusal' => 'limit_refused', 'job_template_id' => 12], $refusal->auditContext());
        $this->assertSame(
            ['claim_refusal' => 'limit_refused'],
            JobClaimRefusedException::templateLimitRefused('@x', AnsiblePathRules::LIMIT_FILE, null)->auditContext(),
            'a job without a template records none'
        );
    }

    /**
     * regression: the claim handed a file or dynamic inventory's source path
     * to the runner as stored, so "/var/www/.env", "~/x" or "$HOME/x" read a
     * file of the runner. The refusal names the inventory by its ID and
     * quoted name, and why.
     */
    public function testAnInventorySourcePathThatLeadsOutOfTheProjectIsRefused(): void
    {
        $refusal = JobClaimRefusedException::inventorySourceRefused($this->inventory(6, 'from-repo'), AnsiblePathRules::ABSOLUTE);

        $this->assertSame(JobClaimRefusedException::REASON_INVENTORY_SOURCE_REFUSED, $refusal->reason);
        $this->assertSame('inventory_source_refused', $refusal->reason);
        $this->assertSame(
            sprintf(JobClaimRefusedException::INVENTORY_SOURCE_REFUSED, 6, SurveyDefinition::quote('from-repo'), AnsiblePathRules::ABSOLUTE),
            $refusal->getMessage()
        );
        $this->assertStringContainsString('inventory #6 "from-repo" is refused: ' . AnsiblePathRules::ABSOLUTE . ' Set', $refusal->getMessage());
        $this->assertStringEndsWith(self::NOT_RUN, $refusal->getMessage());
        $this->assertSame(['claim_refusal' => 'inventory_source_refused', 'inventory_id' => 6], $refusal->auditContext());
    }

    /**
     * The playbook, the limit and the inventory's name are quoted
     * (SurveyDefinition::quote()): a line break or a quote in them stays
     * inside one quoted line of the job log.
     */
    public function testARefusedPathOrLimitStaysOnOneQuotedLine(): void
    {
        $value = "x \"y\"\nnext\x7F";
        $quoted = SurveyDefinition::quote($value);

        $playbook = JobClaimRefusedException::playbookRefused($value, AnsiblePathRules::CONTROL_CHARACTER, 3)->getMessage();
        $limit = JobClaimRefusedException::limitRefused($value . '@', AnsiblePathRules::LIMIT_FILE)->getMessage();
        $templateLimit = JobClaimRefusedException::templateLimitRefused($value . '@', AnsiblePathRules::LIMIT_FILE, 3)->getMessage();
        $source = JobClaimRefusedException::inventorySourceRefused($this->inventory(4, $value), AnsiblePathRules::VARIABLE)->getMessage();
        $project = new Project();
        $project->id = 5;
        $project->name = $value;
        $directory = JobClaimRefusedException::projectDirectoryMissing($project)->getMessage();

        $this->assertStringContainsString('the playbook it was launched with, ' . $quoted . ', is refused', $playbook);
        $this->assertStringContainsString('the limit it was launched with, ' . SurveyDefinition::quote($value . '@') . ', is refused', $limit);
        $this->assertStringContainsString('the limit of its job template, ' . SurveyDefinition::quote($value . '@') . ', is refused', $templateLimit);
        $this->assertStringContainsString('inventory #4 ' . $quoted . ' is refused', $source);
        $this->assertStringContainsString('manual project #5 ' . $quoted . ' has no directory', $directory);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $playbook . $limit . $templateLimit . $source . $directory);
    }

    /**
     * The name is quoted (SurveyDefinition::quote()): quotes, a line break or
     * markup in it stay inside one quoted line of the job log.
     */
    public function testAnInventoryNameStaysOnOneQuotedLine(): void
    {
        $name = "prod \"eu\"\nnext <b>line</b> \u{00fc}";

        $empty = JobClaimRefusedException::inventoryEmpty($this->inventory(5, $name))->getMessage();
        $noSource = JobClaimRefusedException::inventoryWithoutSource($this->inventory(6, $name))->getMessage();

        $quoted = '"prod \"eu\"\nnext <b>line</b> ' . chr(92) . 'u00fc"';
        $this->assertSame($quoted, SurveyDefinition::quote($name));
        $this->assertStringContainsString('static inventory #5 ' . $quoted . ' has no content', $empty);
        $this->assertStringContainsString('file inventory #6 ' . $quoted . ' names no source path', $noSource);
        $this->assertStringNotContainsString("\n", $empty . $noSource);
    }

    private function inventory(int $id, string $name): Inventory
    {
        $inventory = new Inventory();
        $inventory->id = $id;
        $inventory->name = $name;

        return $inventory;
    }
}
