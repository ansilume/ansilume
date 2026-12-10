<?php

declare(strict_types=1);

namespace app\models;

use app\components\AnsiblePathValidator;
use app\components\SubmittedId;
use app\components\SurveyDefinition;
use app\components\SurveyField;
use app\components\SurveySecrets;
use app\components\TemplateSurveyValidator;
use app\models\traits\TriggerTokenTrait;
use app\services\JobLaunchSecrets;
use app\services\JobTemplateRuleAssignment;
use yii\db\ActiveRecord;
use yii\validators\Validator;

/**
 * @property int         $id
 * @property string      $name
 * @property string|null $description
 * @property int         $project_id
 * @property int         $inventory_id
 * @property int|null    $credential_id
 * @property string      $playbook
 * @property string|null $extra_vars        JSON
 * @property int         $verbosity
 * @property int         $forks
 * @property bool        $become
 * @property string      $become_method
 * @property string      $become_user
 * @property string|null $limit
 * @property string|null $tags
 * @property string|null $skip_tags
 * @property int         $timeout_minutes   Timeout in minutes (default 120)
 * @property int|null    $runner_group_id
 * @property int|null    $approval_rule_id
 * @property string|null $survey_fields     JSON array of SurveyField definitions
 * @property string|null $trigger_token     SHA-256 hex of the raw trigger token; null = disabled
 * @property int|null    $trigger_token_created_by user who generated the current trigger token; null = created before tokens recorded it
 * @property string|null $lint_output       Last ansible-lint output
 * @property int|null    $lint_at           Unix timestamp of last lint run
 * @property int|null    $lint_exit_code    Exit code of last ansible-lint run (0 = clean)
 * @property int|null    $lint_queued_at    Unix timestamp of a lint run requested whose result is not stored yet (null = none pending); set in code only (LintService)
 * @property int         $created_by
 * @property int         $created_at
 * @property int         $updated_at
 * @property int|null    $deleted_at    Unix timestamp when soft-deleted (null = active)
 * @property JobTemplateVaultCheck|null $vaultCheck
 *
 * @property Project     $project
 * @property Inventory   $inventory
 * @property Credential|null $credential
 * @property JobTemplateCredential[] $jobTemplateCredentials
 * @property RunnerGroup|null $runnerGroup
 * @property ApprovalRule|null $approvalRule
 * @property User        $creator
 * @property Job[]       $jobs
 */
class JobTemplate extends ActiveRecord
{
    use TriggerTokenTrait;

    /**
     * The template a new record copies (set by the clone action): the survey
     * rules compare with its survey and extra vars instead of an empty
     * template, so a template saved before the rules can still be cloned.
     */
    private ?JobTemplate $copiedFrom = null;

    public static function tableName(): string
    {
        return '{{%job_template}}';
    }

    /**
     * Default scope: exclude soft-deleted templates from all queries.
     * Use {@see findWithDeleted()} to include them.
     */
    public static function find(): \yii\db\ActiveQuery
    {
        return parent::find()->andWhere(['{{%job_template}}.deleted_at' => null]);
    }

    /**
     * Query that includes soft-deleted templates (for admin / audit views).
     */
    public static function findWithDeleted(): \yii\db\ActiveQuery
    {
        return parent::find();
    }

    /**
     * Soft-delete this template by setting deleted_at. The trigger token goes
     * with it: the template's page answers 404 from now on, so nobody could
     * revoke the token, and the user who generated it could not be deleted.
     */
    public function softDelete(): bool
    {
        $this->deleted_at = time();
        $this->clearTriggerToken();
        return $this->save(false, ['deleted_at', 'trigger_token', 'trigger_token_created_by']);
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    public function behaviors(): array
    {
        return [\yii\behaviors\TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['name', 'project_id', 'inventory_id', 'playbook', 'runner_group_id'], 'required'],
            [['name'], 'string', 'max' => 128],
            [['description'], 'string', 'max' => 1000],
            [['playbook'], 'string', 'max' => 512],
            // On every validated save: a stored playbook that leads out of the
            // project must be changed before the template saves again.
            [['playbook'], AnsiblePathValidator::class, 'kind' => AnsiblePathValidator::KIND_PLAYBOOK],
            [['extra_vars'], 'string', 'max' => 65535],
            [['extra_vars'], 'validateJson'],
            // Both survey rules run only when the survey or the extra vars change.
            [['extra_vars'], TemplateSurveyValidator::class],
            [['verbosity'], 'integer', 'min' => 0, 'max' => 5],
            [['forks'], 'integer', 'min' => 1, 'max' => 200],
            [['become'], 'boolean'],
            [['become_method'], 'in', 'range' => ['sudo', 'su', 'pbrun', 'pfexec', 'doas']],
            [['become_user'], 'string', 'max' => 64],
            [['limit'], 'string', 'max' => 255],
            [['limit'], AnsiblePathValidator::class, 'kind' => AnsiblePathValidator::KIND_LIMIT],
            [['timeout_minutes'], 'integer', 'min' => 1, 'max' => 1440],
            [['tags', 'skip_tags'], 'string', 'max' => 512],
            [['survey_fields'], 'string', 'max' => 65535],
            [['survey_fields'], 'validateJson'],
            [['survey_fields'], TemplateSurveyValidator::class],
            // Set in code only: a form must not choose the token or whom the
            // template's trigger runs as.
            [['!trigger_token'], 'string', 'max' => 64],
            [['project_id', 'inventory_id', 'credential_id', 'runner_group_id'], 'integer'],
            // Set in code only: the rule that gates the template's launches is
            // for admins to choose (JobTemplateRuleAssignment checks who may).
            [['!approval_rule_id'], 'integer'],
            [['!created_by', '!trigger_token_created_by'], 'integer'],
            // Unknown ids would otherwise fail on the foreign keys with a server error.
            [
                ['project_id'],
                'exist',
                'skipOnError' => true,
                'targetClass' => Project::class,
                'targetAttribute' => ['project_id' => 'id'],
                'message' => 'The selected project does not exist.',
            ],
            [
                ['runner_group_id'],
                'exist',
                'skipOnError' => true,
                'targetClass' => RunnerGroup::class,
                'targetAttribute' => ['runner_group_id' => 'id'],
                'message' => 'The selected runner group does not exist.',
            ],
            [
                ['approval_rule_id'],
                'exist',
                'skipOnError' => true,
                'targetClass' => ApprovalRule::class,
                'targetAttribute' => ['approval_rule_id' => 'id'],
                'message' => 'The selected approval rule does not exist.',
            ],
            [
                ['credential_id'],
                'exist',
                'skipOnError' => true,
                'targetClass' => Credential::class,
                'targetAttribute' => ['credential_id' => 'id'],
                'message' => 'The selected credential does not exist.',
            ],
            [
                ['inventory_id'],
                'exist',
                'skipOnError' => true,
                'targetClass' => Inventory::class,
                'targetAttribute' => ['inventory_id' => 'id'],
                'message' => 'The selected inventory does not exist.',
            ],
            // New templates, and changes of project or inventory only: older
            // templates keep running and show a warning instead.
            [
                ['inventory_id'],
                'validateInventoryProject',
                'skipOnError' => true,
                'when' => fn (self $m): bool => $m->isNewRecord
                    || $m->isAttributeChanged('inventory_id', false)
                    || $m->isAttributeChanged('project_id', false),
            ],
            // One rule per launch: the template's own rule is its inventory's
            // rule, or none (JobTemplateRuleAssignment::RULES_DIFFER). The
            // save's transaction checks it again, under the inventory's share lock.
            [
                ['approval_rule_id'],
                fn (): bool => JobTemplateRuleAssignment::vetoesDifferentRules($this, false),
                'skipOnError' => true,
                'when' => fn (self $m): bool => $m->isNewRecord
                    || $m->isAttributeChanged('approval_rule_id', false)
                    || $m->isAttributeChanged('inventory_id', false),
            ],
        ];
    }

    /**
     * File and dynamic inventories must come from the template's project: the
     * runner checks out only that project and looks for the inventory there.
     */
    public function validateInventoryProject(string $attribute): void
    {
        // Without a valid project there is nothing to compare with.
        if ($this->hasErrors('project_id')) {
            return;
        }
        $inventory = Inventory::findOne((int)$this->inventory_id);
        if ($inventory === null || !$inventory->belongsToOtherProjectThan((int)$this->project_id)) {
            return;
        }
        $this->addError($attribute, sprintf(
            'File and dynamic inventories must belong to the job template\'s project, but "%s" belongs to another project. '
            . 'Choose an inventory of this project or a static inventory.',
            $inventory->name
        ));
    }

    /**
     * Accept only inventories that match $filter, the acting user's team
     * filter ({@see \app\services\ProjectAccessChecker::buildChildResourceFilter()}
     * on inventory.project_id), so a crafted request cannot point a template
     * at an inventory of a project the user cannot see. Unknown and hidden
     * inventories get the same message. An unchanged inventory is not
     * checked again.
     *
     * The check runs before every other rule: the inventory project rule
     * names the inventory in its message, which would give hidden names away.
     *
     * @param array<int|string, mixed>|null $filter null: every inventory
     */
    public function restrictInventories(?array $filter): void
    {
        if ($filter === null) {
            return;
        }
        $visible = Validator::createValidator('exist', $this, ['inventory_id'], [
            'targetClass' => Inventory::class,
            'targetAttribute' => ['inventory_id' => 'id'],
            'filter' => $filter,
            'message' => 'The selected inventory does not exist.',
            'when' => fn (self $m): bool => $m->isNewRecord || $m->isAttributeChanged('inventory_id', false),
        ]);
        /** @var \ArrayObject<int, Validator> $validators Model::getValidators() always returns its ArrayObject */
        $validators = $this->getValidators();
        $validators->exchangeArray(array_merge([$visible], $validators->getArrayCopy()));
    }

    /**
     * True when the stored inventory is a file or dynamic inventory of
     * another project (templates saved before that was rejected).
     */
    public function hasCrossProjectInventory(): bool
    {
        return $this->inventory !== null && $this->inventory->belongsToOtherProjectThan((int)$this->project_id);
    }

    public function attributeLabels(): array
    {
        return [
            'runner_group_id' => 'Runner',
            'approval_rule_id' => 'Approval rule',
        ];
    }

    /**
     * survey_fields and extra_vars must be JSON. The extra vars must also be
     * JSON a launch can store: JSON allows a number too large for it (1e999,
     * -1e999), which PHP reads as infinity and cannot write back, so every
     * launch would be refused. They get the message of that refusal.
     */
    public function validateJson(string $attribute): void
    {
        if (empty($this->$attribute)) {
            return;
        }
        $decoded = json_decode((string)$this->$attribute);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->addError($attribute, ucfirst($attribute) . ' must be valid JSON.');
        } elseif ($attribute === 'extra_vars' && json_encode($decoded) === false) {
            $this->addError($attribute, SurveySecrets::unencodable(JobLaunchSecrets::EXTRA_VARS, json_last_error()));
        }
    }

    public function getProject(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Project::class, ['id' => 'project_id']);
    }

    public function getInventory(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Inventory::class, ['id' => 'inventory_id']);
    }

    public function getCredential(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Credential::class, ['id' => 'credential_id']);
    }

    /**
     * Every credential of this template in precedence order: the primary
     * credential first, then the additional ones by pivot sort_order. For
     * single-slot ansible arguments (--user, --private-key,
     * --vault-password-file) the first credential that provides one wins.
     *
     * Regression: the former credentials relation sorted by credential id,
     * so the documented order never applied.
     *
     * @return list<Credential>
     */
    public function orderedCredentials(): array
    {
        $ordered = [];
        if ($this->credential !== null) {
            $ordered[$this->credential->id] = $this->credential;
        }
        foreach ($this->jobTemplateCredentials as $row) {
            $credential = $row->credential;
            if ($credential !== null && !isset($ordered[$credential->id])) {
                $ordered[$credential->id] = $credential;
            }
        }

        return array_values($ordered);
    }

    /**
     * Non-secret description of the credentials, in precedence order. The
     * primary is the credential credential_id names as the integer rule
     * reads an ID (SubmittedId): a submitted value that is none, such as a
     * JSON number beyond the int range, whose (int) cast warns on PHP 8.5,
     * names no primary credential.
     *
     * @return list<array{id: int, name: string, credential_type: string, role: string}>
     */
    public function credentialSnapshot(): array
    {
        $primaryId = SubmittedId::of($this->credential_id);

        return array_map(static fn (Credential $credential): array => [
            'id' => (int)$credential->id,
            'name' => (string)$credential->name,
            'credential_type' => (string)$credential->credential_type,
            'role' => (int)$credential->id === $primaryId ? Credential::ROLE_PRIMARY : Credential::ROLE_ADDITIONAL,
        ], $this->orderedCredentials());
    }

    /**
     * Pivot rows, the precedence source for additional credentials.
     */
    public function getJobTemplateCredentials(): \yii\db\ActiveQuery
    {
        return $this->hasMany(JobTemplateCredential::class, ['job_template_id' => 'id'])
            ->orderBy(['sort_order' => SORT_ASC, 'credential_id' => SORT_ASC]);
    }

    public function getRunnerGroup(): \yii\db\ActiveQuery
    {
        return $this->hasOne(RunnerGroup::class, ['id' => 'runner_group_id']);
    }

    public function getVaultCheck(): \yii\db\ActiveQuery
    {
        return $this->hasOne(JobTemplateVaultCheck::class, ['job_template_id' => 'id']);
    }

    public function getApprovalRule(): \yii\db\ActiveQuery
    {
        return $this->hasOne(ApprovalRule::class, ['id' => 'approval_rule_id']);
    }

    public function getCreator(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    public function getJobs(): \yii\db\ActiveQuery
    {
        return $this->hasMany(Job::class, ['job_template_id' => 'id']);
    }

    /**
     * Parse survey_fields JSON into SurveyField value objects.
     *
     * @return SurveyField[]
     */
    public function getSurveyFields(): array
    {
        return SurveyField::parseJson($this->survey_fields);
    }

    public function hasSurvey(): bool
    {
        return !empty($this->survey_fields) && $this->getSurveyFields() !== [];
    }

    /**
     * The password fields (type exactly 'password') of a survey definition,
     * usable and unusable names apart ({@see SurveyDefinition::passwordFields()}).
     * Reads the raw JSON, so a malformed definition never throws.
     *
     * @return array{usable: list<string>, unusable: list<string>}
     */
    public static function passwordFieldsFromJson(?string $json): array
    {
        return SurveyDefinition::passwordFields($json);
    }

    /**
     * Every password field name of this template, usable or not
     * ({@see SurveyDefinition::secretNames()}): values stored under these
     * exact top-level keys are password answers, stored only sealed and
     * shown as the placeholder. A name that cannot carry an answer only
     * keeps the template from being launched (JobLaunchSecrets).
     *
     * @return list<string>
     */
    public function passwordFieldNames(): array
    {
        return SurveyDefinition::secretNames($this->survey_fields);
    }

    /**
     * The extra vars for display, with SurveySecrets::PLACEHOLDER as the
     * value of every key that is a password field's name. Only templates
     * saved before such keys were refused have them; their extra vars are
     * shown re-encoded, a JSON object still as an object.
     */
    public function getMaskedExtraVars(): ?string
    {
        $vars = json_decode((string)$this->extra_vars, true);
        if (!is_array($vars)) {
            return $this->extra_vars;
        }
        $split = SurveySecrets::split($vars, $this->passwordFieldNames());
        if ($split['secret'] === []) {
            return $this->extra_vars;
        }

        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

        return (string)SurveySecrets::reencode($this->extra_vars, $split['public'], $flags);
    }

    /**
     * Compare the survey rules with $source, the template this new record
     * copies (clone), instead of an empty template.
     */
    public function setCopiedFrom(?self $source): void
    {
        $this->copiedFrom = $source;
    }

    /**
     * survey_fields and extra_vars as the survey rules compare with them:
     * the stored values of a saved template, the copied template's for a
     * clone, none for other new templates.
     *
     * @return array{survey_fields: string|null, extra_vars: string|null}
     */
    public function getValidationBaseline(): array
    {
        if (!$this->isNewRecord) {
            $survey = $this->getOldAttribute('survey_fields');
            $extraVars = $this->getOldAttribute('extra_vars');

            return ['survey_fields' => is_string($survey) ? $survey : null, 'extra_vars' => is_string($extraVars) ? $extraVars : null];
        }
        $source = $this->copiedFrom;

        return ['survey_fields' => $source?->survey_fields, 'extra_vars' => $source?->extra_vars];
    }
}
