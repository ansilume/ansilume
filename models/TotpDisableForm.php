<?php

declare(strict_types=1);

namespace app\models;

use app\services\TotpService;
use yii\base\Model;

/**
 * Form model for disabling TOTP 2FA.
 * Requires a valid TOTP code or recovery code to confirm. A TOTP code is
 * used up as on the sign-in (TotpService::acceptCode()): the code that
 * signed in does not disable TOTP.
 */
class TotpDisableForm extends Model
{
    public const INVALID_CODE = 'Invalid code. Enter a current authenticator code or a valid recovery code.';

    public const NOT_CONFIGURED = 'Two-factor authentication is not configured.';

    public string $code = '';

    private User $_user;

    public function __construct(User $user, array $config = [])
    {
        $this->_user = $user;
        parent::__construct($config);
    }

    public function rules(): array
    {
        return [
            [['code'], 'required'],
            [['code'], 'string', 'max' => 12],
            [['code'], 'validateCode'],
        ];
    }

    public function attributeLabels(): array
    {
        return ['code' => 'Current Code'];
    }

    public function validateCode(string $attribute): void
    {
        if ($this->hasErrors()) {
            return;
        }

        /** @var TotpService $totp */
        $totp = \Yii::$app->get('totpService');

        if ($totp->getUserSecret($this->_user) === null) {
            $this->addError($attribute, self::NOT_CONFIGURED);
            return;
        }

        $code = trim($this->code);

        // Try TOTP code (6 digits), once per time step
        if ($totp->acceptCode($this->_user, $code)) {
            return;
        }

        // Try recovery code
        if ($totp->verifyRecoveryCode($code, $totp->getStoredRecoveryCodes($this->_user)) >= 0) {
            return;
        }

        $this->addError($attribute, self::INVALID_CODE);
    }

    /**
     * Disable TOTP for the user after validation passes.
     */
    public function disable(): void
    {
        /** @var TotpService $totp */
        $totp = \Yii::$app->get('totpService');
        $totp->disable($this->_user);
    }

    public function getUser(): User
    {
        return $this->_user;
    }
}
