<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\rbac\ManagerInterface;
use yii\rbac\Permission;

/**
 * Two permissions of projects:
 *
 * - project.read-files ("Read project files"), for operators and admins:
 *   reading the files of a project's checkout in the web UI and the API, on
 *   top of view access to the project. Not for viewers, the default role of
 *   every signed-in user.
 * - project.local-path ("Set the server directory of manual projects"), for
 *   admins: making a project manual and changing the directory of a manual
 *   project (LocalPathPolicy). Operators no longer choose which server
 *   directory a project reads.
 *
 * Data only (RBAC rows). Running it again changes nothing: a permission that
 * exists keeps its description and gets the grants it lacks; a role that does
 * not exist is skipped. Down removes both permissions with their grants.
 */
class m000096_000000_add_project_file_permissions extends Migration
{
    /**
     * Each permission with its description and the roles it is granted to.
     *
     * @var array<string, array{description: string, roles: list<string>}>
     */
    public const PERMISSIONS = [
        'project.read-files' => ['description' => 'Read project files', 'roles' => ['operator', 'admin']],
        'project.local-path' => ['description' => 'Set the server directory of manual projects', 'roles' => ['admin']],
    ];

    public const NO_AUTH_MANAGER = 'The authManager component is not configured.';

    public function safeUp(): void
    {
        $auth = $this->auth();
        foreach (self::PERMISSIONS as $name => $definition) {
            $permission = $this->permission($auth, $name, $definition['description']);
            foreach ($definition['roles'] as $roleName) {
                $role = $auth->getRole($roleName);
                if ($role !== null && !$auth->hasChild($role, $permission)) {
                    $auth->addChild($role, $permission);
                }
            }
        }
    }

    public function safeDown(): void
    {
        $auth = $this->auth();
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $permission = $auth->getPermission($name);
            if ($permission !== null) {
                $auth->remove($permission);
            }
        }
    }

    /**
     * The permission $name, created with $description when it does not exist.
     */
    private function permission(ManagerInterface $auth, string $name, string $description): Permission
    {
        $permission = $auth->getPermission($name);
        if ($permission !== null) {
            return $permission;
        }
        $permission = $auth->createPermission($name);
        $permission->description = $description;
        $auth->add($permission);

        return $permission;
    }

    private function auth(): ManagerInterface
    {
        $auth = \Yii::$app->authManager;
        if ($auth === null) {
            throw new \RuntimeException(self::NO_AUTH_MANAGER);
        }

        return $auth;
    }
}
