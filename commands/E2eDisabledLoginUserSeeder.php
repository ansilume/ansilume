<?php

declare(strict_types=1);

namespace app\commands;

use app\models\User;
use yii\rbac\ManagerInterface;

/**
 * The account that tests/e2e/tests/users/disabled-login.spec.ts deactivates.
 * Deactivating an account ends its sessions (DeactivationRevokesAccessBehavior),
 * so the spec must not deactivate e2e-viewer, whose session the viewer project
 * signed in once at its start and uses after it.
 *
 * Restored on every seed: active, with the fixture password of the spec and
 * the viewer role only. Teardown removes it (users named e2e-*).
 */
final class E2eDisabledLoginUserSeeder
{
    public const USERNAME = 'e2e-disabled-login';
    public const ROLE = 'viewer';

    /** @var callable(string): void */
    private $logger;

    /**
     * @param callable(string): void $logger
     */
    public function __construct(callable $logger)
    {
        $this->logger = $logger;
    }

    public function seed(): void
    {
        /** @var ManagerInterface $auth */
        $auth = \Yii::$app->authManager;
        $role = $auth->getRole(self::ROLE);
        if ($role === null) {
            ($this->logger)("  Role '" . self::ROLE . "' is missing: user '" . self::USERNAME . "' not restored.\n");
            return;
        }

        $user = User::findOne(['username' => self::USERNAME]) ?? new User();
        $user->username = self::USERNAME;
        $user->email = self::USERNAME . '@example.com';
        $user->status = User::STATUS_ACTIVE;
        $user->is_superadmin = false;
        $user->setPassword('E2eDisabledLoginPass1!');
        if ($user->isNewRecord) {
            $user->generateAuthKey();
        }
        if (!$user->save()) {
            ($this->logger)("  Failed to restore user '" . self::USERNAME . "': " . json_encode($user->errors) . "\n");
            return;
        }
        $auth->revokeAll((int)$user->id);
        $auth->assign($role, (int)$user->id);

        ($this->logger)("  Restored user '" . self::USERNAME . "' (ID {$user->id}) with the role '" . self::ROLE . "'.\n");
    }
}
