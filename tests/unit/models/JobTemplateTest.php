<?php

declare(strict_types=1);

namespace app\tests\unit\models;

use app\components\AnsiblePathRules;
use app\models\JobTemplate;
use PHPUnit\Framework\TestCase;
use yii\db\BaseActiveRecord;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for JobTemplate pure-logic helpers — no DB required.
 */
class JobTemplateTest extends TestCase
{
    // ── getSurveyFields / hasSurvey ───────────────────────────────────────────

    public function testGetSurveyFieldsReturnsEmptyWhenNull(): void
    {
        $tpl = $this->makeTemplate(['survey_fields' => null]);
        $this->assertSame([], $tpl->getSurveyFields());
    }

    public function testGetSurveyFieldsReturnsEmptyWhenEmpty(): void
    {
        $tpl = $this->makeTemplate(['survey_fields' => '']);
        $this->assertSame([], $tpl->getSurveyFields());
    }

    public function testGetSurveyFieldsReturnsSurveyFieldObjects(): void
    {
        $json = json_encode([[
            'name'     => 'env',
            'label'    => 'Environment',
            'type'     => 'text',
            'required' => true,
            'default'  => 'prod',
            'options'  => [],
        ]]);
        $tpl    = $this->makeTemplate(['survey_fields' => $json]);
        $fields = $tpl->getSurveyFields();
        $this->assertCount(1, $fields);
        $this->assertSame('env', $fields[0]->name);
    }

    public function testHasSurveyFalseWhenNoFields(): void
    {
        $tpl = $this->makeTemplate(['survey_fields' => null]);
        $this->assertFalse($tpl->hasSurvey());
    }

    public function testHasSurveyTrueWhenFieldsPresent(): void
    {
        $json = json_encode([[
            'name'     => 'env',
            'label'    => 'Env',
            'type'     => 'text',
            'required' => false,
            'default'  => '',
            'options'  => [],
        ]]);
        $tpl = $this->makeTemplate(['survey_fields' => $json]);
        $this->assertTrue($tpl->hasSurvey());
    }

    // ── validateJson ──────────────────────────────────────────────────────────

    public function testValidateJsonPassesForValidJson(): void
    {
        $tpl = $this->makeTemplate(['extra_vars' => '{"key":"value"}']);
        $tpl->validate(['extra_vars']);
        $this->assertFalse($tpl->hasErrors('extra_vars'));
    }

    public function testValidateJsonFailsForInvalidJson(): void
    {
        $tpl = $this->makeTemplate(['extra_vars' => '{broken']);
        $tpl->validate(['extra_vars']);
        $this->assertTrue($tpl->hasErrors('extra_vars'));
    }

    public function testValidateJsonPassesForEmptyValue(): void
    {
        $tpl = $this->makeTemplate(['extra_vars' => '']);
        $tpl->validate(['extra_vars']);
        $this->assertFalse($tpl->hasErrors('extra_vars'));
    }

    // ── playbook and limit (AnsiblePathRules) ─────────────────────────────────

    /**
     * Regression: the playbook was checked for its length only, and the
     * claim joined "../2/site.yml" onto the job's directory: the job ran the
     * playbook of another project's checkout with its own inventory and
     * credentials.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedPlaybookProvider(): array
    {
        return [
            'another project' => ['../other/site.yml', AnsiblePathRules::PARENT_SEGMENT],
            'a file of the runner' => ['../../../../var/www/.env', AnsiblePathRules::PARENT_SEGMENT],
            'a parent segment inside' => ['playbooks/../../x.yml', AnsiblePathRules::PARENT_SEGMENT],
            'a line feed' => ["site.yml\n", AnsiblePathRules::CONTROL_CHARACTER],
        ];
    }

    #[DataProvider('refusedPlaybookProvider')]
    public function testRegressionAPlaybookOutsideTheProjectIsRefused(string $playbook, string $why): void
    {
        $tpl = $this->makeTemplate(['playbook' => $playbook]);

        $this->assertFalse($tpl->validate(['playbook']));
        $this->assertSame([$why], $tpl->getErrors('playbook'));
    }

    public function testAPlaybookFromTheProjectRootIsTaken(): void
    {
        foreach (['site.yml', '/site.yml', 'playbooks/a..b.yml'] as $playbook) {
            $tpl = $this->makeTemplate(['playbook' => $playbook]);
            $this->assertTrue($tpl->validate(['playbook']), $playbook);
        }
    }

    /**
     * Regression: a limit "@/var/www/.env" was saved, and Ansible read the
     * file as host patterns and printed its lines into the job log.
     */
    public function testRegressionALimitThatNamesAFileIsRefused(): void
    {
        $tpl = $this->makeTemplate(['limit' => '@/etc/passwd']);

        $this->assertFalse($tpl->validate(['limit']));
        $this->assertSame([AnsiblePathRules::LIMIT_FILE], $tpl->getErrors('limit'));
    }

    public function testALimitOfHostPatternsIsTaken(): void
    {
        foreach (['web', 'web:!db', '~web[0-9]', 'all'] as $limit) {
            $tpl = $this->makeTemplate(['limit' => $limit]);
            $this->assertTrue($tpl->validate(['limit']), $limit);
        }
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function makeTemplate(array $attrs = []): JobTemplate
    {
        $tpl = $this->getStubBuilder(JobTemplate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['attributes', 'save'])
            ->getStub();
        $tpl->method('attributes')->willReturn([
            'id', 'name', 'description', 'project_id', 'inventory_id', 'credential_id',
            'playbook', 'extra_vars', 'verbosity', 'forks', 'become', 'become_method',
            'become_user', 'limit', 'tags', 'skip_tags', 'runner_group_id',
            'survey_fields', 'trigger_token',
            'created_by', 'created_at', 'updated_at',
        ]);
        $tpl->method('save')->willReturn(true);
        $ref = new \ReflectionProperty(BaseActiveRecord::class, '_attributes');
        $ref->setValue($tpl, array_merge([
            'id' => 1,
            'name' => 'Test Template',
            'description' => null,
            'project_id' => 1,
            'inventory_id' => 1,
            'credential_id' => null,
            'playbook' => 'site.yml',
            'extra_vars' => null,
            'verbosity' => 0,
            'forks' => 5,
            'become' => false,
            'become_method' => 'sudo',
            'become_user' => 'root',
            'limit' => null,
            'tags' => null,
            'skip_tags' => null,
            'runner_group_id' => null,
            'survey_fields' => null,
            'trigger_token' => null,
            'created_by' => 1,
            'created_at' => null,
            'updated_at' => null,
        ], $attrs));
        return $tpl;
    }
}
