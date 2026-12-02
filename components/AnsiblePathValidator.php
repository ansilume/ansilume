<?php

declare(strict_types=1);

namespace app\components;

use yii\base\InvalidConfigException;
use yii\validators\Validator;

/**
 * The model rule of AnsiblePathRules: the attribute's value, when it is
 * text, gets the refusal of the rule of $kind as its error, word for word
 * (the messages are AnsiblePathRules' constants). A value that is no text
 * is left to the attribute's string rule, which reports it.
 *
 * ```php
 * [['playbook'], AnsiblePathValidator::class, 'kind' => AnsiblePathValidator::KIND_PLAYBOOK]
 * ```
 */
final class AnsiblePathValidator extends Validator
{
    /** A job template's playbook: AnsiblePathRules::playbookRefusal(). */
    public const KIND_PLAYBOOK = 'playbook';

    /** An inventory's source path: AnsiblePathRules::sourcePathRefusal(). */
    public const KIND_SOURCE_PATH = 'source_path';

    /** The limit of a job template or a job: AnsiblePathRules::limitRefusal(). */
    public const KIND_LIMIT = 'limit';

    /** sprintf(): the kind as configured. */
    public const UNKNOWN_KIND = 'Unknown kind "%s" of AnsiblePathValidator: use one of its KIND_* constants.';

    /** Which rule applies: one of the KIND_* constants. */
    public string $kind = '';

    /**
     * @throws InvalidConfigException for a kind that is none of the KIND_* constants
     */
    public function init(): void
    {
        parent::init();
        if (!in_array($this->kind, [self::KIND_PLAYBOOK, self::KIND_SOURCE_PATH, self::KIND_LIMIT], true)) {
            throw new InvalidConfigException(sprintf(self::UNKNOWN_KIND, $this->kind));
        }
    }

    /**
     * @param \yii\base\Model $model
     * @param string $attribute
     */
    public function validateAttribute($model, $attribute): void
    {
        $value = $model->$attribute;
        if (!is_string($value)) {
            return;
        }
        $refusal = $this->refusalOf($value);
        if ($refusal !== null) {
            $model->addError($attribute, $refusal);
        }
    }

    /**
     * @throws InvalidConfigException for a kind changed to none of the KIND_* constants after init()
     */
    private function refusalOf(string $value): ?string
    {
        return match ($this->kind) {
            self::KIND_PLAYBOOK => AnsiblePathRules::playbookRefusal($value),
            self::KIND_SOURCE_PATH => AnsiblePathRules::sourcePathRefusal($value),
            self::KIND_LIMIT => AnsiblePathRules::limitRefusal($value),
            default => throw new InvalidConfigException(sprintf(self::UNKNOWN_KIND, $this->kind)),
        };
    }
}
