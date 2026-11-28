<?php

declare(strict_types=1);

namespace app\tests\integration\migrations;

use app\helpers\PermissionCatalog;
use app\tests\integration\DbTestCase;
use yii\rbac\ManagerInterface;
use yii\rbac\Permission;
use yii\rbac\Role;

/**
 * m000096_000000_add_project_file_permissions: project.read-files ("Read
 * project files") for operators and admins, project.local-path ("Set the
 * server directory of manual projects") for admins. The RBAC rows change
 * inside the test's transaction and are rolled back with it.
 *
 * The test database is migrated already, so each test first takes the
 * permissions away with the migration's down.
 */
class AddProjectFilePermissionsMigrationTest extends DbTestCase
{
    private const GRANTS = [
        'project.read-files' => ['operator', 'admin'],
        'project.local-path' => ['admin'],
    ];

    private const DESCRIPTIONS = [
        'project.read-files' => 'Read project files',
        'project.local-path' => 'Set the server directory of manual projects',
    ];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/migrations/m000096_000000_add_project_file_permissions.php';
    }

    public function testDownRemovesThePermissions(): void
    {
        $this->migration()->safeDown();

        foreach (array_keys(self::GRANTS) as $name) {
            $this->assertNull($this->auth()->getPermission($name), $name);
        }
    }

    public function testUpGrantsThemAsNamed(): void
    {
        $this->migration()->safeDown();

        $this->migration()->safeUp();

        $this->assertGrantedAsNamed();
    }

    /**
     * Who holds what: operators read project files but set no directory,
     * viewers (every signed-in user) neither, admins both.
     */
    public function testUsersHoldThemThroughTheirRoles(): void
    {
        $this->migration()->safeDown();
        $this->migration()->safeUp();
        $holders = [];
        foreach (['viewer', 'operator', 'admin'] as $roleName) {
            $user = $this->createUser('file-permissions-' . $roleName);
            $this->auth()->assign($this->role($roleName), (string)$user->id);
            $holders[$roleName] = (int)$user->id;
        }

        $this->assertFalse($this->auth()->checkAccess($holders['viewer'], 'project.read-files'));
        $this->assertFalse($this->auth()->checkAccess($holders['viewer'], 'project.local-path'));
        $this->assertTrue($this->auth()->checkAccess($holders['operator'], 'project.read-files'));
        $this->assertFalse($this->auth()->checkAccess($holders['operator'], 'project.local-path'));
        $this->assertTrue($this->auth()->checkAccess($holders['admin'], 'project.read-files'));
        $this->assertTrue($this->auth()->checkAccess($holders['admin'], 'project.local-path'));
    }

    /**
     * Running it again changes nothing; a permission that exists without its
     * grants gets them, with its description as it is.
     */
    public function testUpIsIdempotent(): void
    {
        $this->migration()->safeUp();
        $this->assertGrantedAsNamed();

        $this->auth()->removeChild($this->role('operator'), $this->permission('project.read-files'));
        $this->migration()->safeUp();

        $this->assertGrantedAsNamed();
    }

    /**
     * A permission that exists keeps its description, as an admin edited
     * it, and its grants (docs/updating.md: "a permission that exists keeps
     * its description"): testUpIsIdempotent could not tell, as the
     * description it reads back is the migration's own.
     */
    public function testUpKeepsTheDescriptionOfAnExistingPermission(): void
    {
        $this->migration()->safeUp();
        foreach (array_keys(self::GRANTS) as $name) {
            $permission = $this->permission($name);
            $permission->description = 'Edited by an admin: ' . $name;
            $this->auth()->update($name, $permission);
        }

        $this->migration()->safeUp();

        foreach (self::GRANTS as $name => $roles) {
            $this->assertSame('Edited by an admin: ' . $name, $this->permission($name)->description, $name);
            foreach ($roles as $roleName) {
                $this->assertTrue($this->auth()->hasChild($this->role($roleName), $this->permission($name)), "{$roleName} keeps {$name}");
            }
        }
    }

    public function testTheRoleEditorListsThemWithTheProjectPermissions(): void
    {
        $project = array_values(array_filter(PermissionCatalog::groups(), static fn (array $group): bool => $group['domain'] === 'project'));
        $this->assertCount(1, $project);
        $labels = array_column($project[0]['permissions'], 'label', 'name');

        foreach (self::DESCRIPTIONS as $name => $description) {
            $this->assertSame($description, $labels[$name] ?? null, $name);
        }
    }

    private function assertGrantedAsNamed(): void
    {
        foreach (self::GRANTS as $name => $roles) {
            $permission = $this->permission($name);
            $this->assertSame(self::DESCRIPTIONS[$name], $permission->description, $name);
            foreach (['viewer', 'operator', 'admin'] as $roleName) {
                $this->assertSame(
                    in_array($roleName, $roles, true),
                    $this->auth()->hasChild($this->role($roleName), $permission),
                    "{$roleName} holds {$name} directly"
                );
            }
        }
    }

    private function migration(): \m000096_000000_add_project_file_permissions
    {
        return new \m000096_000000_add_project_file_permissions(['db' => \Yii::$app->db, 'compact' => true]);
    }

    private function role(string $name): Role
    {
        $role = $this->auth()->getRole($name);
        $this->assertNotNull($role, "role {$name}");

        return $role;
    }

    private function permission(string $name): Permission
    {
        $permission = $this->auth()->getPermission($name);
        $this->assertNotNull($permission, "permission {$name}");

        return $permission;
    }

    private function auth(): ManagerInterface
    {
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);

        return $auth;
    }
}
