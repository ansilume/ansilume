<?php

declare(strict_types=1);

namespace app\models;

use app\services\TotpService;
use yii\base\Model;

/**
 * Form model for the TOTP activation step: user enters the 6-digit code
 * from their authenticator app to confirm setup. The time step of that code
 * is stored with the secret (TotpService::enable()), so the code cannot
 * sign in afterwards.
 */
class TotpSetupForm extends Model
{
    public const INVALID_CODE = 'Invalid verification code. Make sure the code from your authenticator app is current.';

    /** enable() before validate() passed: there is no confirmed code. */
    public const NOT_VALIDATED = 'The setup code must be validated before TOTP is enabled.';

    public string $code = '';

    private string $_secret;
    private User $_user;

    /** The time step of the code that validate() accepted. */
    private ?int $_acceptedStep = null;

    public function __construct(User $user, #[\SensitiveParameter] string $secret, array $config = [])
    {
        $this->_user = $user;
        $this->_secret = $secret;
        parent::__construct($config);
    }

    public function rules(): array
    {
        return [
            [['code'], 'required'],
            [['code'], 'string', 'length' => 6],
            [['code'], 'match', 'pattern' => '/^\d{6}$/'],
            [['code'], 'validateTotpCode'],
        ];
    }

    public function attributeLabels(): array
    {
        return ['code' => 'Verification Code'];
    }

    public function validateTotpCode(string $attribute): void
    {
        if ($this->hasErrors()) {
            return;
        }

        /** @var TotpService $totp */
        $totp = \Yii::$app->get('totpService');
        $this->_acceptedStep = $totp->matchedStep($this->_secret, $this->code);
        if ($this->_acceptedStep === null) {
            $this->addError($attribute, self::INVALID_CODE);
        }
    }

    /**
     * Activate TOTP for the user, with the time step of the validated code.
     *
     * @return string[]|null Raw recovery codes to display once; null when TOTP was enabled meanwhile.
     * @throws \LogicException before validate() accepted a code
     */
    public function enable(): ?array
    {
        if ($this->_acceptedStep === null) {
            throw new \LogicException(self::NOT_VALIDATED);
        }
        /** @var TotpService $totp */
        $totp = \Yii::$app->get('totpService');
        return $totp->enable($this->_user, $this->_secret, $this->_acceptedStep);
    }

    public function getUser(): User
    {
        return $this->_user;
    }

    public function getSecret(): string
    {
        return $this->_secret;
    }
}
