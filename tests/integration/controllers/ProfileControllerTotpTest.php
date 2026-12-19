<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\controllers\ProfileController;
use app\models\User;
use app\services\TotpRateLimiter;
use app\tests\integration\RestoresComponents;
use app\tests\unit\services\TestableTotpService;
use OTPHP\TOTP;

/**
 * The setup and the disabling of TOTP in the profile, with the codes used
 * once (RFC 6238 section 5.2): enabling stores the time step of the code
 * that confirmed it, and a confirmation that comes after another request
 * enabled TOTP meanwhile shows no second set of recovery codes.
 */
class ProfileControllerTotpTest extends WebControllerTestCase
{
    use RestoresComponents;

    private TestableTotpService $totp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->totp = new TestableTotpService();
        $this->totp->rateLimiter = new TotpRateLimiter();
        $this->totp->now = 1700000015;
        $this->swapComponent('totpService', $this->totp);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        parent::tearDown();
    }

    public function testEnablingStoresTheStepOfTheCodeAndShowsTheRecoveryCodes(): void
    {
        $user = $this->createUser('profile_totp_enable');
        $this->loginAs($user);
        $secret = $this->totp->generateSecret();
        $this->session()->set('totp_setup_secret', $secret);
        $this->setPost(['TotpSetupForm' => ['code' => TOTP::createFromSecret($secret)->at(1700000015)]]);

        $controller = $this->makeController();
        $controller->actionEnableTotp();

        $this->assertSame('recovery-codes', $controller->rendered);
        $this->assertCount(10, (array)($controller->params['recoveryCodes'] ?? null));
        $this->assertNull($this->session()->get('totp_setup_secret'));
        $stored = User::findOne($user->id);
        $this->assertNotNull($stored);
        $this->assertTrue((bool)$stored->totp_enabled);
        $this->assertSame(intdiv(1700000015, 30), $stored->totp_last_used_step);
    }

    public function testAConfirmationAfterAnotherRequestEnabledTotpShowsNoRecoveryCodes(): void
    {
        $user = $this->createUser('profile_totp_twice');
        $this->loginAs($user);
        $secret = $this->totp->generateSecret();
        $this->session()->set('totp_setup_secret', $secret);
        // The other request of the same setup, with the same secret and code.
        $other = User::findOne($user->id);
        $this->assertNotNull($other);
        $this->assertIsArray($this->totp->enable($other, $secret, intdiv(1700000015, 30)));
        $before = User::findOne($user->id);
        $this->assertNotNull($before);
        $this->setPost(['TotpSetupForm' => ['code' => TOTP::createFromSecret($secret)->at(1700000015)]]);

        $controller = $this->makeController();
        $controller->actionEnableTotp();

        $this->assertNull($controller->rendered, 'no recovery codes page');
        $this->assertSame(['security'], $controller->redirectedTo);
        $this->assertSame(ProfileController::TOTP_ALREADY_ENABLED, $this->session()->getFlash('info'));
        $this->assertNull($this->session()->get('totp_setup_secret'));
        $after = User::findOne($user->id);
        $this->assertNotNull($after);
        $this->assertSame($before->recovery_codes, $after->recovery_codes, 'the codes the other request showed stay');
    }

    public function testTheSetupPageOfAnEnabledAccountSaysSo(): void
    {
        $user = $this->createUser('profile_totp_setup_on');
        $this->totp->enable($user, $this->totp->generateSecret());
        $this->loginAs($user);

        $controller = $this->makeController();
        $controller->actionSetupTotp();

        $this->assertSame(['security'], $controller->redirectedTo);
        $this->assertSame(ProfileController::TOTP_ALREADY_ENABLED, $this->session()->getFlash('info'));
    }

    public function testDisablingRefusesTheCodeThatConfirmedTheSetup(): void
    {
        $user = $this->createUser('profile_totp_disable');
        $secret = $this->totp->generateSecret();
        $code = TOTP::createFromSecret($secret)->at(1700000015);
        $this->totp->enable($user, $secret, intdiv(1700000015, 30));
        $this->loginAs($user);
        $this->setPost(['TotpDisableForm' => ['code' => $code]]);

        $controller = $this->makeController();
        $controller->actionDisableTotp();

        $this->assertSame('disable-totp', $controller->rendered);
        $stored = User::findOne($user->id);
        $this->assertNotNull($stored);
        $this->assertTrue((bool)$stored->totp_enabled, 'TOTP stays on');

        // The code of the next step disables it and forgets the step.
        $this->totp->now = 1700000045;
        $this->setPost(['TotpDisableForm' => ['code' => TOTP::createFromSecret($secret)->at(1700000045)]]);
        $controller = $this->makeController();
        $controller->actionDisableTotp();

        $this->assertSame(['security'], $controller->redirectedTo);
        $stored->refresh();
        $this->assertFalse((bool)$stored->totp_enabled);
        $this->assertNull($stored->totp_last_used_step);
    }

    private function session(): \yii\web\Session
    {
        /** @var \yii\web\Session $session */
        $session = \Yii::$app->session;

        return $session;
    }

    /**
     * @return ProfileController&object{rendered: string|null, params: array<string, mixed>, redirectedTo: mixed}
     */
    private function makeController(): ProfileController
    {
        return new class ('profile', \Yii::$app) extends ProfileController {
            public ?string $rendered = null;

            /** @var array<string, mixed> */
            public array $params = [];

            public mixed $redirectedTo = null;

            /** @param array<string, mixed> $params */
            public function render($view, $params = []): string
            {
                $this->rendered = $view;
                $this->params = $params;
                return 'rendered';
            }

            /** @param string|array<int|string, mixed> $url */
            public function redirect($url, $statusCode = 302): \yii\web\Response
            {
                $this->redirectedTo = $url;
                $r = new \yii\web\Response();
                $r->content = 'redirected';
                return $r;
            }
        };
    }
}
