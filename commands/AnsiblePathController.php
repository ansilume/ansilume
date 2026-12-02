<?php

declare(strict_types=1);

namespace app\commands;

use app\components\AnsiblePathRules;
use app\components\SurveyDefinition;
use app\models\Inventory;
use app\models\JobTemplate;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Lists the stored values that the claim refuses as paths or patterns that
 * lead out of the project (AnsiblePathRules): the playbook and the limit of
 * a job template, and the source path of a file or dynamic inventory.
 */
class AnsiblePathController extends Controller
{
    /** sprintf(): the ID, the quoted name, "playbook" or "limit", the quoted value, then why the claim refuses it. */
    public const CHECK_TEMPLATE = 'Job template #%d %s: %s %s is refused: %s';

    /** sprintf(): the ID, the quoted name, the quoted source path, then why the claim refuses it. */
    public const CHECK_INVENTORY = 'Inventory #%d %s: source path %s is refused: %s';

    /** sprintf(): how many job templates, then how many file and dynamic inventories there are. */
    public const CHECK_PASSED = 'The claim takes the playbooks and limits of all %d job template(s) and the source paths of all %d file and dynamic inventory(ies).';

    /** sprintf(): how many job templates and inventories have a value the claim refuses. */
    public const CHECK_FAILED = 'The claim refuses %d of them: their jobs fail before they run until the value is changed as the message says.';

    /**
     * List every job template that is not soft-deleted and whose playbook or
     * limit the claim refuses, and every file or dynamic inventory whose
     * source path it refuses, with the reason: versions up to 2.16.0 saved
     * such values, and the claim fails each job that would use one before
     * it runs. A static inventory's source path is neither read nor checked.
     * Names and values are quoted with their control characters escaped.
     * Exits with 65 (DATAERR) when it lists one.
     */
    public function actionCheck(): int
    {
        $templates = JobTemplate::find()
            ->select(['id', 'name', 'playbook', 'limit'])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        $inventories = Inventory::find()
            ->select(['id', 'name', 'source_path'])
            ->andWhere(['inventory_type' => [Inventory::TYPE_FILE, Inventory::TYPE_DYNAMIC]])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        $refused = 0;
        foreach ($templates as $template) {
            $refused += $this->printRefused(self::templateLines($template));
        }
        foreach ($inventories as $inventory) {
            $refused += $this->printRefused(self::inventoryLines($inventory));
        }
        if ($refused === 0) {
            $this->stdout(sprintf(self::CHECK_PASSED, count($templates), count($inventories)) . PHP_EOL);
            return ExitCode::OK;
        }
        $this->stdout(sprintf(self::CHECK_FAILED, $refused) . PHP_EOL);

        return ExitCode::DATAERR;
    }

    /**
     * Print $lines, the refused values of one job template or inventory;
     * 1 when there is one, else 0.
     *
     * @param list<string> $lines
     */
    private function printRefused(array $lines): int
    {
        foreach ($lines as $line) {
            $this->stdout($line . PHP_EOL);
        }

        return $lines === [] ? 0 : 1;
    }

    /**
     * The lines of $template's playbook and limit that the claim refuses,
     * the playbook first.
     *
     * @return list<string>
     */
    private static function templateLines(JobTemplate $template): array
    {
        $playbook = (string)$template->playbook;
        $limit = (string)$template->limit;
        $refusals = [
            'playbook' => [$playbook, AnsiblePathRules::playbookRefusal($playbook)],
            'limit' => [$limit, AnsiblePathRules::limitRefusal($limit)],
        ];
        $lines = [];
        foreach ($refusals as $field => [$value, $why]) {
            if ($why !== null) {
                $lines[] = sprintf(
                    self::CHECK_TEMPLATE,
                    (int)$template->id,
                    SurveyDefinition::quote((string)$template->name),
                    $field,
                    SurveyDefinition::quote($value),
                    $why
                );
            }
        }

        return $lines;
    }

    /**
     * The line of $inventory's source path when the claim refuses it.
     *
     * @return list<string>
     */
    private static function inventoryLines(Inventory $inventory): array
    {
        $sourcePath = (string)$inventory->source_path;
        $why = AnsiblePathRules::sourcePathRefusal($sourcePath);
        if ($why === null) {
            return [];
        }

        return [sprintf(
            self::CHECK_INVENTORY,
            (int)$inventory->id,
            SurveyDefinition::quote((string)$inventory->name),
            SurveyDefinition::quote($sourcePath),
            $why
        )];
    }
}
