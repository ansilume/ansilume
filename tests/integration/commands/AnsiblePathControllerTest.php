<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\AnsiblePathController;
use app\components\AnsiblePathRules;
use app\components\SurveyDefinition;
use app\models\Inventory;
use app\models\JobTemplate;
use app\tests\integration\DbTestCase;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * ansible-path/check: the job templates and the file and dynamic
 * inventories whose playbook, limit or source path the claim refuses
 * (AnsiblePathRules).
 *
 * Up to 2.16.0 a save took a playbook "../2/site.yml", a limit
 * "@/var/www/.env" and an absolute, "~", "$NAME" or host list source path;
 * the claim now fails their jobs before they run, and the check lists them
 * so that an operator can change them before the next launch.
 */
class AnsiblePathControllerTest extends DbTestCase
{
    public function testCheckPassesWhenTheClaimTakesEveryValue(): void
    {
        $this->neutralizeStoredValues();
        $templates = $this->activeTemplateCount();
        $inventories = $this->projectBoundInventoryCount();
        $userId = (int)$this->createUser('ansible-path')->id;
        $this->template($userId, 'playbooks/site.yml', 'web:!db');
        $this->template($userId, '/site.yml', null);
        $this->template($userId, 'site.yml', '');
        $this->deletedTemplate($userId, '../other/site.yml');
        $this->inventory($userId, Inventory::TYPE_FILE, 'inventories/prod.yml');
        $this->inventory($userId, Inventory::TYPE_DYNAMIC, 'inv~/hosts.py');
        $this->inventory($userId, Inventory::TYPE_DYNAMIC, null);
        $this->inventory($userId, Inventory::TYPE_STATIC, '/etc/hosts');
        $ctrl = $this->makeController();

        $result = $ctrl->actionCheck();

        $this->assertSame(ExitCode::OK, $result);
        $this->assertSame(
            sprintf(AnsiblePathController::CHECK_PASSED, $templates + 3, $inventories + 3) . PHP_EOL,
            $ctrl->captured,
            'the soft-deleted template and the static inventory are not counted'
        );
    }

    /**
     * Each refused value on a line of its own, the job templates in ID order
     * (a template's playbook before its limit), then the inventories in ID
     * order; CHECK_FAILED counts the job templates and inventories, not
     * their lines. A soft-deleted template and a static inventory, whose
     * values no claim reads, are not listed.
     */
    public function testCheckListsTheValuesTheClaimRefusesAndFails(): void
    {
        $this->neutralizeStoredValues();
        $userId = (int)$this->createUser('ansible-path')->id;
        $parent = $this->template($userId, '../other/site.yml', null);
        $limit = $this->template($userId, 'site.yml', '@/etc/passwd');
        $this->deletedTemplate($userId, '../other/site.yml');
        $both = $this->template($userId, 'a/../b.yml', 'web,@/x');
        $this->template($userId, 'site.yml', 'web');
        $absolute = $this->inventory($userId, Inventory::TYPE_FILE, '/etc/hosts');
        $this->inventory($userId, Inventory::TYPE_STATIC, '/etc/hosts');
        $variable = $this->inventory($userId, Inventory::TYPE_DYNAMIC, '$HOME/inv.py');
        $this->inventory($userId, Inventory::TYPE_FILE, 'inventories/prod.yml');
        $ctrl = $this->makeController();

        $result = $ctrl->actionCheck();

        $this->assertSame(ExitCode::DATAERR, $result);
        $this->assertSame(
            self::templateLine($parent, 'playbook', '../other/site.yml', AnsiblePathRules::PARENT_SEGMENT)
            . self::templateLine($limit, 'limit', '@/etc/passwd', AnsiblePathRules::LIMIT_FILE)
            . self::templateLine($both, 'playbook', 'a/../b.yml', AnsiblePathRules::PARENT_SEGMENT)
            . self::templateLine($both, 'limit', 'web,@/x', AnsiblePathRules::LIMIT_FILE)
            . self::inventoryLine($absolute, '/etc/hosts', AnsiblePathRules::ABSOLUTE)
            . self::inventoryLine($variable, '$HOME/inv.py', AnsiblePathRules::VARIABLE)
            . sprintf(AnsiblePathController::CHECK_FAILED, 5) . PHP_EOL,
            $ctrl->captured
        );
    }

    /**
     * regression (review of 2.16.1): a source path that starts with "~"
     * (the home directory of the runner's user up to 2.16.0) or lists hosts
     * passed the check, while the claim joined it onto the job's directory:
     * the job succeeded without reaching a host, or ran on every host but
     * the first. The rules refuse both, so the check lists them.
     */
    public function testRegressionCheckListsASourcePathInAHomeDirectoryOrAListOfHosts(): void
    {
        $this->neutralizeStoredValues();
        $userId = (int)$this->createUser('ansible-path')->id;
        $home = $this->inventory($userId, Inventory::TYPE_FILE, '~/hosts');
        $hosts = $this->inventory($userId, Inventory::TYPE_DYNAMIC, 'web1,web2,');
        $this->inventory($userId, Inventory::TYPE_FILE, 'inv~/hosts');
        $ctrl = $this->makeController();

        $result = $ctrl->actionCheck();

        $this->assertSame(ExitCode::DATAERR, $result);
        $this->assertSame(
            self::inventoryLine($home, '~/hosts', AnsiblePathRules::HOME)
            . self::inventoryLine($hosts, 'web1,web2,', AnsiblePathRules::HOST_LIST)
            . sprintf(AnsiblePathController::CHECK_FAILED, 2) . PHP_EOL,
            $ctrl->captured
        );
    }

    /**
     * A name or a value with control characters, the C1 ones in UTF-8
     * included, is printed as SurveyDefinition::quote() escapes it, so that
     * it cannot steer the terminal.
     */
    public function testANameOrValueWithAControlCharacterIsPrintedEscaped(): void
    {
        $this->neutralizeStoredValues();
        $userId = (int)$this->createUser('ansible-path')->id;
        $template = $this->template($userId, "site.yml\e]0;owned\x07", null);
        $template->name = "deploy\e[2J\u{9B}2J";
        $template->save(false);
        $inventory = $this->inventory($userId, Inventory::TYPE_FILE, '../hosts');
        $inventory->name = "hosts\x7F\r";
        $inventory->save(false);
        $ctrl = $this->makeController();

        $result = $ctrl->actionCheck();

        $this->assertSame(ExitCode::DATAERR, $result);
        $this->assertSame(
            sprintf(
                AnsiblePathController::CHECK_TEMPLATE,
                $template->id,
                '"deploy\u001b[2J\u009b2J"',
                'playbook',
                '"site.yml\u001b]0;owned\u0007"',
                AnsiblePathRules::CONTROL_CHARACTER
            ) . PHP_EOL
            . sprintf(
                AnsiblePathController::CHECK_INVENTORY,
                $inventory->id,
                '"hosts\u007f\r"',
                '"../hosts"',
                AnsiblePathRules::PARENT_SEGMENT
            ) . PHP_EOL
            . sprintf(AnsiblePathController::CHECK_FAILED, 2) . PHP_EOL,
            $ctrl->captured
        );
        foreach (["\e", "\u{9B}", "\x07", "\x7F", "\r"] as $control) {
            $this->assertStringNotContainsString($control, $ctrl->captured, 'a name or value cannot steer the terminal');
        }
    }

    /**
     * Within this test's transaction: the job templates and inventories
     * stored before it take values the claim takes, so that only this
     * test's records decide the output.
     */
    private function neutralizeStoredValues(): void
    {
        JobTemplate::updateAll(['playbook' => 'site.yml', 'limit' => null]);
        Inventory::updateAll(['source_path' => null]);
    }

    private function activeTemplateCount(): int
    {
        return (int)(new Query())->from('{{%job_template}}')->where(['deleted_at' => null])->count();
    }

    private function projectBoundInventoryCount(): int
    {
        return (int)(new Query())->from('{{%inventory}}')
            ->where(['inventory_type' => [Inventory::TYPE_FILE, Inventory::TYPE_DYNAMIC]])
            ->count();
    }

    /**
     * A job template stored with $playbook and $limit as older versions
     * saved them, without the rules.
     */
    private function template(int $userId, string $playbook, ?string $limit): JobTemplate
    {
        $template = $this->createJobTemplate(
            (int)$this->createProject($userId)->id,
            (int)$this->createInventory($userId)->id,
            (int)$this->createRunnerGroup($userId)->id,
            $userId
        );
        $template->playbook = $playbook;
        $template->limit = $limit;
        $template->save(false);

        return $template;
    }

    private function deletedTemplate(int $userId, string $playbook): void
    {
        $template = $this->template($userId, $playbook, '@/etc/passwd');
        $template->deleted_at = time();
        $template->save(false);
    }

    /**
     * An inventory of $type stored with $sourcePath as older versions saved
     * it, without the rules.
     */
    private function inventory(int $userId, string $type, ?string $sourcePath): Inventory
    {
        $inventory = $this->createInventory($userId);
        $inventory->inventory_type = $type;
        $inventory->source_path = $sourcePath;
        if ($type !== Inventory::TYPE_STATIC) {
            $inventory->project_id = (int)$this->createProject($userId)->id;
            $inventory->content = null;
        }
        $inventory->save(false);

        return $inventory;
    }

    private static function templateLine(JobTemplate $template, string $field, string $value, string $why): string
    {
        return sprintf(
            AnsiblePathController::CHECK_TEMPLATE,
            $template->id,
            SurveyDefinition::quote($template->name),
            $field,
            SurveyDefinition::quote($value),
            $why
        ) . PHP_EOL;
    }

    private static function inventoryLine(Inventory $inventory, string $sourcePath, string $why): string
    {
        return sprintf(
            AnsiblePathController::CHECK_INVENTORY,
            $inventory->id,
            SurveyDefinition::quote($inventory->name),
            SurveyDefinition::quote($sourcePath),
            $why
        ) . PHP_EOL;
    }

    /**
     * The command, with its output captured.
     */
    private function makeController(): AnsiblePathController
    {
        return new class ('ansible-path', \Yii::$app) extends AnsiblePathController {
            public string $captured = '';

            public function stdout($string): int
            {
                $this->captured .= $string;
                return 0;
            }
        };
    }
}
