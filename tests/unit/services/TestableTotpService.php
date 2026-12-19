<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\services\TotpService;

/**
 * Testable subclass that exposes protected methods for unit testing, and
 * whose clock a test sets ($now), so that the time step of a code is known.
 */
class TestableTotpService extends TotpService
{
    /** The Unix time the service takes as now; null: the real clock. */
    public ?int $now = null;

    public function encryptSecret(#[\SensitiveParameter] string $plainSecret): string
    {
        return parent::encryptSecret($plainSecret);
    }

    public function decryptSecret(string $ciphertext): string
    {
        return parent::decryptSecret($ciphertext);
    }

    public function generateRecoveryCodes(): array
    {
        return parent::generateRecoveryCodes();
    }

    protected function currentTimestamp(): int
    {
        return $this->now ?? parent::currentTimestamp();
    }
}
