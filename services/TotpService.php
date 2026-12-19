<?php

declare(strict_types=1);

namespace app\services;

use app\components\SecretCipher;
use app\components\SecretCipherException;
use app\models\User;
use OTPHP\TOTP;
use yii\base\Component;
use yii\base\Exception;

/**
 * Manages TOTP two-factor authentication: secret generation, QR URIs,
 * code verification, recovery codes, and encrypted secret storage.
 *
 * @property TotpRateLimiter $rateLimiter
 */
class TotpService extends Component
{
    /** How often useRecoveryCode() reads the codes again after another request changed them. */
    public const RECOVERY_CODE_ATTEMPTS = 3;

    /** Number of recovery codes to generate. */
    public int $recoveryCodeCount = 10;

    /**
     * Tolerance for clock drift, in seconds, as otphp's verify() takes its
     * leeway: besides the code of the current time step, the code of the
     * step before (or after) counts while now is within this many seconds of
     * the boundary between the two (1: in the first second of a step, the
     * code of the step before). At most the period less one second.
     */
    public int $window = 1;

    /**
     * Rate limiter instance. Accessed via Yii2's magic getter/setter so that
     * nested array configuration from `config/web.php` (e.g. `rateLimiter =>
     * ['class' => TotpRateLimiter::class]`) is resolved through the DI
     * container instead of being blindly assigned to a typed property.
     */
    private ?TotpRateLimiter $_rateLimiter = null;

    public function getRateLimiter(): TotpRateLimiter
    {
        if ($this->_rateLimiter === null) {
            $this->_rateLimiter = new TotpRateLimiter();
        }
        return $this->_rateLimiter;
    }

    /**
     * @param TotpRateLimiter|array<string, mixed> $value
     */
    public function setRateLimiter(TotpRateLimiter|array $value): void
    {
        if (is_array($value)) {
            $class = is_string($value['class'] ?? null) ? $value['class'] : TotpRateLimiter::class;
            unset($value['class']);
            $instance = new $class();
            foreach ($value as $k => $v) {
                $instance->$k = $v;
            }
            /** @var TotpRateLimiter $instance */
            $value = $instance;
        }
        $this->_rateLimiter = $value;
    }

    // ── Secret management ────────────────────────────────────────────────────

    /**
     * Generate a new TOTP shared secret (Base32, 160 bits).
     */
    public function generateSecret(): string
    {
        $totp = TOTP::generate();
        return $totp->getSecret();
    }

    /**
     * Build the otpauth:// provisioning URI for QR code scanning.
     */
    public function buildProvisioningUri(#[\SensitiveParameter] string $secret, User $user): string
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('TOTP secret must not be empty.');
        }
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel((string)$user->email ?: 'user');
        $issuer = \Yii::$app->name ?: 'Ansilume';
        $totp->setIssuer($issuer);
        return $totp->getProvisioningUri();
    }

    /**
     * Generate a QR code as a data URI (PNG, base64-encoded) for embedding in HTML.
     */
    public function generateQrDataUri(#[\SensitiveParameter] string $provisioningUri): string
    {
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(250),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
        );
        $writer = new \BaconQrCode\Writer($renderer);
        $svg = $writer->writeString($provisioningUri);
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * The time step (Unix time / period) whose code $code is, among the steps
     * within the tolerance around now ($window), or null when it is none of
     * them. The latest step wins when the code of two steps is the same.
     * Only checks the code: acceptCode() uses it up.
     */
    public function matchedStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): ?int
    {
        if ($secret === '' || preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        $totp = TOTP::createFromSecret($secret);
        $period = $totp->getPeriod();
        $now = $this->currentTimestamp();
        $leeway = min(max(0, $this->window), $period - 1);
        $matched = null;
        foreach ([$now - $leeway, $now, $now + $leeway] as $timestamp) {
            if ($timestamp >= 0 && hash_equals($totp->at($timestamp), $code)) {
                $matched = max($matched ?? 0, intdiv($timestamp, $period));
            }
        }
        return $matched;
    }

    /**
     * Accept a TOTP code of the user's stored secret once, as RFC 6238
     * section 5.2 requires: only for a time step later than the last one the
     * account accepted (user.totp_last_used_step). One conditional UPDATE
     * stores the step, so of two requests with the same code only one
     * passes; it also needs the secret the code was checked against, so a
     * code of a secret that was replaced meanwhile is refused. false for a
     * wrong code, a used one and one of an older step alike.
     */
    public function acceptCode(User $user, #[\SensitiveParameter] string $code): bool
    {
        $secret = $this->getUserSecret($user);
        $step = $secret === null ? null : $this->matchedStep($secret, $code);
        if ($step === null) {
            return false;
        }

        $accepted = User::updateAll(
            ['totp_last_used_step' => $step],
            [
                'and',
                ['id' => $user->id, 'totp_enabled' => true, 'totp_secret' => $user->totp_secret],
                ['or', ['totp_last_used_step' => null], ['<', 'totp_last_used_step', $step]],
            ]
        ) === 1;
        if ($accepted) {
            $this->keep($user, ['totp_last_used_step' => $step]);
        }
        return $accepted;
    }

    /**
     * The user's recovery codes as the database holds them now (the JSON
     * text), or null when there are none. Protected so tests can hand
     * useRecoveryCode() codes another request changed meanwhile.
     */
    protected function storedRecoveryCodesText(User $user): ?string
    {
        $stored = User::find()->select('recovery_codes')->where(['id' => $user->id])->scalar();
        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    /**
     * The Unix time the codes are checked at. Protected so tests can set it.
     */
    protected function currentTimestamp(): int
    {
        return time();
    }

    // ── Encrypted secret storage ─────────────────────────────────────────────

    /**
     * Encrypt a TOTP secret for database storage ({@see SecretCipher}).
     *
     * @throws Exception wrapping the cipher error, as before the cipher was shared
     */
    protected function encryptSecret(#[\SensitiveParameter] string $plainSecret): string
    {
        try {
            return (new SecretCipher())->encrypt($plainSecret);
        } catch (SecretCipherException $e) {
            throw new Exception($e->describeFor('TOTP secret', 'encryption'), 0, $e);
        }
    }

    /**
     * Decrypt a TOTP secret from database storage.
     *
     * @throws Exception wrapping the cipher error, as before the cipher was shared
     */
    protected function decryptSecret(string $ciphertext): string
    {
        try {
            return (new SecretCipher())->decrypt($ciphertext);
        } catch (SecretCipherException $e) {
            throw new Exception($e->describeFor('TOTP secret', 'decryption'), 0, $e);
        }
    }

    // ── Recovery codes ───────────────────────────────────────────────────────

    /**
     * Generate a set of single-use recovery codes.
     *
     * @return array{raw: string[], hashed: string[]}
     *   'raw' = plaintext codes to show the user once
     *   'hashed' = bcrypt hashes to store in DB
     */
    protected function generateRecoveryCodes(): array
    {
        $raw = [];
        $hashed = [];
        /** @var \yii\base\Security $security */
        $security = \Yii::$app->security;
        for ($i = 0; $i < $this->recoveryCodeCount; $i++) {
            $code = $this->generateSingleRecoveryCode();
            $raw[] = $code;
            // Hash the normalized form (no dashes, uppercase) so verification works
            // regardless of how the user types the code
            $normalized = strtoupper(str_replace('-', '', $code));
            $hashed[] = $security->generatePasswordHash($normalized);
        }
        return ['raw' => $raw, 'hashed' => $hashed];
    }

    /**
     * Verify a recovery code against the stored hashes.
     * Returns the index of the matched code (for invalidation), or -1 if no match.
     *
     * @param string[] $hashedCodes
     */
    public function verifyRecoveryCode(#[\SensitiveParameter] string $code, array $hashedCodes): int
    {
        $code = strtoupper(str_replace('-', '', trim($code)));
        /** @var \yii\base\Security $security */
        $security = \Yii::$app->security;
        foreach ($hashedCodes as $i => $hash) {
            if ($security->validatePassword($code, $hash)) {
                return $i;
            }
        }
        return -1;
    }

    /**
     * Use a recovery code: verify it and remove it from the user's stored
     * codes. Returns true if the code was valid and consumed.
     *
     * The codes are read from the database and written back with one
     * conditional UPDATE that needs them unchanged, so of two requests with
     * the same code only one passes, and a request that used another code
     * meanwhile is not undone; after such a change the codes are read again,
     * at most RECOVERY_CODE_ATTEMPTS times.
     */
    public function useRecoveryCode(User $user, #[\SensitiveParameter] string $code): bool
    {
        for ($attempt = 0; $attempt < self::RECOVERY_CODE_ATTEMPTS; $attempt++) {
            $stored = $this->storedRecoveryCodesText($user);
            if ($stored === null) {
                return false;
            }
            $codes = $this->decodeRecoveryCodes($stored);
            $index = $this->verifyRecoveryCode($code, $codes);
            if ($index < 0) {
                return false;
            }
            array_splice($codes, $index, 1);
            $remaining = $codes !== [] ? (json_encode($codes) ?: null) : null;
            if (User::updateAll(['recovery_codes' => $remaining], ['id' => $user->id, 'recovery_codes' => $stored]) === 1) {
                $this->keep($user, ['recovery_codes' => $remaining]);
                return true;
            }
        }
        return false;
    }

    /**
     * Get the stored (hashed) recovery codes for a user.
     *
     * @return string[]
     */
    public function getStoredRecoveryCodes(User $user): array
    {
        if (empty($user->recovery_codes)) {
            return [];
        }
        return $this->decodeRecoveryCodes($user->recovery_codes);
    }

    /**
     * Count remaining recovery codes for a user.
     */
    public function remainingRecoveryCodeCount(User $user): int
    {
        return count($this->getStoredRecoveryCodes($user));
    }

    // ── Enable / Disable ─────────────────────────────────────────────────────

    /**
     * Enable TOTP for a user: encrypt and store the secret, store recovery
     * codes and the time step of the code that confirmed the setup
     * ($acceptedStep, so that this code cannot sign in; null: none, as the
     * E2E seed enables it). One conditional UPDATE does it only while TOTP is
     * off, so of two confirmations of one setup only one stores its recovery
     * codes.
     *
     * @return string[]|null Raw recovery codes to display once; null when TOTP was on already.
     */
    public function enable(User $user, #[\SensitiveParameter] string $plainSecret, ?int $acceptedStep = null): ?array
    {
        $recovery = $this->generateRecoveryCodes();
        $columns = [
            'totp_secret' => $this->encryptSecret($plainSecret),
            'totp_enabled' => true,
            'recovery_codes' => json_encode($recovery['hashed']) ?: null,
            'totp_last_used_step' => $acceptedStep,
        ];
        if (User::updateAll($columns, ['id' => $user->id, 'totp_enabled' => false]) !== 1) {
            return null;
        }
        $this->keep($user, $columns);

        return $recovery['raw'];
    }

    /**
     * Disable TOTP for a user: clear all TOTP fields, the time step of the
     * last code accepted too.
     */
    public function disable(User $user): void
    {
        $user->totp_secret = null;
        $user->totp_enabled = false;
        $user->recovery_codes = null;
        $user->totp_last_used_step = null;
        $user->save(false, ['totp_secret', 'totp_enabled', 'recovery_codes', 'totp_last_used_step']);
    }

    /**
     * Get the decrypted TOTP secret for a user.
     */
    public function getUserSecret(User $user): ?string
    {
        if (empty($user->totp_secret)) {
            return null;
        }
        return $this->decryptSecret($user->totp_secret);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * The model holds what a conditional UPDATE stored, as stored: a later
     * save() of it does not write it again.
     *
     * @param array<string, mixed> $columns
     */
    private function keep(User $user, array $columns): void
    {
        foreach ($columns as $name => $value) {
            $user->setAttribute($name, $value);
            $user->setOldAttribute($name, $value);
        }
    }

    /**
     * @return string[]
     */
    private function decodeRecoveryCodes(string $json): array
    {
        // A JSON list of hash strings, as this service stores them.
        /** @var string[]|null $codes */
        $codes = json_decode($json, true);
        return is_array($codes) ? $codes : [];
    }

    private function generateSingleRecoveryCode(): string
    {
        // 8-character uppercase alphanumeric, e.g. "A3F7-K9X2"
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no I/O/0/1 to avoid confusion
        $code = '';
        $bytes = random_bytes(8);
        for ($i = 0; $i < 8; $i++) {
            $code .= $chars[ord($bytes[$i]) % strlen($chars)];
        }
        return substr($code, 0, 4) . '-' . substr($code, 4, 4);
    }
}
