<?php

declare(strict_types=1);

namespace app\tests\integration\services;

use app\models\User;
use app\services\TotpRateLimiter;
use app\services\TotpService;
use app\tests\integration\DbTestCase;
use app\tests\unit\services\TestableTotpService;
use OTPHP\TOTP;

class TotpServiceTest extends DbTestCase
{
    private function service(): TotpService
    {
        $s = new TotpService();
        $s->rateLimiter = new TotpRateLimiter();
        return $s;
    }

    public function testEnableStoresEncryptedSecretAndRecoveryCodes(): void
    {
        $user = $this->createUser('totp_enable');
        $secret = $this->service()->generateSecret();

        $rawCodes = $this->service()->enable($user, $secret);

        $user->refresh();
        $this->assertTrue((bool)$user->totp_enabled);
        $this->assertNotNull($user->totp_secret);
        $this->assertNotSame($secret, $user->totp_secret);
        $this->assertNotNull($user->recovery_codes);
        $this->assertCount(10, $rawCodes);
    }

    public function testDisableClearsAllTotpFields(): void
    {
        $user = $this->createUser('totp_disable');
        $secret = $this->service()->generateSecret();
        $this->service()->enable($user, $secret);

        $this->service()->disable($user);

        $user->refresh();
        $this->assertFalse((bool)$user->totp_enabled);
        $this->assertNull($user->totp_secret);
        $this->assertNull($user->recovery_codes);
        $this->assertNull($user->totp_last_used_step, 'the step of the last code goes too');
    }

    public function testGetUserSecretDecryptsCorrectly(): void
    {
        $user = $this->createUser('totp_secret');
        $secret = $this->service()->generateSecret();
        $this->service()->enable($user, $secret);

        $user->refresh();
        $decrypted = $this->service()->getUserSecret($user);

        $this->assertSame($secret, $decrypted);
    }

    public function testGetUserSecretReturnsNullWhenNotEnabled(): void
    {
        $user = $this->createUser('totp_none');

        $result = $this->service()->getUserSecret($user);

        $this->assertNull($result);
    }

    public function testRecoveryCodeRoundTrip(): void
    {
        $user = $this->createUser('totp_recovery');
        $secret = $this->service()->generateSecret();
        $rawCodes = $this->service()->enable($user, $secret);

        $user->refresh();
        $this->assertSame(10, $this->service()->remainingRecoveryCodeCount($user));

        // Use the first recovery code
        $used = $this->service()->useRecoveryCode($user, $rawCodes[0]);
        $this->assertTrue($used);

        $user->refresh();
        $this->assertSame(9, $this->service()->remainingRecoveryCodeCount($user));

        // Same code should not work again
        $usedAgain = $this->service()->useRecoveryCode($user, $rawCodes[0]);
        $this->assertFalse($usedAgain);
    }

    public function testInvalidRecoveryCodeReturnsFalse(): void
    {
        $user = $this->createUser('totp_invalid');
        $secret = $this->service()->generateSecret();
        $this->service()->enable($user, $secret);

        $user->refresh();
        $result = $this->service()->useRecoveryCode($user, 'XXXX-XXXX');
        $this->assertFalse($result);
    }

    public function testEnableStoresTheStepOfTheConfirmingCode(): void
    {
        $user = $this->createUser('totp_enable_step');

        $this->assertIsArray($this->service()->enable($user, $this->service()->generateSecret(), 56666667));

        $this->assertSame(56666667, $user->totp_last_used_step, 'the model holds it as stored');
        $this->assertSame([], $user->getDirtyAttributes(), 'and a later save() does not write it again');
        $user->refresh();
        $this->assertSame(56666667, $user->totp_last_used_step);
    }

    public function testEnableWithoutAStepStoresNone(): void
    {
        $user = $this->createUser('totp_enable_nostep');

        $this->service()->enable($user, $this->service()->generateSecret());

        $user->refresh();
        $this->assertNull($user->totp_last_used_step);
    }

    /**
     * Two confirmations of one setup: only the first stores its secret,
     * step and recovery codes; the second gets null and changes nothing.
     */
    public function testEnableChangesNothingWhileTotpIsOn(): void
    {
        $user = $this->createUser('totp_enable_twice');
        $secret = $this->service()->generateSecret();
        $first = $this->service()->enable($user, $secret, 100);
        $this->assertIsArray($first);
        $stored = User::findOne($user->id);
        $this->assertNotNull($stored);

        $stale = User::findOne($user->id);
        $this->assertNotNull($stale);
        $this->assertNull($this->service()->enable($stale, $this->service()->generateSecret(), 200));

        $user->refresh();
        $this->assertSame($stored->totp_secret, $user->totp_secret);
        $this->assertSame($stored->recovery_codes, $user->recovery_codes);
        $this->assertSame(100, $user->totp_last_used_step);
    }

    public function testAcceptCodeRefusesAUserWithoutTotp(): void
    {
        $service = new TestableTotpService();
        $service->now = 1700000015;
        $user = $this->createUser('totp_accept_none');

        $this->assertFalse($service->acceptCode($user, TOTP::createFromSecret($service->generateSecret())->at(1700000015)));
    }

    public function testAcceptCodeStoresTheStepOnTheModelAsStored(): void
    {
        $service = new TestableTotpService();
        $service->now = 1700000015;
        $user = $this->createUser('totp_accept_model');
        $secret = $service->generateSecret();
        $service->enable($user, $secret);
        $user->refresh();

        $this->assertTrue($service->acceptCode($user, TOTP::createFromSecret($secret)->at(1700000015)));
        $this->assertSame(intdiv(1700000015, 30), $user->totp_last_used_step);
        $this->assertSame([], $user->getDirtyAttributes());
    }

    public function testAcceptCodeRefusesAUserWhoseTotpWasDisabledMeanwhile(): void
    {
        $service = new TestableTotpService();
        $service->now = 1700000015;
        $user = $this->createUser('totp_accept_disabled');
        $secret = $service->generateSecret();
        $service->enable($user, $secret);
        $user->refresh();
        // Another request turns TOTP off but leaves the secret (as an old release could).
        User::updateAll(['totp_enabled' => false], ['id' => $user->id]);

        $this->assertFalse($service->acceptCode($user, TOTP::createFromSecret($secret)->at(1700000015)));
    }

    /**
     * Codes that another request keeps changing: useRecoveryCode() reads them
     * again RECOVERY_CODE_ATTEMPTS times, then refuses rather than overwrite
     * what the other request stored.
     */
    public function testUseRecoveryCodeGivesUpWhenTheCodesKeepChanging(): void
    {
        $user = $this->createUser('totp_recovery_changing');
        $rawCodes = $this->service()->enable($user, $this->service()->generateSecret());
        $this->assertIsArray($rawCodes);
        $user->refresh();
        $stored = (string)$user->recovery_codes;

        $service = new class ($stored) extends TotpService {
            public int $reads = 0;

            public function __construct(private string $changedMeanwhile)
            {
                parent::__construct();
            }

            protected function storedRecoveryCodesText(User $user): ?string
            {
                $this->reads++;
                // The codes as read differ from what the UPDATE then finds.
                return ' ' . $this->changedMeanwhile;
            }
        };

        $this->assertFalse($service->useRecoveryCode($user, $rawCodes[0]));
        $this->assertSame(TotpService::RECOVERY_CODE_ATTEMPTS, $service->reads);
        $user->refresh();
        $this->assertSame($stored, $user->recovery_codes, 'nothing overwritten');
    }

    public function testUseRecoveryCodeRefusesAUserWithoutCodes(): void
    {
        $user = $this->createUser('totp_recovery_none');

        $this->assertFalse($this->service()->useRecoveryCode($user, 'ABCD-EFGH'));
    }
}
