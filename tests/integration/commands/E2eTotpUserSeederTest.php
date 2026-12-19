<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\E2eTotpUserSeeder;
use app\models\User;
use app\services\TotpService;
use app\tests\integration\DbTestCase;
use app\tests\unit\services\TestableTotpService;
use OTPHP\TOTP;

/**
 * The TOTP user of site/totp-login.spec.ts (E2eTotpUserSeeder): every seed
 * leaves it with TOTP on, the fixture secret and no time step of a code it
 * accepted, so that the spec's code of the current step signs in after a new
 * seed. The rollback removes the user.
 *
 * Regression: a code signs in once (TotpService::acceptCode() stores its
 * step), and enable() works only while TOTP is off. A seed that only
 * enabled TOTP changed nothing for a user that had it on, so the step of the
 * last E2E sign-in stayed and the spec's code of that step was refused; the
 * seed disables TOTP first, which forgets the step.
 */
class E2eTotpUserSeederTest extends DbTestCase
{
    /** The prefix of these seeds: their own user, not the e2e- one of the suite. */
    private const PREFIX = 'seedtest-';

    /** The fixture password of tests/e2e/tests/site/totp-login.spec.ts; not a secret. */
    private const FIXTURE_PASSWORD = 'E2eTotpPass1!';

    /** A time whose step the codes of these tests are of. */
    private const NOW = 1700000015;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = [];
    }

    public function testTheSeedCreatesAViewerWithTotpOnTheFixtureSecretAndNoStep(): void
    {
        $this->seed();

        $user = $this->user();
        $this->assertSame(User::STATUS_ACTIVE, (int)$user->status);
        $this->assertFalse((bool)$user->is_superadmin);
        $this->assertTrue($user->validatePassword(self::FIXTURE_PASSWORD));
        $this->assertTrue((bool)$user->totp_enabled);
        $this->assertSame(E2eTotpUserSeeder::TOTP_SECRET, $this->totp()->getUserSecret($user));
        $this->assertNull($user->totp_last_used_step);
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);
        $this->assertNotNull($auth->getAssignment('viewer', (int)$user->id), 'the seed gives the user the viewer role');
        $this->assertSame(["  Created TOTP user '" . self::PREFIX . "totp' (ID {$user->id}).\n"], $this->log);
    }

    /**
     * regression: a re-seed kept the step of the last sign-in, and the
     * spec's code of that step was refused.
     */
    public function testSeedingAgainForgetsTheStepOfTheLastSignIn(): void
    {
        $this->seed();
        $code = TOTP::createFromSecret(E2eTotpUserSeeder::TOTP_SECRET)->at(self::NOW);
        $this->assertTrue($this->clock()->acceptCode($this->user(), $code), 'the first sign-in takes the code');
        $this->assertFalse($this->clock()->acceptCode($this->user(), $code), 'a code signs in once');
        $this->log = [];

        $this->seed();

        $user = $this->user();
        $this->assertNull($user->totp_last_used_step, 'the seed forgets the step');
        $this->assertTrue((bool)$user->totp_enabled);
        $this->assertSame(E2eTotpUserSeeder::TOTP_SECRET, $this->totp()->getUserSecret($user));
        $this->assertTrue(
            $this->clock()->acceptCode($user, $code),
            'the code of the same step signs in after a new seed'
        );
        $this->assertSame(["  TOTP user '" . self::PREFIX . "totp' already exists (ID {$user->id}).\n"], $this->log);
    }

    public function testSeedingAgainEnablesTotpThatASpecDisabled(): void
    {
        $this->seed();
        $this->totp()->disable($this->user());
        $this->assertFalse((bool)$this->user()->totp_enabled);

        $this->seed();

        $user = $this->user();
        $this->assertTrue((bool)$user->totp_enabled);
        $this->assertSame(E2eTotpUserSeeder::TOTP_SECRET, $this->totp()->getUserSecret($user));
        $this->assertNull($user->totp_last_used_step);
    }

    private function seed(): void
    {
        (new E2eTotpUserSeeder(function (string $line): void {
            $this->log[] = $line;
        }))->seed(self::PREFIX);
    }

    private function user(): User
    {
        $user = User::findOne(['username' => self::PREFIX . 'totp']);
        $this->assertNotNull($user, 'the seed created the TOTP user');

        return $user;
    }

    private function totp(): TotpService
    {
        /** @var TotpService $totp */
        $totp = \Yii::$app->get('totpService');

        return $totp;
    }

    /** A TOTP service whose now is NOW, so that the step of the code is known. */
    private function clock(): TestableTotpService
    {
        $service = new TestableTotpService();
        $service->now = self::NOW;

        return $service;
    }
}
