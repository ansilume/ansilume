<?php

declare(strict_types=1);

namespace app\tests\integration\components;

use app\components\ProjectFileLink;
use app\models\Project;
use app\models\User;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\TeamScopeFixtures;
use yii\web\User as WebUser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Whether a page links a file of a project to the reader: for users who
 * may read project files (project.read-files; superadmins hold every
 * permission) and only for git projects, whose checkout the reader shows.
 * The pages that link check view access to the project themselves, and so
 * does the reader.
 */
class ProjectFileLinkTest extends WebControllerTestCase
{
    use TeamScopeFixtures;

    private Project $git;

    private Project $manual;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = $this->createUser('file-link-owner');
        $this->git = $this->createProject((int)$owner->id);
        $this->git->scm_type = Project::SCM_TYPE_GIT;
        $this->git->save(false);
        $this->manual = $this->createProject((int)$owner->id);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function roleProvider(): array
    {
        return [
            'admin' => ['admin', true],
            'operator' => ['operator', true],
            'viewer' => ['viewer', false],
        ];
    }

    #[DataProvider('roleProvider')]
    public function testUsersWhoMayReadFilesGetLinksToTheFilesOfGitProjects(string $role, bool $linked): void
    {
        $this->loginAs($this->createUserWithRole("file-link-{$role}", $role));

        $this->assertSame($linked, ProjectFileLink::allowed($this->git, $this->webUser()));
        $this->assertFalse(ProjectFileLink::allowed($this->manual, $this->webUser()), 'the reader shows git projects only');
        $this->assertFalse(ProjectFileLink::allowed(null, $this->webUser()), 'no project, no link');
    }

    public function testASuperadminWithoutRolesGetsLinks(): void
    {
        $superadmin = $this->createUser('file-link-superadmin');
        $superadmin->is_superadmin = 1;
        $superadmin->save(false);
        $this->loginAs($superadmin);

        $this->assertTrue(ProjectFileLink::allowed($this->git, $this->webUser()));
        $this->assertFalse(ProjectFileLink::allowed($this->manual, $this->webUser()));
    }

    public function testAVisitorWhoHasNotSignedInGetsNoLinks(): void
    {
        $this->assertTrue($this->webUser()->isGuest);

        $this->assertFalse(ProjectFileLink::allowed($this->git, $this->webUser()));
    }

    public function testTheRouteNamesTheProjectAndThePathAsGiven(): void
    {
        $this->assertSame(
            ['/project-file/view', 'id' => (int)$this->git->id, 'path' => '../x.yml'],
            ProjectFileLink::route($this->git, '../x.yml')
        );
    }

    private function webUser(): WebUser
    {
        $user = \Yii::$app->user;
        $this->assertInstanceOf(WebUser::class, $user);
        $this->assertTrue($user->identity === null || $user->identity instanceof User);

        return $user;
    }
}
