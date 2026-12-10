<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFileDisplay;
use app\components\VaultValueMasker;
use app\components\VersionedAssetUrl;
use app\controllers\JobTemplateController;
use app\controllers\ProjectController;
use app\controllers\ProjectFileController;
use app\helpers\ProjectTreeHelper;
use app\models\AuditLog;
use app\models\JobTemplate;
use app\models\Project;
use app\models\TeamProject;
use app\models\User;
use app\services\ProjectFileReader;
use app\services\ProjectService;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use app\tests\unit\components\vault\TemporaryTree;
use app\tests\unit\RunsUnprivileged;
use yii\base\Module;
use yii\helpers\Html;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The reader page (GET /project-file/view?id=<project>&path=<file>) shows
 * one file of a git project's checkout on the server as text with its line
 * numbers, under a header that names the version it is, or the reason the
 * reader refuses it (ProjectFileReader), with the reader's HTTP status.
 * Access: project.read-files (operators and admins, not viewers) in the
 * access filter, then 404 for an unknown project, then 403 without view
 * access to the project, before anything is read. Every read is audited.
 *
 * The project page links its detected playbooks and the file entries of its
 * tree to the reader, the job template page its playbook, both only for
 * users who may read files and only for git projects.
 */
class ProjectFileControllerTest extends WebControllerTestCase
{
    use RendersRealViews;
    use RestoresComponents;
    use RunsUnprivileged;
    use TeamScopeFixtures;
    use TemporaryTree;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';

    /** When the project last synced: 2025-11-24 16:00:00 UTC. */
    private const LAST_SYNCED = 1764000000;

    /** A playbook with text the page must encode. */
    private const PLAYBOOK = "---\n- hosts: all\n  tasks:\n    - name: Say hello\n      debug:\n        msg: \"hello & <b>bye</b>\"\n";

    /** What the access filter answers a user without the permission. */
    private const FILTER_REFUSAL = 'You are not allowed to perform this action.';

    /**
     * File names a repository can commit, with markup, an ampersand and
     * quotes, as the pages must show them: encoded in the text, URL-encoded
     * in the path of the link's href (whose & between the query parameters
     * the href encodes). Written out, not computed, so that a change of the
     * encoding fails.
     *
     * @var array<string, array{text: string, href: string}>
     */
    private const MARKUP_NAMES = [
        '<img src=x onerror=alert(1)>.yml' => [
            'text' => '&lt;img src=x onerror=alert(1)&gt;.yml',
            'href' => 'path=%3Cimg+src%3Dx+onerror%3Dalert%281%29%3E.yml',
        ],
        'playbooks/r&d "x".yml' => [
            'text' => 'playbooks/r&amp;d &quot;x&quot;.yml',
            'href' => 'path=playbooks%2Fr%26d+%22x%22.yml',
        ],
    ];

    private string $workspace;

    private string $checkout;

    private User $admin;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = $this->newTree();
        $this->swapComponent('projectCheckout', new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]));
        $this->swapComponent('projectFileReader', new ProjectFileReader());
        $this->admin = $this->createUserWithRole('file-page-admin', 'admin');
        $this->project = $this->gitProject((int)$this->admin->id);
        $this->checkout = $this->workspace . '/' . $this->project->id;
        $this->put($this->checkout, '.git/HEAD', self::SHA1 . "\n");
        $this->put($this->checkout, 'site.yml', self::PLAYBOOK);
        $this->put($this->checkout, 'playbooks/deploy.yml', "- hosts: web\n");
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        $this->removeTrees();
        parent::tearDown();
    }

    // -- Who reads ----------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function readerRoleProvider(): array
    {
        return ['admin' => ['admin'], 'operator' => ['operator']];
    }

    #[DataProvider('readerRoleProvider')]
    public function testAnAdminAndAnOperatorReadAFileWithItsLineNumbers(string $role): void
    {
        $user = $this->createUserWithRole("file-page-{$role}", $role);
        $this->loginAs($user);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, 'site.yml');

        $this->assertSame(200, $status);
        $this->assertSame(implode("\n", array_map(static fn (string $line): string => Html::encode($line), explode("\n", rtrim(self::PLAYBOOK, "\n")))), self::codeOf($page));
        $this->assertStringContainsString('msg: &quot;hello &amp; &lt;b&gt;bye&lt;/b&gt;&quot;', self::codeOf($page));
        $this->assertSame("1\n2\n3\n4\n5\n6", self::lineNumbersOf($page));
        $this->assertSame('yaml', self::attributeOf($page, 'data-language'));
        $this->assertSame('1', self::attributeOf($page, 'data-highlight'));
        $this->assertStringNotContainsString('data-testid="project-file-refusal"', $page);
        $this->assertSame([[
            'user_id' => (int)$user->id,
            'metadata' => ['path' => 'site.yml', 'commit' => self::SHA1, 'bytes' => strlen(self::PLAYBOOK), 'outcome' => ProjectFile::OUTCOME_SHOWN, 'via' => ProjectFileReader::VIA_WEB],
        ]], $this->reads());
    }

    public function testThePageHighlightsWithCodeMirrorsRunmodeAndTheModeOfItsLanguage(): void
    {
        $this->loginAs($this->admin);

        $page = $this->openFile((int)$this->project->id, 'site.yml')['page'];

        foreach (['/js/vendor/codemirror/codemirror.js', '/js/vendor/codemirror/addon/runmode/runmode.js', '/js/vendor/codemirror/mode/yaml/yaml.js'] as $script) {
            $this->assertStringContainsString('<script src="' . $script . '"></script>', $page);
        }
        $this->assertStringContainsString('<script src="' . VersionedAssetUrl::of('/js/project-file-view.js') . '"></script>', $page);
        $stylesheet = '<link href="' . VersionedAssetUrl::of('/css/project-file.css') . '" rel="stylesheet">';
        $this->assertStringContainsString($stylesheet, $page);
        $this->assertLessThan(strpos($page, 'data-project-file-content'), strpos($page, $stylesheet), 'the stylesheet comes before the text, which never paints without its layout');
        $this->assertMatchesRegularExpression('#^/js/project-file-view\.js\?v=[0-9a-f]{12}$#', VersionedAssetUrl::of('/js/project-file-view.js'));
        $this->assertStringNotContainsString('mode/markdown', $page, 'only the mode of its language');
    }

    public function testAViewerIsRefusedByTheAccessFilterAndNothingIsRead(): void
    {
        $this->loginAs($this->createUserWithRole('file-page-viewer', 'viewer'));

        $this->assertRefusedBefore(fn (): mixed => $this->openFile((int)$this->project->id, 'site.yml'), ForbiddenHttpException::class, self::FILTER_REFUSAL);
    }

    public function testAnOperatorOfAnotherTeamIsRefusedAndNothingIsRead(): void
    {
        $this->restrictToTeamOf($this->admin, TeamProject::ROLE_OPERATOR);
        $this->loginAs($this->createUserWithRole('file-page-outsider', 'operator'));

        $this->assertRefusedBefore(fn (): mixed => $this->openFile((int)$this->project->id, 'site.yml'), ForbiddenHttpException::class, ProjectFileController::NO_ACCESS);
    }

    /**
     * View access is enough to read: an operator whose team only views the
     * project reads its files, but may not sync it.
     */
    public function testAnOperatorWhoseTeamOnlyViewsTheProjectReadsItWithoutTheSyncButton(): void
    {
        $operator = $this->createUserWithRole('file-page-team-viewer', 'operator');
        $this->restrictToTeamOf($operator, TeamProject::ROLE_VIEWER);
        $this->loginAs($operator);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, 'site.yml');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('hosts: all', self::codeOf($page));
        $this->assertStringNotContainsString('data-testid="project-file-sync"', $page);
    }

    /**
     * The access filter comes first, then the project, then the team: a
     * user who may read files learns that a project does not exist, a user
     * who may not learns nothing.
     */
    public function testAnUnknownProjectIsNotFoundAfterTheAccessFilterAndBeforeTheTeamCheck(): void
    {
        $missing = (int)Project::find()->max('id') + 1000;

        $this->loginAs($this->createUserWithRole('file-page-operator-404', 'operator'));
        $this->assertRefusedBefore(fn (): mixed => $this->openFile($missing, 'site.yml'), NotFoundHttpException::class, sprintf(ProjectFileController::PROJECT_NOT_FOUND, $missing));

        $this->loginAs($this->createUserWithRole('file-page-viewer-404', 'viewer'));
        $this->assertRefusedBefore(fn (): mixed => $this->openFile($missing, 'site.yml'), ForbiddenHttpException::class, self::FILTER_REFUSAL);
    }

    public function testASuperadminWithoutRolesReadsAndSyncs(): void
    {
        $superadmin = $this->createUser('file-page-superadmin');
        $superadmin->is_superadmin = 1;
        $superadmin->save(false);
        $this->loginAs($superadmin);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, 'site.yml');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-testid="project-file-sync"', $page);
    }

    // -- What it shows ------------------------------------------------------------------

    /**
     * The header names the version the page shows: the branch, the short
     * commit with the full one in its title, when the project last synced,
     * its status, and that jobs fetch the branch's head when they start.
     */
    public function testTheHeaderNamesTheVersionOfTheServersCopy(): void
    {
        $this->project->scm_branch = 'feature/a&b';
        $this->project->save(false);
        $this->loginAs($this->admin);

        $page = $this->openFile((int)$this->project->id, 'site.yml')['page'];

        $this->assertSame('feature/a&amp;b', self::textOf($page, 'project-file-branch'));
        $this->assertSame('c596442', self::textOf($page, 'project-file-commit'));
        $this->assertMatchesRegularExpression('#<code\b(?=[^>]*\bdata-testid="project-file-commit")(?=[^>]*\btitle="' . self::SHA1 . '")[^>]*>c596442</code>#', $page);
        $this->assertSame(date('Y-m-d H:i:s', self::LAST_SYNCED), self::textOf($page, 'project-file-synced'));
        $this->assertSame('Synced', self::textOf($page, 'project-file-status'));
        $this->assertSame(
            Html::encode(sprintf(ProjectFileController::VERSION_NOTE, 'feature/a&b')),
            self::textOf($page, 'project-file-version-note')
        );
        $this->assertSame(
            'Jobs fetch the head of feature/a&amp;b when they start; this is the server&#039;s copy from the last sync.',
            self::textOf($page, 'project-file-version-note')
        );
    }

    public function testTheSyncButtonNeedsProjectUpdate(): void
    {
        $this->loginAs($this->admin);
        $page = $this->openFile((int)$this->project->id, 'site.yml')['page'];
        $this->assertMatchesRegularExpression('#<form[^>]*action="/project/sync\?id=' . $this->project->id . '"[^>]*data-testid="project-file-sync"#', $page);
        $request = \Yii::$app->request;
        $this->assertInstanceOf(\yii\web\Request::class, $request);
        $this->assertStringContainsString('<input type="hidden" name="' . $request->csrfParam . '" value="', self::elementOf($page, 'project-file-sync', 'form'), 'the form carries its CSRF token');

        $this->loginAs($this->userWithPermissions('file-page-reader-only', ['project.view', 'project.read-files']));
        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, 'site.yml');
        $this->assertSame(200, $status, 'project.read-files alone reads');
        $this->assertStringNotContainsString('data-testid="project-file-sync"', $page);
        $this->assertStringNotContainsString('/project/sync', $page);
    }

    /**
     * regression guard: the file's text is shown as text, never as markup,
     * and so is the requested path.
     */
    public function testMarkupInAFileAndInItsPathRendersAsText(): void
    {
        $this->put($this->checkout, 'templates/motd.j2', "<script>alert(1)</script>\n<img src=x onerror=alert(2)>\n");
        $this->loginAs($this->admin);

        $page = $this->openFile((int)$this->project->id, 'templates/motd.j2')['page'];

        $this->assertSame("&lt;script&gt;alert(1)&lt;/script&gt;\n&lt;img src=x onerror=alert(2)&gt;", self::codeOf($page));
        $this->assertStringNotContainsString('<script>alert(1)', $page);
        $this->assertStringNotContainsString('<img src=x', $page);
        $this->assertSame('jinja2', self::attributeOf($page, 'data-language'));

        $page = $this->openFile((int)$this->project->id, '<script>alert(3)</script>.yml')['page'];

        $this->assertStringContainsString('&lt;script&gt;alert(3)&lt;/script&gt;.yml', $page);
        $this->assertStringNotContainsString('<script>alert(3)', $page);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function highlightLimitProvider(): array
    {
        return [
            'at 200000 bytes' => ['at-limit.json', ProjectFileDisplay::HIGHLIGHT_MAX_BYTES, 'application/json', '1'],
            'above 200000 bytes, one line' => ['minified.json', ProjectFileDisplay::HIGHLIGHT_MAX_BYTES + 1, 'application/json', '0'],
            'at 5000 lines' => ['at-limit.yml', -ProjectFileDisplay::HIGHLIGHT_MAX_LINES, 'yaml', '1'],
            'above 5000 lines' => ['long.yml', -(ProjectFileDisplay::HIGHLIGHT_MAX_LINES + 1), 'yaml', '0'],
            'plain text' => ['notes.txt', 20, '', '0'],
        ];
    }

    /**
     * Review focus: a 500 KiB single-line file must not freeze the browser.
     * Above 200000 bytes or 5000 lines the page loads no highlighting and
     * says so (data-highlight="0"); the text is shown either way.
     *
     * @param int $size bytes on one line; negative: that many lines of "a: 1"
     */
    #[DataProvider('highlightLimitProvider')]
    public function testHighlightingIsSkippedAboveTheLimits(string $path, int $size, string $language, string $highlight): void
    {
        $content = $size >= 0 ? str_repeat('x', $size) : str_repeat("a: 1\n", -$size);
        $this->put($this->checkout, $path, $content);
        $this->loginAs($this->admin);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, $path);

        $this->assertSame(200, $status);
        $this->assertSame($language, self::attributeOf($page, 'data-language'));
        $this->assertSame($highlight, self::attributeOf($page, 'data-highlight'));
        $this->assertSame($highlight === '1', str_contains($page, '/js/vendor/codemirror/addon/runmode/runmode.js'), 'the scripts load only to highlight');
        if ($highlight === '0' && $language !== '') {
            $this->assertSame(
                'Shown without highlighting: the reader highlights files of up to 200000 bytes and 5000 lines.',
                self::textOf($page, 'project-file-plain'),
                'the page says why a file of a language is not highlighted'
            );
        } else {
            $this->assertStringNotContainsString('data-testid="project-file-plain"', $page);
        }
        $this->assertSame(rtrim($content, "\n"), self::codeOf($page), 'the text is shown either way');
    }

    public function testAWholeFileVaultIsShownAsSuchWithoutItsContent(): void
    {
        $this->put($this->checkout, 'group_vars/all/vault.yml', self::fixtureContent('file-1.1.yml'));
        $this->loginAs($this->admin);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, 'group_vars/all/vault.yml');

        $this->assertSame(200, $status);
        $this->assertStringContainsString(Html::encode(ProjectFile::WHOLE_FILE_VAULT), self::textOf($page, 'project-file-vault'));
        $this->assertStringNotContainsString('$ANSIBLE_VAULT', $page);
        $this->assertStringNotContainsString('data-testid="project-file-content"', $page);
        $this->assertStringNotContainsString('data-testid="project-file-refusal"', $page);
    }

    public function testInlineVaultValuesAreMaskedAndCounted(): void
    {
        $this->put($this->checkout, 'group_vars/all/inline.yml', self::fixtureContent('inline.yml'));
        $this->loginAs($this->admin);

        $page = $this->openFile((int)$this->project->id, 'group_vars/all/inline.yml')['page'];

        $masked = substr_count(self::codeOf($page), Html::encode(VaultValueMasker::MARKER));
        $this->assertGreaterThan(1, $masked);
        $this->assertStringNotContainsString('$ANSIBLE_VAULT', $page);
        $this->assertSame(Html::encode(sprintf(ProjectFileController::MASKED_VALUES, $masked, VaultValueMasker::MARKER)), self::textOf($page, 'project-file-masked'));
    }

    /**
     * regression (final review): the ciphertext of a JSON vars file, which
     * has no `!vault` tag, is masked, and the page says so above the text.
     */
    public function testRegressionTheCiphertextOfAJsonFileIsMaskedAndTheNoteShows(): void
    {
        $hex = '36313665373336393663373536643635326436363639373837343735373236353264363936653663';
        $this->put($this->checkout, 'group_vars/all.json', "{\"db\": {\"__ansible_vault\": \"\$ANSIBLE_VAULT;1.1;AES256\\n{$hex}\"}}\n");
        $this->loginAs($this->admin);

        $page = $this->openFile((int)$this->project->id, 'group_vars/all.json')['page'];

        $this->assertStringNotContainsString('$ANSIBLE_VAULT', $page);
        $this->assertStringNotContainsString($hex, $page);
        $this->assertSame(1, substr_count(self::codeOf($page), Html::encode(VaultValueMasker::MARKER)));
        $this->assertSame(Html::encode(sprintf(ProjectFileController::MASKED_VALUES, 1, VaultValueMasker::MARKER)), self::textOf($page, 'project-file-masked'));
    }

    public function testAnEmptyFileSaysSo(): void
    {
        $this->put($this->checkout, 'empty.yml', '');
        $this->loginAs($this->admin);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, 'empty.yml');

        $this->assertSame(200, $status);
        $this->assertSame(ProjectFileController::EMPTY_FILE, self::textOf($page, 'project-file-empty'));
        $this->assertStringNotContainsString('data-testid="project-file-content"', $page);
    }

    // -- Refusals -----------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: mixed, 2: int, 3: string}>
     */
    public static function refusalProvider(): array
    {
        return [
            'a ".." segment' => ['none', '../x.yml', 400, ProjectFile::PATH_PARENT_SEGMENT],
            'no path' => ['none', null, 400, ProjectFile::PATH_EMPTY],
            'an empty path' => ['none', '', 400, ProjectFile::PATH_EMPTY],
            'a list' => ['none', ['site.yml'], 400, ProjectFile::PATH_NOT_TEXT],
            'a hidden path' => ['none', '.git/HEAD', 403, ProjectFile::HIDDEN_NAME],
            'a missing file' => ['none', 'missing.yml', 404, ProjectFile::FILE_NOT_FOUND],
            'a directory' => ['none', 'playbooks', 422, ProjectFile::NOT_REGULAR_FILE],
            'a vault password file' => ['password file', 'vault_pass.txt', 403, ProjectFile::PASSWORD_SOURCE],
            'a symlink out of the checkout' => ['symlink out', 'passwd.yml', 403, ProjectFile::LEAVES_CHECKOUT],
            'a file too large' => ['too large', 'huge.txt', 413, sprintf(ProjectFile::FILE_TOO_LARGE, ProjectFile::MAX_BYTES + 1, ProjectFile::MAX_BYTES)],
            'a binary file' => ['binary', 'logo.png', 415, sprintf(ProjectFile::BINARY_FILE, ProjectFile::BINARY_PROBE_BYTES)],
            'an ansible.cfg that cannot be read' => ['cfg unreadable', 'site.yml', 409, ProjectFile::CFG_UNREADABLE],
            'a project that syncs' => ['syncing', 'site.yml', 409, ProjectFile::SYNC_RUNNING],
            'a project without a checkout' => ['no checkout', 'site.yml', 409, ProjectFile::NO_CHECKOUT],
            'a manual project' => ['manual', 'site.yml', 409, ProjectFile::MANUAL_PROJECT],
        ];
    }

    /**
     * Each refusal of the reader is a page with its reason and its status,
     * never an error page, and is audited.
     */
    #[DataProvider('refusalProvider')]
    public function testEachRefusalShowsItsReasonWithItsStatus(string $setup, mixed $path, int $expectedStatus, string $reason): void
    {
        $this->prepare($setup);
        $this->loginAs($this->admin);

        ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, $path);

        $this->assertSame($expectedStatus, $status);
        $this->assertSame(Html::encode($reason), self::textOf($page, 'project-file-refusal'));
        $this->assertStringNotContainsString('data-testid="project-file-content"', $page);
        $this->assertStringNotContainsString('root:x:0:0', $page);
        $this->assertCount(1, $this->reads());
        $this->assertSame($expectedStatus, ProjectFile::STATUSES[$this->reads()[0]['metadata']['outcome']]);
    }

    /**
     * A refusal names no commit the reader did not read, a manual project's
     * page names no branch, and a project that never synced no time.
     */
    public function testARefusalBeforeTheCheckoutWasReadNamesNoCommit(): void
    {
        $this->prepare('manual');
        $this->project->last_synced_at = null;
        $this->project->status = Project::STATUS_NEW;
        $this->project->save(false);
        $this->loginAs($this->admin);

        $page = $this->openFile((int)$this->project->id, 'site.yml')['page'];

        $this->assertSame('—', self::textOf($page, 'project-file-commit'));
        $this->assertSame('—', self::textOf($page, 'project-file-synced'));
        $this->assertSame('New', self::textOf($page, 'project-file-status'));
        $this->assertStringNotContainsString('data-testid="project-file-branch"', $page);
        $this->assertStringNotContainsString('data-testid="project-file-version-note"', $page);
        $this->assertStringNotContainsString('data-testid="project-file-sync"', $page, 'a manual project does not sync');
    }

    // -- Links to the reader ------------------------------------------------------------

    /**
     * The project page links each detected playbook and each file entry of
     * its tree to the reader for users who may read files; directories,
     * symlinks and entries the web server could not read stay plain.
     */
    public function testTheProjectPageLinksPlaybooksAndFilesForUsersWhoMayReadThem(): void
    {
        $this->put($this->checkout, 'roles/web/tasks/main.yml', "- name: x\n");
        symlink('site.yml', $this->checkout . '/linked.yml');
        $operator = $this->createUserWithRole('file-page-project-operator', 'operator');
        $this->loginAs($operator);

        $page = $this->openProjectPage($this->project);

        $id = (int)$this->project->id;
        $playbooks = self::elementOf($page, 'project-playbooks', 'ul');
        $tree = self::elementOf($page, 'project-tree', 'pre');
        $this->assertStringContainsString('<a href="/project-file/view?id=' . $id . '&amp;path=site.yml"><code>site.yml</code></a>', $playbooks);
        $this->assertStringContainsString('<a href="/project-file/view?id=' . $id . '&amp;path=playbooks%2Fdeploy.yml"><code>playbooks/deploy.yml</code></a>', $playbooks);
        $this->assertStringContainsString('<a href="/project-file/view?id=' . $id . '&amp;path=site.yml">site.yml</a>', $tree);
        $this->assertStringContainsString('<a href="/project-file/view?id=' . $id . '&amp;path=roles%2Fweb%2Ftasks%2Fmain.yml">main.yml</a>', $tree);
        $this->assertStringContainsString('📁 roles' . "\n", $tree, 'a directory is no link');
        $this->assertStringContainsString('🔗 linked.yml' . "\n", $tree, 'a symlink is no link');
        $this->assertSame(
            array_values(array_filter(explode("\n", self::withoutLinks($tree)))),
            iterator_to_array(ProjectTreeHelper::lines($this->treeOf($this->checkout), []), false),
            'the tree draws the same lines, only some of them linked'
        );
    }

    /**
     * A file the web server may not read is marked as such in the tree and
     * not linked: the reader would only refuse it.
     */
    public function testAFileTheWebServerCannotReadIsNotLinked(): void
    {
        $this->put($this->checkout, 'secret.yml', "- hosts: all\n", 0600);
        $this->loginAs($this->admin);

        $page = self::unprivileged(fn (): string => $this->openProjectPage($this->project));

        $tree = self::elementOf($page, 'project-tree', 'pre');
        $this->assertStringContainsString('── secret.yml' . ProjectTreeHelper::NOT_READABLE . "\n", $tree);
        $this->assertStringNotContainsString('path=secret.yml', $page);
        $this->assertStringContainsString('path=site.yml">site.yml</a>', $tree, 'the files it may read are linked');
    }

    public function testTheProjectPageLinksNothingForAUserWhoMayNotReadFiles(): void
    {
        $this->loginAs($this->createUserWithRole('file-page-project-viewer', 'viewer'));

        $page = $this->openProjectPage($this->project);

        $this->assertStringNotContainsString('/project-file/view', $page);
        $this->assertStringContainsString('<code>site.yml</code>', self::elementOf($page, 'project-playbooks', 'ul'));
        $this->assertSame(
            implode("\n", array_map(static fn (string $line): string => Html::encode($line), iterator_to_array(ProjectTreeHelper::lines($this->treeOf($this->checkout), []), false))) . "\n",
            self::elementOf($page, 'project-tree', 'pre'),
            'the tree as before'
        );
    }

    /**
     * The reader shows the files of git projects only: a manual project's
     * playbooks and tree stay plain, also for admins.
     */
    public function testTheProjectPageOfAManualProjectLinksNothing(): void
    {
        $directory = $this->newTree();
        $this->put($directory, 'site.yml', self::PLAYBOOK);
        $manual = $this->createProject((int)$this->admin->id);
        $manual->local_path = $directory;
        $manual->save(false);
        $this->loginAs($this->admin);

        $page = $this->openProjectPage($manual);

        $this->assertStringContainsString('<code>site.yml</code>', self::elementOf($page, 'project-playbooks', 'ul'));
        $this->assertStringNotContainsString('/project-file/view', $page);
    }

    /**
     * Regression (review of the reader links): Html::a() and Html::tag() do
     * not encode their content, so the encoding of a file name a repository
     * chose is all that keeps it from being markup on a page every operator
     * opens. A playbook named <img src=x onerror=alert(1)>.yml is both a
     * detected playbook and a tree entry, and both link to the reader: its
     * name is text inside the link, its path URL-encoded in the href.
     */
    public function testFileNamesWithMarkupAreTextInsideTheLinksOfTheProjectPage(): void
    {
        $this->putMarkupPlaybooks();
        $this->loginAs($this->createUserWithRole('file-markup-op', 'operator'));

        $page = $this->openProjectPage($this->project);

        $href = '/project-file/view?id=' . $this->project->id . '&amp;';
        $playbooks = self::elementOf($page, 'project-playbooks', 'ul');
        $tree = self::elementOf($page, 'project-tree', 'pre');
        foreach (self::MARKUP_NAMES as $name => ['text' => $text, 'href' => $path]) {
            $this->assertStringContainsString('<a href="' . $href . $path . '"><code>' . $text . '</code></a>', $playbooks, $name);
            $this->assertStringContainsString('<a href="' . $href . $path . '">' . self::textOfBasename($text) . '</a>' . "\n", $tree, $name);
        }
        $this->assertStringNotContainsString('<img src=x', $page);
        $this->assertStringNotContainsString('r&d', $page);
        $this->assertStringNotContainsString('"x".yml', $page);
    }

    /**
     * The same names on the project page of a user who may not read files:
     * plain text, no link, no markup.
     */
    public function testFileNamesWithMarkupAreTextOnTheProjectPageWithoutLinks(): void
    {
        $this->putMarkupPlaybooks();
        $this->loginAs($this->createUserWithRole('file-markup-viewer', 'viewer'));

        $page = $this->openProjectPage($this->project);

        $playbooks = self::elementOf($page, 'project-playbooks', 'ul');
        $tree = self::elementOf($page, 'project-tree', 'pre');
        foreach (self::MARKUP_NAMES as $name => ['text' => $text]) {
            $this->assertStringContainsString('<code>' . $text . '</code>', $playbooks, $name);
            $this->assertStringContainsString('── ' . self::textOfBasename($text) . "\n", $tree, $name);
        }
        $this->assertStringNotContainsString('/project-file/view', $page);
        $this->assertStringNotContainsString('<img src=x', $page);
        $this->assertStringNotContainsString('r&d', $page);
        $this->assertStringNotContainsString('"x".yml', $page);
    }

    /**
     * Regression (review of the reader links): the playbook of a job
     * template is text inside its link to the reader, its path URL-encoded
     * in the href, and text in the plain <code> of a user who may not read
     * files.
     */
    public function testAPlaybookWithMarkupIsTextOnTheJobTemplatePage(): void
    {
        $operator = $this->createUserWithRole('file-markup-tpl-op', 'operator');
        $viewer = $this->createUserWithRole('file-markup-tpl-viewer', 'viewer');
        foreach (self::MARKUP_NAMES as $playbook => ['text' => $text, 'href' => $path]) {
            $template = $this->jobTemplate($playbook);

            $this->loginAs($operator);
            $page = $this->openTemplatePage($template);

            $this->assertStringContainsString(
                '<a id="job-template-playbook" href="/project-file/view?id=' . $this->project->id . '&amp;' . $path . '"><code>' . $text . '</code></a>',
                $page,
                $playbook
            );
            $this->assertStringNotContainsString('<img src=x', $page, $playbook);
            $this->assertStringNotContainsString('r&d', $page, $playbook);

            $this->loginAs($viewer);
            $page = $this->openTemplatePage($template);

            $this->assertStringContainsString('<code id="job-template-playbook">' . $text . '</code>', $page, $playbook);
            $this->assertStringNotContainsString('<img src=x', $page, $playbook);
            $this->assertStringNotContainsString('r&d', $page, $playbook);
        }
    }

    public function testTheJobTemplatePageLinksItsPlaybookForUsersWhoMayReadIt(): void
    {
        $template = $this->jobTemplate('site.yml');
        $this->loginAs($this->createUserWithRole('file-page-template-operator', 'operator'));

        $page = $this->openTemplatePage($template);

        $this->assertStringContainsString(
            '<a id="job-template-playbook" href="/project-file/view?id=' . $this->project->id . '&amp;path=site.yml"><code>site.yml</code></a>',
            $page
        );

        $this->loginAs($this->createUserWithRole('file-page-template-viewer', 'viewer'));

        $page = $this->openTemplatePage($template);

        $this->assertStringNotContainsString('/project-file/view', $page);
        $this->assertStringContainsString('<code id="job-template-playbook">site.yml</code>', $page);
    }

    /**
     * Review focus: a job template whose playbook leaves the checkout or is
     * hidden links to the reader all the same, which answers with its
     * refusal page, not with an error page.
     */
    public function testAPlaybookTheReaderRefusesLinksToTheRefusal(): void
    {
        $this->loginAs($this->admin);
        foreach (['../x.yml' => [400, ProjectFile::PATH_PARENT_SEGMENT, '..%2Fx.yml'], '.hidden.yml' => [403, ProjectFile::HIDDEN_NAME, '.hidden.yml']] as $playbook => [$expectedStatus, $reason, $query]) {
            $page = $this->openTemplatePage($this->jobTemplate($playbook));
            $this->assertStringContainsString('href="/project-file/view?id=' . $this->project->id . '&amp;path=' . $query . '"', $page, $playbook);

            ['status' => $status, 'page' => $page] = $this->openFile((int)$this->project->id, $playbook);

            $this->assertSame($expectedStatus, $status, $playbook);
            $this->assertSame(Html::encode($reason), self::textOf($page, 'project-file-refusal'), $playbook);
        }
    }

    public function testTheJobTemplatePageOfAManualProjectLinksNothing(): void
    {
        $this->project->scm_type = Project::SCM_TYPE_MANUAL;
        $this->project->save(false);
        $this->loginAs($this->admin);

        $page = $this->openTemplatePage($this->jobTemplate('site.yml'));

        $this->assertStringNotContainsString('/project-file/view', $page);
        $this->assertStringContainsString('<code id="job-template-playbook">site.yml</code>', $page);
    }

    // -- Helpers ------------------------------------------------------------------------

    private function gitProject(int $createdBy): Project
    {
        $project = $this->createProject($createdBy);
        $project->scm_type = Project::SCM_TYPE_GIT;
        $project->scm_url = 'https://git.example.com/infra.git';
        $project->scm_branch = 'main';
        $project->status = Project::STATUS_SYNCED;
        $project->last_synced_at = self::LAST_SYNCED;
        $project->save(false);

        return $project;
    }

    /** Commits a playbook under each of MARKUP_NAMES to the checkout. */
    private function putMarkupPlaybooks(): void
    {
        foreach (array_keys(self::MARKUP_NAMES) as $name) {
            $this->put($this->checkout, $name, "- hosts: all\n");
        }
    }

    /** The last segment of an encoded path, as the tree names the file. */
    private static function textOfBasename(string $text): string
    {
        $slash = strrpos($text, '/');

        return $slash === false ? $text : substr($text, $slash + 1);
    }

    /**
     * Puts the checkout or the project into the state a refusal case needs.
     */
    private function prepare(string $setup): void
    {
        switch ($setup) {
            case 'password file':
                $this->put($this->checkout, 'vault_pass.txt', "plaintext-password\n");
                break;
            case 'symlink out':
                symlink('/etc/passwd', $this->checkout . '/passwd.yml');
                break;
            case 'too large':
                $this->put($this->checkout, 'huge.txt', str_repeat('x', ProjectFile::MAX_BYTES + 1));
                break;
            case 'binary':
                $this->put($this->checkout, 'logo.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR");
                break;
            case 'cfg unreadable':
                mkdir($this->checkout . '/ansible.cfg');
                break;
            case 'syncing':
                $this->project->status = Project::STATUS_SYNCING;
                $this->project->save(false);
                break;
            case 'no checkout':
                self::removeTree($this->checkout);
                break;
            case 'manual':
                $this->project->scm_type = Project::SCM_TYPE_MANUAL;
                $this->project->local_path = $this->checkout;
                $this->project->save(false);
                break;
        }
    }

    /**
     * The reader page as the signed-in user gets it, through the access
     * filter, with the real view (without the layout), and the status of
     * the response.
     *
     * @param mixed $path the query parameter path; null: none
     * @return array{status: int, page: string}
     */
    private function openFile(int $projectId, mixed $path): array
    {
        $this->setQueryParams(['id' => (string)$projectId] + ($path === null ? [] : ['path' => $path]));
        $ctrl = new ProjectFileController('project-file', $this->module());
        $ctrl->layout = false;
        $page = $this->withRealViews($ctrl, '/project-file/view?id=' . $projectId, static fn (): mixed => $ctrl->runAction('view', ['id' => (string)$projectId]));
        $this->assertIsString($page);
        $response = \Yii::$app->response;
        $this->assertInstanceOf(Response::class, $response);

        return ['status' => $response->statusCode, 'page' => $page];
    }

    /** The project page as the signed-in user sees it, through the access filter (without the layout). */
    private function openProjectPage(Project $project): string
    {
        return $this->runPage(new ProjectController('project', $this->module()), '/project/view?id=' . $project->id, (int)$project->id);
    }

    /** The job template page as the signed-in user sees it, through the access filter (without the layout). */
    private function openTemplatePage(JobTemplate $template): string
    {
        return $this->runPage(new JobTemplateController('job-template', $this->module()), '/job-template/view?id=' . $template->id, (int)$template->id);
    }

    private function runPage(Controller $ctrl, string $url, int $id): string
    {
        $ctrl->layout = false;
        $page = $this->withRealViews($ctrl, $url, static fn (): mixed => $ctrl->runAction('view', ['id' => (string)$id]));
        $this->assertIsString($page);

        return $page;
    }

    private function module(): Module
    {
        $app = \Yii::$app;
        $this->assertInstanceOf(Module::class, $app);

        return $app;
    }

    /**
     * Runs $open and expects it to throw $class with $message, with nothing
     * read and nothing audited.
     *
     * @param callable(): mixed $open
     * @param class-string<\Throwable> $class
     */
    private function assertRefusedBefore(callable $open, string $class, string $message): void
    {
        $thrown = null;
        try {
            $open();
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf($class, $thrown, $thrown === null ? 'nothing was thrown' : get_class($thrown) . ': ' . $thrown->getMessage());
        $this->assertSame($message, $thrown->getMessage());
        $this->assertSame([], $this->reads(), 'nothing is read');
    }

    private function restrictToTeamOf(User $member, string $role): void
    {
        $team = $this->createTeam((int)$this->admin->id);
        $this->addTeamMember((int)$team->id, (int)$member->id);
        $this->createTeamProject((int)$team->id, (int)$this->project->id, $role);
    }

    /**
     * A user with a role of their own that grants $permissions only.
     *
     * @param list<string> $permissions
     */
    private function userWithPermissions(string $suffix, array $permissions): User
    {
        $auth = \Yii::$app->authManager;
        $this->assertNotNull($auth);
        $role = $auth->createRole('file-page-role-' . uniqid());
        $auth->add($role);
        foreach ($permissions as $name) {
            $permission = $auth->getPermission($name);
            $this->assertNotNull($permission, $name);
            $auth->addChild($role, $permission);
        }
        $user = $this->createUser($suffix);
        $auth->assign($role, (string)$user->id);

        return $user;
    }

    private function jobTemplate(string $playbook): JobTemplate
    {
        $template = $this->createJobTemplate(
            (int)$this->project->id,
            (int)$this->createInventory((int)$this->admin->id)->id,
            (int)$this->createRunnerGroup((int)$this->admin->id)->id,
            (int)$this->admin->id
        );
        $template->playbook = $playbook;
        $template->save(false);

        return $template;
    }

    /**
     * The tree of the project page, as ProjectController builds it.
     *
     * @return array<int, array{name: string, rel: string, type: string, children: array<int, mixed>}>
     */
    private function treeOf(string $directory): array
    {
        return (new \app\services\ProjectFilesystemScanner())->buildTree($directory, $directory);
    }

    /**
     * The project.file-read audit entries of the project, oldest first.
     *
     * @return list<array{user_id: int|null, metadata: array<string, mixed>}>
     */
    private function reads(): array
    {
        $entries = AuditLog::find()
            ->where(['action' => AuditLog::ACTION_PROJECT_FILE_READ, 'object_type' => 'project', 'object_id' => $this->project->id])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        return array_map(static function (AuditLog $entry): array {
            $metadata = json_decode((string)$entry->metadata, true);

            return ['user_id' => $entry->user_id === null ? null : (int)$entry->user_id, 'metadata' => is_array($metadata) ? $metadata : []];
        }, $entries);
    }

    /** The inner HTML of the <code> element of the file's text. */
    private static function codeOf(string $page): string
    {
        return self::elementOf($page, 'project-file-code', 'code');
    }

    /** The inner HTML of the column of line numbers. */
    private static function lineNumbersOf(string $page): string
    {
        return self::elementOf($page, 'project-file-lines', 'pre');
    }

    /** The inner HTML of the element with data-testid $testId, trimmed. */
    private static function textOf(string $page, string $testId): string
    {
        return trim(self::elementOf($page, $testId));
    }

    /**
     * The inner HTML of the element with data-testid $testId ($tag, when
     * named), untrimmed. Found by position, not by a pattern: the text of a
     * large file exceeds what PCRE backtracks through.
     */
    private static function elementOf(string $page, string $testId, ?string $tag = null): string
    {
        $marker = strpos($page, 'data-testid="' . $testId . '"');
        if ($marker === false) {
            self::fail("no element with data-testid=\"{$testId}\"");
        }
        $open = (int)strrpos(substr($page, 0, $marker), '<');
        preg_match('#^<(\w+)#', substr($page, $open, 20), $name);
        $element = $name[1] ?? '';
        if ($tag !== null) {
            self::assertSame($tag, $element, "data-testid=\"{$testId}\" is on a <{$tag}>");
        }
        $start = (int)strpos($page, '>', $marker) + 1;
        $end = strpos($page, '</' . $element . '>', $start);
        if ($end === false) {
            self::fail("no end of <{$element}> with data-testid=\"{$testId}\"");
        }

        return substr($page, $start, $end - $start);
    }

    /** The value of $attribute on the element of the file's text. */
    private static function attributeOf(string $page, string $attribute): string
    {
        if (preg_match('#<div\b[^>]*\bdata-testid="project-file-content"[^>]*>#', $page, $element) !== 1) {
            self::fail('no element of the file\'s text');
        }
        if (preg_match('#\b' . preg_quote($attribute, '#') . '="([^"]*)"#', $element[0], $match) !== 1) {
            self::fail("no {$attribute}");
        }

        return $match[1];
    }

    /** $html without its links, as the text of the lines would read, decoded. */
    private static function withoutLinks(string $html): string
    {
        return Html::decode((string)preg_replace('#</?a\b[^>]*>#', '', $html));
    }
}
