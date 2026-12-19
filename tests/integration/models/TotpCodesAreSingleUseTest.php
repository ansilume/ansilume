<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\TotpDisableForm;
use app\models\TotpSetupForm;
use app\models\TotpVerifyForm;
use app\models\User;
use app\services\TotpRateLimiter;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;
use app\tests\unit\services\TestableTotpService;
use OTPHP\TOTP;

/**
 * Regression: a TOTP code was accepted again within its time window (its
 * time step and the tolerance around it), so a code read over the shoulder
 * or relayed by a phishing proxy signed in a second time. RFC 6238 section
 * 5.2: the verifier must not accept the second attempt of an OTP after the
 * first was validated. A code is accepted only for a time step later than
 * the last one the user's account accepted (user.totp_last_used_step), with
 * one conditional UPDATE, so that two requests with the same code cannot
 * both pass: on the sign-in, on the setup's confirmation and on disabling.
 * A recovery code is consumed with a conditional UPDATE too.
 *
 * Each form is built on a User of its own, read from the database, as each
 * request reads it; two forms built before either validates are two
 * concurrent requests.
 */
class TotpCodesAreSingleUseTest extends DbTestCase
{
    use RestoresComponents;

    private const PERIOD = 30;

    private TestableTotpService $totp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->totp = new TestableTotpService();
        $this->totp->rateLimiter = new TotpRateLimiter();
        $this->totp->now = time();
        $this->swapComponent('totpService', $this->totp);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        parent::tearDown();
    }

    public function testTheSignInRefusesTheSameCodeASecondTime(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());

        $this->assertTrue($this->signIn($user, $code)->validate(), 'the first use signs in');

        $replay = $this->signIn($user, $code);
        $this->assertFalse($replay->validate(), 'the same code does not sign in again');
        // The error of a wrong code, and it counts as a failed attempt.
        $this->assertSame(sprintf(TotpVerifyForm::INVALID_CODE, 4), $replay->getFirstError('code'));
    }

    public function testAReplayCountsTowardTheLockout(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());
        $this->assertTrue($this->signIn($user, $code)->validate());

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->signIn($user, $code)->validate());
        }

        $this->assertTrue($this->totp->rateLimiter->isLockedOut($user->id));
        $this->totp->now = $this->now() + self::PERIOD;
        $locked = $this->signIn($user, $this->codeAt($secret, $this->now()));
        $this->assertFalse($locked->validate(), 'locked out: not even the next code');
        $this->assertSame(TotpVerifyForm::TOO_MANY_ATTEMPTS, $locked->getFirstError('code'));
        $this->totp->rateLimiter->clearRateLimit($user->id);
    }

    public function testACodeOfAnOlderStepIsRefusedAfterANewerOneSignedIn(): void
    {
        [$user, $secret] = $this->enabledUser();
        // At the start of a step the code of the step before is still in the window.
        $boundary = (intdiv($this->now(), self::PERIOD) + 1) * self::PERIOD;
        $this->totp->now = $boundary;
        $older = $this->codeAt($secret, $boundary - 1);
        $newer = $this->codeAt($secret, $boundary);
        $this->assertNotSame($older, $newer);

        $this->assertTrue($this->signIn($user, $newer)->validate(), 'the code of the current step');
        $this->assertFalse($this->signIn($user, $older)->validate(), 'the code of the step before, now older than the last one used');
    }

    public function testTheCodeOfTheStepBeforeSignsInWhileNoLaterOneWasUsed(): void
    {
        [$user, $secret] = $this->enabledUser();
        $boundary = (intdiv($this->now(), self::PERIOD) + 1) * self::PERIOD;
        $this->totp->now = $boundary;

        $this->assertTrue($this->signIn($user, $this->codeAt($secret, $boundary - 1))->validate(), 'the step before, within the tolerance');
        $this->assertSame(intdiv($boundary, self::PERIOD) - 1, $this->storedStep($user));
        $this->assertTrue($this->signIn($user, $this->codeAt($secret, $boundary))->validate(), 'then the current step');
        $this->assertSame(intdiv($boundary, self::PERIOD), $this->storedStep($user));
    }

    public function testTheCodeOfTheNextStepSignsIn(): void
    {
        [$user, $secret] = $this->enabledUser();
        $first = $this->codeAt($secret, $this->now());
        $this->assertTrue($this->signIn($user, $first)->validate());
        $this->assertSame(intdiv($this->now(), self::PERIOD), $this->storedStep($user));

        $this->totp->now = $this->now() + self::PERIOD;
        $this->assertTrue($this->signIn($user, $this->codeAt($secret, $this->now()))->validate(), 'a new step, a new code');
        $this->assertSame(intdiv($this->now(), self::PERIOD), $this->storedStep($user));
    }

    public function testTwoConcurrentSignInsWithTheSameCodeLetExactlyOnePass(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());
        // Both requests read the user before either accepted the code.
        $first = $this->signIn($user, $code);
        $second = $this->signIn($user, $code);

        $this->assertTrue($first->validate());
        $this->assertFalse($second->validate(), 'the conditional update refuses the second');
        $this->assertSame(sprintf(TotpVerifyForm::INVALID_CODE, 4), $second->getFirstError('code'));
    }

    public function testACodeOfASecretThatChangedMeanwhileIsRefused(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());
        $stale = $this->signIn($user, $code);

        // Another request disables TOTP and enables it with another secret.
        $fresh = $this->reload($user);
        $this->totp->disable($fresh);
        $this->assertNotNull($this->totp->enable($fresh, $this->totp->generateSecret()));

        $this->assertFalse($stale->validate(), 'the code of the old secret');
        $this->assertNull($this->storedStep($user));
    }

    public function testTheSetupStoresTheStepOfItsCodeSoThatTheCodeCannotSignIn(): void
    {
        $user = $this->createUser('totp_setup');
        $secret = $this->totp->generateSecret();
        $code = $this->codeAt($secret, $this->now());

        $setup = new TotpSetupForm($this->reload($user), $secret, ['code' => $code]);
        $this->assertTrue($setup->validate());
        $this->assertCount(10, (array)$setup->enable());
        $this->assertSame(intdiv($this->now(), self::PERIOD), $this->storedStep($user));

        $this->assertFalse($this->signIn($user, $code)->validate(), 'the code of the setup does not sign in');
        $this->totp->now = $this->now() + self::PERIOD;
        $this->assertTrue($this->signIn($user, $this->codeAt($secret, $this->now()))->validate(), 'the next one does');
    }

    public function testTwoConcurrentSetupConfirmationsEnableOnce(): void
    {
        $user = $this->createUser('totp_setup_twice');
        $secret = $this->totp->generateSecret();
        $code = $this->codeAt($secret, $this->now());
        $first = new TotpSetupForm($this->reload($user), $secret, ['code' => $code]);
        $second = new TotpSetupForm($this->reload($user), $secret, ['code' => $code]);
        $this->assertTrue($first->validate());
        $this->assertTrue($second->validate(), 'the setup secret is not stored yet: both codes check out');

        $shown = $first->enable();
        $this->assertIsArray($shown);
        $this->assertNull($second->enable(), 'TOTP is on already: no second set of recovery codes');

        // The recovery codes the first request showed are the ones stored.
        $stored = $this->reload($user);
        $this->assertTrue($this->totp->useRecoveryCode($stored, $shown[0]));
    }

    public function testTheSetupFormNeedsAValidatedCodeBeforeItEnables(): void
    {
        $user = $this->createUser('totp_setup_unvalidated');
        $setup = new TotpSetupForm($this->reload($user), $this->totp->generateSecret(), ['code' => '123456']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(TotpSetupForm::NOT_VALIDATED);
        $setup->enable();
    }

    public function testTheSetupRefusesAWrongCode(): void
    {
        $user = $this->createUser('totp_setup_wrong');
        $secret = $this->totp->generateSecret();
        $wrong = $this->codeAt($secret, $this->now()) === '000000' ? '111111' : '000000';

        $setup = new TotpSetupForm($this->reload($user), $secret, ['code' => $wrong]);
        $this->assertFalse($setup->validate());
        $this->assertSame(TotpSetupForm::INVALID_CODE, $setup->getFirstError('code'));
    }

    public function testDisablingRefusesACodeThatSignedIn(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());
        $this->assertTrue($this->signIn($user, $code)->validate());

        $disable = new TotpDisableForm($this->reload($user), ['code' => $code]);
        $this->assertFalse($disable->validate(), 'the code of the sign-in does not disable TOTP');
        $this->assertSame(TotpDisableForm::INVALID_CODE, $disable->getFirstError('code'));
    }

    public function testDisablingRefusesTheSameCodeASecondTime(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());
        $first = new TotpDisableForm($this->reload($user), ['code' => $code]);
        $second = new TotpDisableForm($this->reload($user), ['code' => $code]);

        $this->assertTrue($first->validate());
        $this->assertFalse($second->validate());
    }

    public function testDisablingResetsTheStepAndEnablingAgainTakesTheStepOfItsCode(): void
    {
        [$user, $secret] = $this->enabledUser();
        $this->assertTrue($this->signIn($user, $this->codeAt($secret, $this->now()))->validate());

        $this->totp->now = $this->now() + self::PERIOD;
        $disable = new TotpDisableForm($this->reload($user), ['code' => $this->codeAt($secret, $this->now())]);
        $this->assertTrue($disable->validate());
        $disable->disable();
        $this->assertNull($this->storedStep($user), 'disabling forgets the step');

        // Enabled again in the same step, with a new secret: its code counts.
        $newSecret = $this->totp->generateSecret();
        $code = $this->codeAt($newSecret, $this->now());
        $setup = new TotpSetupForm($this->reload($user), $newSecret, ['code' => $code]);
        $this->assertTrue($setup->validate());
        $this->assertIsArray($setup->enable());
        $this->assertSame(intdiv($this->now(), self::PERIOD), $this->storedStep($user));
        $this->assertFalse($this->signIn($user, $code)->validate(), 'and is used up');
    }

    public function testARecoveryCodeDisablesTotp(): void
    {
        $user = $this->createUser('totp_disable_recovery');
        $codes = $this->totp->enable($user, $this->totp->generateSecret());
        $this->assertIsArray($codes);

        $disable = new TotpDisableForm($this->reload($user), ['code' => $codes[2]]);
        $this->assertTrue($disable->validate());
    }

    public function testDisablingNeedsTotpToBeConfigured(): void
    {
        $user = $this->createUser('totp_disable_none');

        $disable = new TotpDisableForm($this->reload($user), ['code' => '123456']);
        $this->assertFalse($disable->validate());
        $this->assertSame(TotpDisableForm::NOT_CONFIGURED, $disable->getFirstError('code'));
    }

    /**
     * A code the format rules refuse is checked no further: it uses up no
     * step and counts as no attempt.
     */
    public function testACodeOfTheWrongFormatUsesUpNothing(): void
    {
        [$user, $secret] = $this->enabledUser();
        $code = $this->codeAt($secret, $this->now());

        $verify = new TotpVerifyForm($this->reload($user), ['code' => '']);
        $this->assertFalse($verify->validate());
        $disable = new TotpDisableForm($this->reload($user), ['code' => str_repeat('1', 13)]);
        $this->assertFalse($disable->validate());
        $setup = new TotpSetupForm($this->reload($user), $secret, ['code' => substr($code, 0, 5)]);
        $this->assertFalse($setup->validate());

        $this->assertNull($this->storedStep($user));
        $this->assertFalse($this->totp->rateLimiter->isLockedOut($user->id));
        $this->assertTrue($this->signIn($user, $code)->validate(), 'the code is still unused');
    }

    public function testTheSignInNeedsTotpToBeConfigured(): void
    {
        $user = $this->createUser('totp_verify_none');

        $form = new TotpVerifyForm($this->reload($user), ['code' => '123456']);
        $this->assertFalse($form->validate());
        $this->assertSame(TotpVerifyForm::NOT_CONFIGURED, $form->getFirstError('code'));
    }

    public function testTwoConcurrentSignInsWithTheSameRecoveryCodeLetExactlyOnePass(): void
    {
        $user = $this->createUser('totp_recovery_race');
        $codes = $this->totp->enable($user, $this->totp->generateSecret());
        $this->assertIsArray($codes);
        $first = $this->signIn($user, $codes[4]);
        $second = $this->signIn($user, $codes[4]);

        $this->assertTrue($first->validate());
        $this->assertTrue($first->usedRecoveryCode());
        $this->assertFalse($second->validate(), 'the recovery code is used up');
        $this->assertFalse($second->usedRecoveryCode());
        $this->assertSame(9, $this->totp->remainingRecoveryCodeCount($this->reload($user)));
    }

    public function testTwoConcurrentSignInsWithDifferentRecoveryCodesBothPass(): void
    {
        $user = $this->createUser('totp_recovery_two');
        $codes = $this->totp->enable($user, $this->totp->generateSecret());
        $this->assertIsArray($codes);
        $first = $this->signIn($user, $codes[1]);
        $second = $this->signIn($user, $codes[6]);

        $this->assertTrue($first->validate());
        $this->assertTrue($second->validate(), 'the second reads the codes again after the first changed them');
        $remaining = $this->reload($user);
        $this->assertSame(8, $this->totp->remainingRecoveryCodeCount($remaining));
        $this->assertFalse($this->totp->useRecoveryCode($remaining, $codes[1]));
        $this->assertFalse($this->totp->useRecoveryCode($remaining, $codes[6]));
    }

    public function testTheLastRecoveryCodeLeavesNone(): void
    {
        $this->totp->recoveryCodeCount = 1;
        $user = $this->createUser('totp_recovery_last');
        $codes = $this->totp->enable($user, $this->totp->generateSecret());
        $this->assertIsArray($codes);

        $this->assertTrue($this->totp->useRecoveryCode($this->reload($user), $codes[0]));
        $this->assertNull($this->reload($user)->recovery_codes);
        $this->assertFalse($this->totp->useRecoveryCode($this->reload($user), $codes[0]));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * @return array{0: User, 1: string}
     */
    private function enabledUser(): array
    {
        $user = $this->createUser('totp_single_use');
        $secret = $this->totp->generateSecret();
        $this->totp->enable($user, $secret);

        return [$this->reload($user), $secret];
    }

    private function signIn(User $user, string $code): TotpVerifyForm
    {
        return new TotpVerifyForm($this->reload($user), ['code' => $code]);
    }

    private function reload(User $user): User
    {
        $fresh = User::findOne($user->id);
        $this->assertNotNull($fresh);

        return $fresh;
    }

    private function storedStep(User $user): ?int
    {
        $step = User::find()->select('totp_last_used_step')->where(['id' => $user->id])->scalar();

        return $step === null ? null : (int)$step;
    }

    private function codeAt(string $secret, int $timestamp): string
    {
        return TOTP::createFromSecret($secret)->at($timestamp);
    }

    private function now(): int
    {
        return (int)$this->totp->now;
    }
}
