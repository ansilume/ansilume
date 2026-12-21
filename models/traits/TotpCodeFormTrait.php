<?php

declare(strict_types=1);

namespace app\models\traits;

/**
 * What a form that takes one code of the TOTP sign-in or of disabling TOTP
 * (TotpVerifyForm, TotpDisableForm) shares: a TOTP code or a recovery code. The format rules (required, at most 12
 * characters) come first; validateCode() runs only when they passed, so a
 * code they refuse uses up no time step and counts as no attempt.
 *
 * The using class is a yii\base\Model.
 */
trait TotpCodeFormTrait
{
    public string $code = '';

    /**
     * @return list<array<int|string, mixed>>
     */
    public function rules(): array
    {
        return [
            [['code'], 'required'],
            [['code'], 'string', 'max' => 12],
            [['code'], 'validateCode'],
        ];
    }

    /**
     * Inline validator of the code, run after the format rules.
     */
    abstract public function validateCode(string $attribute): void;
}
