<?php

declare(strict_types=1);

namespace app\models;

use app\services\TotpService;
use yii\base\Model;

/**
 * Form model for the TOTP login verification step.
 * Accepts either a 6-digit TOTP code or a recovery code (XXXX-XXXX format).
 * Each is accepted once: a TOTP code only for a time step later than the
 * last one the account accepted (TotpService::acceptCode()), a recovery code
 * is removed when it signs in. A used code gets the error of a wrong one and
 * counts as a failed attempt.
 */
class TotpVerifyForm extends Model
{
    /** A wrong, used or outdated code (sprintf: the attempts left). */
    public const INVALID_CODE = 'Invalid code. %d attempts remaining.';

    public const TOO_MANY_ATTEMPTS = 'Too many failed attempts. Please wait a few minutes before trying again.';

    public const NOT_CONFIGURED = 'Two-factor authentication is not configured for this account.';

    public string $code = '';

    private ?User $_user;
    private bool $_usedRecoveryCode = false;

    public function __construct(?User $user, array $config = [])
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
        return ['code' => 'Authentication Code'];
    }

    public function validateCode(string $attribute): void
    {
        if ($this->hasErrors() || $this->_user === null) {
            return;
        }

        /** @var TotpService $totp */
        $totp = \Yii::$app->get('totpService');

        if ($totp->rateLimiter->isLockedOut($this->_user->id)) {
            $this->addError($attribute, self::TOO_MANY_ATTEMPTS);
            return;
        }

        if ($totp->getUserSecret($this->_user) === null) {
            $this->addError($attribute, self::NOT_CONFIGURED);
            return;
        }

        $code = trim($this->code);

        // Try TOTP code first (6 digits), once per time step
        if ($totp->acceptCode($this->_user, $code)) {
            $totp->rateLimiter->clearRateLimit($this->_user->id);
            return;
        }

        // Try recovery code (XXXX-XXXX or XXXXXXXX)
        if ($totp->useRecoveryCode($this->_user, $code)) {
            $this->_usedRecoveryCode = true;
            $totp->rateLimiter->clearRateLimit($this->_user->id);
            return;
        }

        $remaining = $totp->rateLimiter->recordFailedAttempt($this->_user->id);
        if ($remaining > 0) {
            $this->addError($attribute, sprintf(self::INVALID_CODE, $remaining));
        } else {
            $this->addError($attribute, self::TOO_MANY_ATTEMPTS);
        }
    }

    public function usedRecoveryCode(): bool
    {
        return $this->_usedRecoveryCode;
    }

    public function getUser(): ?User
    {
        return $this->_user;
    }
}
