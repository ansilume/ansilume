<?php

declare(strict_types=1);

namespace app\models;

use yii\base\Model;

/**
 * Form model for requesting a password reset email.
 */
class PasswordResetRequestForm extends Model
{
    /**
     * The note of the Forgot Password page while LDAP is enabled: Ansilume
     * sends no reset link for an LDAP account (sendResetEmail()), and the
     * page says so to everyone, so that it tells no one which addresses are
     * LDAP accounts. Up to 2.18.0 a directory user got the generic answer
     * and no email, and nothing said where to reset the password.
     */
    public const DIRECTORY_NOTE = 'Signing in with your directory (LDAP / Active Directory) account? Ansilume does not keep its password and sends no reset link for it: reset it in the directory, as your IT department does.';

    public string $email = '';

    /**
     * Whether the Forgot Password page shows DIRECTORY_NOTE: while LDAP is
     * enabled.
     */
    public static function showsDirectoryNote(): bool
    {
        $ldap = \Yii::$app->params['ldap'] ?? [];
        return is_array($ldap) && !empty($ldap['enabled']);
    }

    public function rules(): array
    {
        return [
            [['email'], 'required'],
            [['email'], 'email'],
            [['email'], 'string', 'max' => 255],
        ];
    }

    /**
     * Send the password reset email if the user exists and is active.
     *
     * Always returns true to prevent email enumeration — the caller shows
     * a generic success message regardless of whether the email was found.
     */
    public function sendResetEmail(): bool
    {
        /** @var User|null $user */
        $user = User::findOne(['email' => $this->email, 'status' => User::STATUS_ACTIVE]);
        if ($user === null) {
            return true;
        }
        // LDAP-managed accounts cannot reset their password through Ansilume —
        // the directory owns the credential. We silently skip rather than
        // surface "this user is LDAP" so the request stays enumeration-safe.
        if ($user->isLdap()) {
            return true;
        }

        // Re-use existing token if still valid (prevents token flooding)
        if (!$user->isPasswordResetTokenValid()) {
            $user->generatePasswordResetToken();
            if (!$user->save(false)) {
                return false;
            }
        }

        $expireMinutes = (int)ceil(User::PASSWORD_RESET_TOKEN_EXPIRE / 60);
        $resetUrl = $this->buildResetUrl($user->password_reset_token);

        try {
            /** @var \yii\mail\MailerInterface $mailer */
            $mailer = \Yii::$app->mailer;
            $sent = $mailer->compose(
                ['html' => 'password-reset-html', 'text' => 'password-reset-text'],
                [
                    'user' => $user,
                    'resetUrl' => $resetUrl,
                    'expireMinutes' => $expireMinutes,
                ]
            )
                ->setFrom([\Yii::$app->params['senderEmail'] => \Yii::$app->params['senderName']])
                ->setTo($user->email)
                ->setSubject('[Ansilume] Password Reset')
                ->send();

            if (!$sent) {
                \Yii::error("PasswordResetRequestForm: mailer returned false for {$user->email}", __CLASS__);
            }
        } catch (\Throwable $e) {
            \Yii::error("PasswordResetRequestForm: failed to send reset email: {$e->getMessage()}", __CLASS__);
        }

        return true;
    }

    private function buildResetUrl(#[\SensitiveParameter] ?string $token): string
    {
        // APP_URL (→ appBaseUrl) wins over request hostInfo so reverse-proxy
        // deployments don't mail out the internal hostname the app saw on
        // the request. Fall back to hostInfo only when operators haven't
        // pinned an explicit APP_URL in their env.
        $baseUrl = '';
        if (!empty(\Yii::$app->params['appBaseUrl'])) {
            $baseUrl = rtrim(\Yii::$app->params['appBaseUrl'], '/');
        } elseif (\Yii::$app->has('request') && \Yii::$app->request instanceof \yii\web\Request) {
            $baseUrl = \Yii::$app->request->hostInfo;
        }
        return $baseUrl . \Yii::$app->urlManager->createUrl(['/site/reset-password', 'token' => $token]);
    }
}
