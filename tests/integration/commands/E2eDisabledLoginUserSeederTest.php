<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\E2eDisabledLoginUserSeeder;
use app\models\User;
use app\tests\integration\DbTestCase;
use yii\rbac\ManagerInterface;

/**
 * The account that users/disabled-login.spec.ts deactivates
 * (E2eDisabledLoginUserSeeder). Regression: the spec deactivated e2e-viewer,
 * which ended the session of the viewer project, as deactivation ends an
 * account's sessions; it deactivates this account instead, which every seed
 * restores.
 */
class E2eDisabledLoginUserSeederTest extends DbTestCase
{
    /** The fixture password of users/disabled-login.spec.ts; not a secret. */
    private const FIXTURE_PASSWORD = 'E2eDisabledLoginPass1!';

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = [];
    }

    public function testTheUserIsAnActiveViewerWithTheFixturePassword(): void
    {
        $this->seed();

        $user = $this->user();
        $this->assertSame(User::STATUS_ACTIVE, (int)$user->status);
        $this->assertFalse((bool)$user->is_superadmin);
        $this->assertTrue($user->validatePassword(self::FIXTURE_PASSWORD));
        $this->assertSame([E2eDisabledLoginUserSeeder::ROLE], array_keys($this->auth()->getRolesByUser((int)$user->id)));
        $this->assertSame(
            ["  Restored user '" . E2eDisabledLoginUserSeeder::USERNAME . "' (ID {$user->id}) with the role '" . E2eDisabledLoginUserSeeder::ROLE . "'.\n"],
            $this->log
        );
    }

    public function testSeedingAgainRestoresTheDeactivatedUser(): void
    {
        $this->seed();
        $user = $this->user();
        $user->status = User::STATUS_INACTIVE;
        $user->setPassword('Changed-by-a-spec-1!');
        $user->save(false);
        $auth = $this->auth();
        $operator = $auth->getRole('operator');
        $this->assertNotNull($operator);
        $auth->assign($operator, (int)$user->id);

        $this->seed();

        $restored = $this->user();
        $this->assertSame((int)$user->id, (int)$restored->id);
        $this->assertSame(1, (int)User::find()->where(['username' => E2eDisabledLoginUserSeeder::USERNAME])->count());
        $this->assertSame(User::STATUS_ACTIVE, (int)$restored->status);
        $this->assertTrue($restored->validatePassword(self::FIXTURE_PASSWORD));
        $this->assertSame([E2eDisabledLoginUserSeeder::ROLE], array_keys($auth->getRolesByUser((int)$restored->id)));
    }

    public function testAUserThatCannotBeSavedIsReportedAndGetsNoRole(): void
    {
        // The e-mail address is taken by another user.
        $other = $this->createUser('other');
        $other->email = E2eDisabledLoginUserSeeder::USERNAME . '@example.com';
        $other->save(false);

        $this->seed();

        $this->assertNull(User::findOne(['username' => E2eDisabledLoginUserSeeder::USERNAME]));
        $this->assertCount(1, $this->log);
        $this->assertStringStartsWith("  Failed to restore user '" . E2eDisabledLoginUserSeeder::USERNAME . "': ", $this->log[0]);
        $this->assertStringNotContainsString(self::FIXTURE_PASSWORD, $this->log[0]);
    }

    public function testWithoutTheViewerRoleNoUserIsMade(): void
    {
        $auth = $this->auth();
        $viewer = $auth->getRole(E2eDisabledLoginUserSeeder::ROLE);
        $this->assertNotNull($viewer);
        $auth->remove($viewer);

        $this->seed();

        $this->assertNull(User::findOne(['username' => E2eDisabledLoginUserSeeder::USERNAME]));
        $this->assertSame(
            ["  Role '" . E2eDisabledLoginUserSeeder::ROLE . "' is missing: user '" . E2eDisabledLoginUserSeeder::USERNAME . "' not restored.\n"],
            $this->log
        );
    }

    private function seed(): void
    {
        (new E2eDisabledLoginUserSeeder(function (string $msg): void {
            $this->log[] = $msg;
        }))->seed();
    }

    private function user(): User
    {
        $user = User::findOne(['username' => E2eDisabledLoginUserSeeder::USERNAME]);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    private function auth(): ManagerInterface
    {
        $auth = \Yii::$app->authManager;
        $this->assertInstanceOf(ManagerInterface::class, $auth);

        return $auth;
    }
}
