<?php

declare(strict_types=1);

namespace app\tests\unit\services;

use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFilePath;
use app\components\vault\AnsibleCfgVaultSettings;
use app\components\VaultValueMasker;
use app\models\Project;
use app\services\ProjectFileReader;
use app\services\ProjectService;
use app\tests\integration\RestoresComponents;
use app\tests\unit\components\vault\TemporaryTree;
use app\tests\unit\RunsUnprivileged;
use app\tests\unit\WritesToFifo;
use PHPUnit\Framework\TestCase;

/**
 * The project file reader: one file of a git project's checkout on the
 * server, as text with its vault ciphertext masked and the credentials of
 * its URLs redacted, or the refusal with its HTTP status and reason. It never
 * decrypts and never runs anything (ProjectFileReaderNeverDecryptsTest).
 */
class ProjectFileReaderTest extends TestCase
{
    use RestoresComponents;
    use RunsUnprivileged;
    use TemporaryTree;
    use WritesToFifo;

    private const SHA1 = 'c59644280db0b2ea2792d572f8ba1843ff8c625f';
    private const OTHER_SHA1 = '45d92790e58519bae3bc9b3910d5079126d67500';
    private const PROJECT_ID = 7;
    /** When the test's git project last synced: it has a checkout of its own. */
    private const LAST_SYNCED = 1764000000;
    private const PLAYBOOK = "- hosts: all\n  tasks:\n    - ansible.builtin.ping:\n";

    /** The directory that holds the tests' checkouts, <workspace>/<project ID>. */
    private string $workspace;

    /** The checkout of the test's git project, at commit SHA1. */
    private string $root;

    private ProjectCheckout $checkout;

    private ProjectFileReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = $this->newTree() . '/projects';
        $this->root = $this->workspace . '/' . self::PROJECT_ID;
        mkdir($this->root, 0755, true);
        $this->put($this->root, '.git/HEAD', "ref: refs/heads/main\n");
        $this->put($this->root, '.git/refs/heads/main', self::SHA1 . "\n");
        $this->put($this->root, '.git/config', "[remote \"origin\"]\n\turl = https://deploy:not-a-real-token@git.example.com/infra.git\n");
        $this->put($this->root, 'site.yml', self::PLAYBOOK);
        $this->checkout = new ProjectCheckout(['projectService' => new ProjectService(['workspacePath' => $this->workspace])]);
        $this->reader = new ProjectFileReader(['checkout' => $this->checkout]);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        $this->removeTrees();
        parent::tearDown();
    }

    public function testShowsAFileOfTheCheckoutWithItsCommit(): void
    {
        $file = $this->read('site.yml');

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome);
        $this->assertSame(200, $file->httpStatus);
        $this->assertNull($file->reason);
        $this->assertTrue($file->isAnswered());
        $this->assertTrue($file->hasContent());
        $this->assertSame('site.yml', $file->path);
        $this->assertSame(self::PLAYBOOK, $file->content);
        $this->assertSame(strlen(self::PLAYBOOK), $file->bytes);
        $this->assertSame(self::SHA1, $file->commit);
        $this->assertSame('yaml', $file->language);
        $this->assertFalse($file->wholeFileVault);
        $this->assertSame(0, $file->maskedValues);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function normalisedPathProvider(): array
    {
        return [
            'leading slash' => ['/site.yml', 'site.yml'],
            'dot segments and doubled slashes' => ['./roles//web/./tasks/main.yml', 'roles/web/tasks/main.yml'],
            'backslashes' => ['roles\\web\\tasks\\main.yml', 'roles/web/tasks/main.yml'],
        ];
    }

    /**
     * @dataProvider normalisedPathProvider
     */
    public function testThePathIsReadAndNamedNormalised(string $requested, string $path): void
    {
        $this->put($this->root, 'roles/web/tasks/main.yml', "- name: web\n");

        $file = $this->read($requested);

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome, $requested);
        $this->assertSame($path, $file->path);
    }

    public function testAPathOfExactlyTheLimitIsTaken(): void
    {
        $file = $this->read(str_repeat('a', ProjectFile::MAX_PATH_BYTES));

        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $file->outcome);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidPathProvider(): array
    {
        return [
            'no path' => [null, ProjectFile::PATH_NOT_TEXT],
            'a list (path[]=x)' => [['site.yml'], ProjectFile::PATH_NOT_TEXT],
            'a number' => [5, ProjectFile::PATH_NOT_TEXT],
            'empty' => ['', ProjectFile::PATH_EMPTY],
            'longer than 512 bytes' => [str_repeat('a', 513), sprintf(ProjectFile::PATH_TOO_LONG, 512)],
            'longer than 512 bytes in characters of two bytes' => [str_repeat('ä', 257), sprintf(ProjectFile::PATH_TOO_LONG, 512)],
            'a NUL byte' => ["site.yml\0.txt", ProjectFile::PATH_CONTROL_CHARACTER],
            'a line feed' => ["site.yml\n", ProjectFile::PATH_CONTROL_CHARACTER],
            'a tab' => ["roles/\tweb.yml", ProjectFile::PATH_CONTROL_CHARACTER],
            'DEL' => ["site\x7F.yml", ProjectFile::PATH_CONTROL_CHARACTER],
            'a .. segment' => ['roles/../site.yml', ProjectFile::PATH_PARENT_SEGMENT],
            'a leading .. segment' => ['../7/site.yml', ProjectFile::PATH_PARENT_SEGMENT],
            'only ..' => ['..', ProjectFile::PATH_PARENT_SEGMENT],
            'a .. segment between backslashes' => ['roles\\..\\..\\etc\\passwd', ProjectFile::PATH_PARENT_SEGMENT],
        ];
    }

    /**
     * @dataProvider invalidPathProvider
     */
    public function testAnInvalidPathIsRefused(mixed $path, string $reason): void
    {
        $file = $this->read($path);

        $this->assertSame(ProjectFile::OUTCOME_INVALID_PATH, $file->outcome);
        $this->assertSame(400, $file->httpStatus);
        $this->assertSame($reason, $file->reason);
        $this->assertNull($file->content);
        $this->assertFalse($file->isAnswered());
        $this->assertFalse($file->hasContent());
    }

    /**
     * The path a refusal names is valid UTF-8 for the page and the JSON of
     * the API, and at most 512 bytes for the audit entry.
     */
    public function testARefusedPathIsNamedShortAndAsValidText(): void
    {
        $long = $this->read(str_repeat('a', 2000));
        $latin1 = $this->read("caf\xE9/..");

        $this->assertSame(str_repeat('a', ProjectFile::MAX_PATH_BYTES), $long->path);
        $this->assertSame('caf?/..', $latin1->path);
        $this->assertSame('', $this->read(['x'])->path);
        // regression (final review): a refused path named its control characters as they came, into the page and the
        // immutable audit entry; each is a ? now, as mb_scrub() names invalid bytes.
        $requests = ["site.yml\0.txt" => 'site.yml?.txt', "site.yml\n.txt" => 'site.yml?.txt', "\x1B[31mx\x7F" => '?[31mx?', "a\tb\r" => 'a?b?'];
        foreach ($requests as $requested => $named) {
            $file = $this->read($requested);
            $this->assertSame(ProjectFile::OUTCOME_INVALID_PATH, $file->outcome, $named);
            $this->assertSame(ProjectFile::PATH_CONTROL_CHARACTER, $file->reason, $named);
            $this->assertSame($named, $file->path);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hiddenPathProvider(): array
    {
        return [
            '.git/config, with the remote URL and its credentials' => ['.git/config'],
            '.git itself' => ['.git'],
            'a hidden file that does not exist' => ['.env'],
            'a hidden directory on the path' => ['roles/.cache/web.yml'],
            'a hidden file in a directory' => ['group_vars/.secret.yml'],
            'a hidden file after normalisation' => ['./group_vars//.secret.yml'],
        ];
    }

    /**
     * Refused by its name, before the reader looks for it in the checkout:
     * whether a hidden file exists is not told either.
     *
     * @dataProvider hiddenPathProvider
     */
    public function testAHiddenPathIsRefused(string $path): void
    {
        $this->put($this->root, 'roles/.cache/web.yml', "- name: cached\n");
        $this->put($this->root, 'group_vars/.secret.yml', "db_password: plain\n");

        $file = $this->read($path);

        $this->assertSame(ProjectFile::OUTCOME_HIDDEN_PATH, $file->outcome, $path);
        $this->assertSame(403, $file->httpStatus);
        $this->assertSame(ProjectFile::HIDDEN_NAME, $file->reason);
        $this->assertNull($file->content);
        $this->assertStringStartsNotWith('./', $file->path, 'named normalised');
    }

    public function testASymlinkedFileInsideIsShownWithItsTargetsContent(): void
    {
        $this->put($this->root, 'playbooks/deploy.yml', "- hosts: web\n");
        symlink('playbooks/deploy.yml', $this->root . '/deploy.yml');
        symlink('../playbooks/deploy.yml', $this->root . '/playbooks-link.yml');
        mkdir($this->root . '/nested');
        symlink('../playbooks/deploy.yml', $this->root . '/nested/deploy.yml');
        symlink($this->root . '/site.yml', $this->root . '/absolute.yml');
        symlink('deploy.yml', $this->root . '/chained.yml');

        $this->assertSame("- hosts: web\n", $this->read('deploy.yml')->content);
        $this->assertSame("- hosts: web\n", $this->read('nested/deploy.yml')->content);
        $this->assertSame(self::PLAYBOOK, $this->read('absolute.yml')->content, 'an absolute target inside the checkout');
        $this->assertSame("- hosts: web\n", $this->read('chained.yml')->content, 'a link to a link');
        $this->assertSame('deploy.yml', $this->read('deploy.yml')->path, 'the path as requested');
        $this->assertSame(ProjectFile::OUTCOME_OUTSIDE, $this->read('playbooks-link.yml')->outcome, '../ from the root leaves it');
    }

    /**
     * A link that leaves the checkout is refused whether or not its target
     * exists: the reader never tells what exists outside the checkout.
     *
     * @return array<string, array{0: string}>
     */
    public static function outsideLinkProvider(): array
    {
        return [
            'to /etc/passwd' => ['/etc/passwd'],
            'to a file outside that does not exist' => ['/etc/ansilume-does-not-exist'],
            'to ../other' => ['../other/site.yml'],
            'to the workspace' => ['..'],
            'to a sibling checkout' => ['../8/site.yml'],
        ];
    }

    /**
     * @dataProvider outsideLinkProvider
     */
    public function testALinkOutOfTheCheckoutIsRefused(string $target): void
    {
        $this->put($this->workspace, 'other/site.yml', "- hosts: other\n");
        $this->put($this->workspace, '8/site.yml', "- hosts: eight\n");
        symlink($target, $this->root . '/link.yml');

        $file = $this->read('link.yml');

        $this->assertSame(ProjectFile::OUTCOME_OUTSIDE, $file->outcome, $target);
        $this->assertSame(403, $file->httpStatus);
        $this->assertSame(ProjectFile::LEAVES_CHECKOUT, $file->reason);
        $this->assertNull($file->content);
    }

    public function testALinkToALinkOutOfTheCheckoutIsRefused(): void
    {
        symlink('/etc/passwd', $this->root . '/out.yml');
        symlink('out.yml', $this->root . '/via.yml');

        $this->assertSame(ProjectFile::OUTCOME_OUTSIDE, $this->read('via.yml')->outcome);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function symlinkedDirectoryProvider(): array
    {
        return [
            'a directory inside' => ['roles', 'linked/web/tasks/main.yml'],
            'a directory outside' => ['/etc', 'linked/passwd'],
            'a directory outside, file missing' => ['/etc', 'linked/ansilume-does-not-exist'],
            'deeper on the path' => ['../roles/web', 'nested/linked/tasks/main.yml'],
        ];
    }

    /**
     * @dataProvider symlinkedDirectoryProvider
     */
    public function testAPathThroughASymlinkedDirectoryIsRefused(string $target, string $path): void
    {
        $this->put($this->root, 'roles/web/tasks/main.yml', "- name: web\n");
        mkdir($this->root . '/nested');
        symlink($target, $this->root . '/linked');
        symlink($target, $this->root . '/nested/linked');

        $file = $this->read($path);

        $this->assertSame(ProjectFile::OUTCOME_OUTSIDE, $file->outcome, $path);
        $this->assertSame(ProjectFile::LEAVES_CHECKOUT, $file->reason);
    }

    public function testALinkIntoAHiddenPathIsRefused(): void
    {
        symlink('.git/config', $this->root . '/remote.txt');
        mkdir($this->root . '/roles');
        symlink('../.git/HEAD', $this->root . '/roles/head.txt');

        $file = $this->read('remote.txt');

        $this->assertSame(ProjectFile::OUTCOME_HIDDEN_PATH, $file->outcome);
        $this->assertSame(ProjectFile::HIDDEN_NAME, $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(ProjectFile::OUTCOME_HIDDEN_PATH, $this->read('roles/head.txt')->outcome);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unresolvableLinkProvider(): array
    {
        return [
            'dangling' => ['missing.yml'],
            'dangling into a missing directory' => ['missing/site.yml'],
        ];
    }

    /**
     * @dataProvider unresolvableLinkProvider
     */
    public function testADanglingLinkIsNotFound(string $target): void
    {
        symlink($target, $this->root . '/link.yml');

        $file = $this->read('link.yml');

        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $file->outcome);
        $this->assertSame(ProjectFile::FILE_NOT_FOUND, $file->reason);
    }

    public function testALinkLoopIsNotFound(): void
    {
        symlink('b.yml', $this->root . '/a.yml');
        symlink('a.yml', $this->root . '/b.yml');
        symlink('self.yml', $this->root . '/self.yml');

        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $this->read('a.yml')->outcome);
        $this->assertSame(ProjectFile::FILE_NOT_FOUND, $this->read('self.yml')->reason);
    }

    public function testALinkToTheCheckoutItselfIsNoFile(): void
    {
        symlink('.', $this->root . '/here');
        symlink((string)realpath($this->root), $this->root . '/absolute-here');

        $this->assertSame(ProjectFile::OUTCOME_NOT_A_FILE, $this->read('here')->outcome);
        $this->assertSame(ProjectFile::OUTCOME_NOT_A_FILE, $this->read('absolute-here')->outcome);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function passwordSourceProvider(): array
    {
        return [
            'a well-known name in the root' => ['vault_pass.txt'],
            'another well-known name' => ['vault_password.txt'],
            "ansible.cfg's vault_password_file" => ['secrets/vault-password.txt'],
            "a script of ansible.cfg's vault_identity_list" => ['scripts/prod-vault.sh'],
            "a file of ansible.cfg's vault_identity_list" => ['secrets/dev.txt'],
            'a password file reached through a symlink' => ['password-link.txt'],
        ];
    }

    /**
     * @dataProvider passwordSourceProvider
     */
    public function testAVaultPasswordSourceIsRefused(string $path): void
    {
        $this->put($this->root, 'ansible.cfg', "[defaults]\nvault_password_file = secrets/vault-password.txt\n"
            . "vault_identity_list = dev@secrets/dev.txt, prod@scripts/prod-vault.sh\n");
        $this->put($this->root, 'vault_pass.txt', "plaintext-password\n");
        $this->put($this->root, 'vault_password.txt', "plaintext-password\n");
        $this->put($this->root, 'secrets/vault-password.txt', "plaintext-password\n");
        $this->put($this->root, 'secrets/dev.txt', "plaintext-password\n");
        $this->put($this->root, 'scripts/prod-vault.sh', "#!/bin/sh\necho plaintext-password\n", 0755);
        symlink('secrets/vault-password.txt', $this->root . '/password-link.txt');

        $file = $this->read($path);

        $this->assertSame(ProjectFile::OUTCOME_PASSWORD_SOURCE, $file->outcome, $path);
        $this->assertSame(403, $file->httpStatus);
        $this->assertSame(ProjectFile::PASSWORD_SOURCE, $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $this->read('ansible.cfg')->outcome, 'ansible.cfg itself is shown');
    }

    /**
     * Regression: a NUL byte in a password source of the repository's
     * ansible.cfg made realpath() throw a ValueError, which read() did not
     * catch: every file of the project answered 500 instead of itself or
     * its refusal. The source names no file; the other sources are still
     * refused.
     */
    public function testANulByteInAPasswordSourceOfAnsibleCfgLeavesTheFilesReadable(): void
    {
        $this->put($this->root, 'ansible.cfg', "[defaults]\nvault_password_file = a\0b.txt\n"
            . "vault_identity_list = dev@secrets/dev\0.txt, prod@secrets/prod.txt\n");
        $this->put($this->root, 'secrets/prod.txt', "plaintext-password\n");

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $this->read('site.yml')->outcome);
        $this->assertSame(self::PLAYBOOK, $this->read('site.yml')->content);
        $this->assertSame(ProjectFile::OUTCOME_PASSWORD_SOURCE, $this->read('secrets/prod.txt')->outcome);
    }

    /**
     * Regression: the reader read ansible.cfg with is_readable() and
     * file_get_contents(), whose warning the error handler turns into an
     * exception, so an ansible.cfg the web server may not read answered 500
     * for every file of the project. Then such a file had no settings, and
     * the password files and scripts it names were shown: only the
     * well-known names in the root were still refused. Which files are vault
     * password sources is not known while it cannot be read: every file of
     * the project is refused, the file it names, the well-known names,
     * ansible.cfg and every other file alike, until it can be read.
     */
    public function testAnAnsibleCfgTheWebServerMayNotReadRefusesEveryFile(): void
    {
        $this->put($this->root, 'ansible.cfg', "[defaults]\nvault_password_file = secrets/vault-password.txt\n", 0600);
        $this->put($this->root, 'secrets/vault-password.txt', "plaintext-password\n");
        $this->put($this->root, 'vault_pass.txt', "plaintext-password\n");
        $paths = ['secrets/vault-password.txt', 'site.yml', 'vault_pass.txt', 'ansible.cfg', 'missing.yml'];

        $files = self::unprivileged(fn (): array => array_map(fn (string $path): ProjectFile => $this->read($path), $paths));

        foreach ($files as $file) {
            $this->assertCfgUnreadable($file);
        }
        $this->assertSame(ProjectFile::OUTCOME_HIDDEN_PATH, $this->read('.git/config')->outcome, 'the checks of the path come first');
        // Read as root, the same ansible.cfg can be read: the files are shown again, and the file it names is refused.
        $this->assertSame(self::PLAYBOOK, $this->read('site.yml')->content);
        $this->assertSame(ProjectFile::OUTCOME_PASSWORD_SOURCE, $this->read('secrets/vault-password.txt')->outcome);
    }

    /**
     * Any entry named ansible.cfg in the root whose settings cannot be read
     * refuses every file; a root without one has no settings.
     *
     * @return array<string, array{0: string}>
     */
    public static function unreadableCfgProvider(): array
    {
        return [
            'a directory' => ['directory'],
            'a symlink out of the checkout' => ['outside'],
            'a dangling symlink' => ['dangling'],
            'a file larger than the reader of ansible.cfg takes' => ['oversized'],
        ];
    }

    /**
     * @dataProvider unreadableCfgProvider
     */
    public function testAnAnsibleCfgWhoseSettingsCannotBeReadRefusesEveryFile(string $kind): void
    {
        $settings = "[defaults]\nvault_password_file = secrets/vault-password.txt\n";
        $cfg = $this->root . '/ansible.cfg';
        $outside = $this->put(dirname($this->workspace), 'outside/ansible.cfg', $settings);
        $this->put($this->root, 'secrets/vault-password.txt', "plaintext-password\n");
        match ($kind) {
            'directory' => mkdir($cfg),
            'outside' => symlink($outside, $cfg),
            'dangling' => symlink('missing.cfg', $cfg),
            'oversized' => $this->put($this->root, 'ansible.cfg', $settings . '#' . str_repeat('-', 1000000) . "\n"),
        };

        $this->assertCfgUnreadable($this->read('secrets/vault-password.txt'));
        $this->assertCfgUnreadable($this->read('site.yml'));
    }

    /**
     * Opening a FIFO waits for a writer: one named ansible.cfg is never
     * opened (WritesToFifo), and its settings are not known.
     */
    public function testAnAnsibleCfgThatIsAFifoRefusesEveryFileAndIsNeverOpened(): void
    {
        $fifo = $this->root . '/ansible.cfg';
        $writer = self::fifoWithWriter($fifo, "[defaults]\nask_vault_pass = yes\n");
        try {
            $file = $this->read('site.yml');
            $this->assertFalse(self::fifoWasOpened($writer), 'the reader opened the FIFO');
        } finally {
            self::releaseFifo($fifo, $writer);
        }

        $this->assertCfgUnreadable($file);
    }

    /**
     * A sync that removes, replaces or adds ansible.cfg while the reader
     * reads it: the read finds none, but the root had one when the reader
     * looked for it, or has one now. Which files are password sources is not
     * known, so the file is refused; the reader of ansible.cfg opens it once
     * (RegularFile), and a sync can swap it between its check and its open
     * the same way.
     *
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function cfgChangedWhileReadProvider(): array
    {
        return [
            'removed after the reader looked for it' => [true, false],
            'swapped: gone when it was opened, there again after' => [true, true],
            'added while it was read' => [false, true],
        ];
    }

    /**
     * @dataProvider cfgChangedWhileReadProvider
     */
    public function testAnAnsibleCfgThatChangesWhileItIsReadRefusesTheFile(bool $before, bool $after): void
    {
        $settings = "[defaults]\nvault_password_file = secrets/vault-password.txt\n";
        $cfg = $this->root . '/ansible.cfg';
        $this->put($this->root, 'secrets/vault-password.txt', "plaintext-password\n");
        $reader = $this->readerWithHooks([
            'beforeCfg' => static function () use ($before, $cfg): void {
                if ($before) {
                    unlink($cfg);
                }
            },
            'afterCfg' => static function () use ($after, $cfg, $settings): void {
                if ($after) {
                    file_put_contents($cfg, $settings);
                }
            },
        ]);

        foreach (['secrets/vault-password.txt', 'site.yml'] as $path) {
            // The checkout as it is when the read begins: with ansible.cfg, or without.
            if ($before) {
                file_put_contents($cfg, $settings);
            } elseif (file_exists($cfg)) {
                unlink($cfg);
            }
            $this->assertCfgUnreadable($reader->read($this->project(), $path));
        }
    }

    /**
     * A root without ansible.cfg has no settings: its files are shown, and
     * only the well-known names in the root are password sources.
     */
    public function testACheckoutWithoutAnsibleCfgShowsItsFiles(): void
    {
        $this->put($this->root, 'secrets/vault-password.txt', "plaintext-password\n");
        $this->put($this->root, 'vault_pass.txt', "plaintext-password\n");

        $this->assertSame("plaintext-password\n", $this->read('secrets/vault-password.txt')->content);
        $this->assertSame(ProjectFile::OUTCOME_PASSWORD_SOURCE, $this->read('vault_pass.txt')->outcome);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notFoundProvider(): array
    {
        return [
            'no such file' => ['missing.yml'],
            'no such directory' => ['missing/site.yml'],
            'a file taken for a directory' => ['site.yml/tasks.yml'],
            'an encoded .. taken literally' => ['%2e%2e/x'],
            'an encoded .. as the whole path' => ['%2e%2e'],
        ];
    }

    /**
     * @dataProvider notFoundProvider
     */
    public function testAMissingFileIsNotFound(string $path): void
    {
        $file = $this->read($path);

        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $file->outcome, $path);
        $this->assertSame(404, $file->httpStatus);
        $this->assertSame(ProjectFile::FILE_NOT_FOUND, $file->reason);
        $this->assertSame(self::SHA1, $file->commit, 'the commit of the checkout it looked in');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function directoryProvider(): array
    {
        return [
            'a directory' => ['roles'],
            'a directory with a trailing slash' => ['roles/'],
            'the checkout itself' => ['/'],
            'the checkout itself as .' => ['.'],
        ];
    }

    /**
     * @dataProvider directoryProvider
     */
    public function testADirectoryIsNoFile(string $path): void
    {
        $this->put($this->root, 'roles/web/tasks/main.yml', "- name: web\n");

        $file = $this->read($path);

        $this->assertSame(ProjectFile::OUTCOME_NOT_A_FILE, $file->outcome, $path);
        $this->assertSame(422, $file->httpStatus);
        $this->assertSame(ProjectFile::NOT_REGULAR_FILE, $file->reason);
    }

    /**
     * Opening a FIFO waits for a writer: the reader refuses it by its type
     * before it opens anything (WritesToFifo: a reader that opened it would
     * show the writer's text instead of hanging).
     */
    public function testAFifoIsNoFileAndIsNeverOpened(): void
    {
        $fifo = $this->root . '/pipe.yml';
        $writer = self::fifoWithWriter($fifo, "- hosts: fifo\n");
        try {
            $file = $this->read('pipe.yml');
            $this->assertFalse(self::fifoWasOpened($writer), 'the reader opened the FIFO');
        } finally {
            self::releaseFifo($fifo, $writer);
        }

        $this->assertSame(ProjectFile::OUTCOME_NOT_A_FILE, $file->outcome);
        $this->assertSame(ProjectFile::NOT_REGULAR_FILE, $file->reason);
        $this->assertNull($file->content);
    }

    /**
     * Named as such, not as missing: the web server's user may not read it.
     */
    public function testAFileTheWebServerMayNotReadIsUnreadable(): void
    {
        $this->put($this->root, 'secret.yml', "db_password: plain\n", 0600);

        $file = self::unprivileged(fn (): ProjectFile => $this->read('secret.yml'));

        $this->assertSame(ProjectFile::OUTCOME_UNREADABLE, $file->outcome);
        $this->assertSame(404, $file->httpStatus);
        $this->assertSame(ProjectFile::FILE_UNREADABLE, $file->reason);
        $this->assertNull($file->content);
    }

    /**
     * regression (final review: a file the listing marks unreadable got
     * not_found): a directory the web server may list but not enter shows
     * its files in the listing, marked unreadable (ProjectFilesystemScanner);
     * reading one of them is unreadable too, not "no file at this path". A
     * name the directory does not list, and a file in a directory the web
     * server may neither list nor enter, stay not found.
     */
    public function testRegressionAFileInADirectoryTheWebServerMayListButNotEnterIsUnreadable(): void
    {
        $this->put($this->root, 'locked/site.yml', self::PLAYBOOK);
        $this->put($this->root, 'closed/site.yml', self::PLAYBOOK);
        chmod($this->root . '/locked', 0744);
        chmod($this->root . '/closed', 0700);
        try {
            $files = self::unprivileged(fn (): array => [
                'listed' => $this->read('locked/site.yml'),
                'not listed' => $this->read('locked/other.yml'),
                'neither listed nor entered' => $this->read('closed/site.yml'),
            ]);
        } finally {
            chmod($this->root . '/locked', 0755);
            chmod($this->root . '/closed', 0755);
        }

        $this->assertSame(ProjectFile::OUTCOME_UNREADABLE, $files['listed']->outcome);
        $this->assertSame(404, $files['listed']->httpStatus);
        $this->assertSame(ProjectFile::FILE_UNREADABLE, $files['listed']->reason);
        $this->assertNull($files['listed']->content);
        foreach (['not listed', 'neither listed nor entered'] as $case) {
            $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $files[$case]->outcome, $case);
            $this->assertSame(ProjectFile::FILE_NOT_FOUND, $files[$case]->reason, $case);
        }
    }

    /**
     * A sync removes a file between the reader's check of its type and its
     * open: it is gone, not unreadable.
     */
    public function testAFileRemovedBeforeItIsOpenedIsNotFound(): void
    {
        $reader = $this->readerBeforeOpen(static function (string $path): void {
            unlink($path);
        });

        $file = $reader->read($this->project(), 'site.yml');

        $this->assertSame(ProjectFile::OUTCOME_NOT_FOUND, $file->outcome);
        $this->assertSame(ProjectFile::FILE_NOT_FOUND, $file->reason);
    }

    public function testAFileReplacedByADirectoryBeforeItIsOpenedIsNoFile(): void
    {
        $reader = $this->readerBeforeOpen(static function (string $path): void {
            unlink($path);
            mkdir($path);
        });

        $this->assertSame(ProjectFile::OUTCOME_NOT_A_FILE, $reader->read($this->project(), 'site.yml')->outcome);
    }

    /**
     * Regression: ProjectFilePath::resolve() checks the path one segment at
     * a time, and the reader opens it afterwards: a sync that swapped a
     * directory of the path, or the file, for a symlink out of the checkout
     * in between made the open reach the file outside, which was shown. The
     * file the reader opened must be the one at the path it checked, with
     * no symlink on it (its real path, its device and inode), also when the
     * symlink is gone again once the file is open.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function swappedForASymlinkProvider(): array
    {
        return [
            'a directory of the path' => ['roles', false],
            'a directory of the path, swapped back once the file is open' => ['roles', true],
            'the file' => ['roles/main.yml', false],
            'the file, swapped back once it is open' => ['roles/main.yml', true],
        ];
    }

    /**
     * @dataProvider swappedForASymlinkProvider
     */
    public function testAPathSwappedForASymlinkBeforeTheOpenIsNotShown(string $swapped, bool $back): void
    {
        $this->put($this->root, 'roles/main.yml', "- name: inside\n");
        $outside = dirname($this->workspace) . '/outside';
        $this->put($outside, 'main.yml', "secret: outside the checkout\n");
        $entry = $this->root . '/' . $swapped;
        $target = $swapped === 'roles' ? $outside : $outside . '/main.yml';
        $hooks = ['beforeOpen' => static function () use ($entry, $target): void {
            rename($entry, $entry . '.old');
            symlink($target, $entry);
        }];
        if ($back) {
            $hooks['afterOpen'] = static function () use ($entry): void {
                unlink($entry);
                rename($entry . '.old', $entry);
            };
        }

        $file = $this->readerWithHooks($hooks)->read($this->project(), 'roles/main.yml');

        $this->assertSame(ProjectFile::OUTCOME_SYNCING, $file->outcome);
        $this->assertSame(409, $file->httpStatus);
        $this->assertSame(ProjectFile::CHECKOUT_CHANGED, $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(self::SHA1, $file->commit);
    }

    /**
     * PHP keeps the real path of each path it resolved (its realpath cache,
     * for realpath_cache_ttl seconds), and the open resolves the path first:
     * a sync, in another process, that swaps a directory of the path after
     * that but before the file is opened leaves the cache saying the path
     * is its own real path, while the open reaches the file outside. The
     * check asks realpath() past the cache.
     */
    public function testASwapAfterPhpResolvedThePathIsFoundToo(): void
    {
        $this->put($this->root, 'roles/main.yml', "- name: inside\n");
        $outside = dirname($this->workspace) . '/outside';
        $this->put($outside, 'main.yml', "secret: outside the checkout\n");
        $roles = $this->root . '/roles';
        $reader = $this->readerBeforeOpen(function (string $path) use ($roles, $outside): void {
            $this->assertSame($path, realpath($path));
            // Another process: PHP's own rename() and symlink() would clear this process's realpath cache.
            $sync = proc_open(['sh', '-c', 'mv "$1" "$1.old" && ln -s "$2" "$1"', 'sh', $roles, $outside], [], $pipes);
            $this->assertIsResource($sync);
            $this->assertSame(0, proc_close($sync));
        });

        $file = $reader->read($this->project(), 'roles/main.yml');

        $this->assertSame(ProjectFile::OUTCOME_SYNCING, $file->outcome);
        $this->assertSame(ProjectFile::CHECKOUT_CHANGED, $file->reason);
        $this->assertNull($file->content);
    }

    /**
     * A file a sync replaced by another regular file before it was opened is
     * the file at its path: it is shown (the commit check refuses it when
     * the sync moved the checkout to another commit meanwhile).
     */
    public function testAFileReplacedByAnotherFileBeforeItIsOpenedIsShown(): void
    {
        $reader = $this->readerBeforeOpen(static function (string $path): void {
            unlink($path);
            file_put_contents($path, "- hosts: new\n");
        });

        $this->assertSame("- hosts: new\n", $reader->read($this->project(), 'site.yml')->content);
    }

    /**
     * The SPL calls of the reader throw a ValueError for a path with a NUL
     * byte, not the RuntimeException they throw for one they cannot use. No
     * path the reader takes has one; should one get there, it names no file
     * instead of answering 500.
     */
    public function testASplCallGivenANulByteNamesNoFile(): void
    {
        $nul = $this->root . "/site.yml\0";

        $this->assertNull((new \ReflectionMethod(ProjectFilePath::class, 'linkTarget'))->invoke(null, $nul));
        $this->assertNull((new \ReflectionMethod(ProjectFileReader::class, 'typeOf'))->invoke(null, $nul));
        $this->assertSame('site.yml' . "\0", ProjectFilePath::resolve($this->root, "site.yml\0"));
        $reader = $this->readerBeforeOpen(static function (string $path): void {
            new \SplFileObject($path . "\0", 'rb');
        });
        $file = $reader->read($this->project(), 'site.yml');
        $this->assertSame(ProjectFile::OUTCOME_UNREADABLE, $file->outcome, 'the file is there, but could not be opened');
        $this->assertNull($file->content);
    }

    public function testAFileOfTheLimitIsShownAndOneByteMoreIsTooLarge(): void
    {
        $this->put($this->root, 'limit.yml', str_repeat("a\n", ProjectFile::MAX_BYTES / 2));
        $this->put($this->root, 'large.yml', str_repeat("a\n", ProjectFile::MAX_BYTES / 2) . 'b');

        $limit = $this->read('limit.yml');
        $large = $this->read('large.yml');

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $limit->outcome);
        $this->assertSame(524288, $limit->bytes);
        $this->assertSame(ProjectFile::OUTCOME_TOO_LARGE, $large->outcome);
        $this->assertSame(413, $large->httpStatus);
        $this->assertSame(sprintf(ProjectFile::FILE_TOO_LARGE, 524289, 524288), $large->reason);
        $this->assertSame('The file has 524289 bytes; the reader shows files of up to 524288 bytes.', $large->reason);
        $this->assertSame(524289, $large->bytes);
        $this->assertNull($large->content);
    }

    /**
     * A file far beyond the limit is refused with its size, read no further
     * than the limit (a sparse file of 3 GiB here).
     */
    public function testAHugeFileIsNamedWithItsSize(): void
    {
        $handle = fopen($this->root . '/huge.yml', 'w');
        $this->assertIsResource($handle);
        ftruncate($handle, 3221225472);
        fclose($handle);

        $file = $this->read('huge.yml');

        $this->assertSame(ProjectFile::OUTCOME_TOO_LARGE, $file->outcome);
        $this->assertSame(sprintf(ProjectFile::FILE_TOO_LARGE, 3221225472, ProjectFile::MAX_BYTES), $file->reason);
        $this->assertSame(3221225472, $file->bytes);
    }

    public function testANulByteInTheFirst8192BytesMakesAFileBinary(): void
    {
        $this->put($this->root, 'image.png', "\x89PNG\r\n\x1A\n\0\0\0\rIHDR");
        $this->put($this->root, 'late-nul.txt', str_repeat('a', 8191) . "\0");
        $this->put($this->root, 'after-the-probe.txt', str_repeat('a', 8192) . "\0");

        $binary = $this->read('image.png');

        $this->assertSame(ProjectFile::OUTCOME_BINARY, $binary->outcome);
        $this->assertSame(415, $binary->httpStatus);
        $this->assertSame(sprintf(ProjectFile::BINARY_FILE, 8192), $binary->reason);
        $this->assertSame('The file is binary: it has a NUL byte in its first 8192 bytes.', $binary->reason);
        $this->assertNull($binary->content);
        $this->assertSame(ProjectFile::OUTCOME_BINARY, $this->read('late-nul.txt')->outcome);
        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $this->read('after-the-probe.txt')->outcome);
    }

    public function testAManualProjectIsNotRead(): void
    {
        $directory = $this->newTree();
        $this->put($directory, 'site.yml', self::PLAYBOOK);

        $file = $this->reader->read($this->project(Project::SCM_TYPE_MANUAL, Project::STATUS_SYNCED, $directory), 'site.yml');

        $this->assertSame(ProjectFile::OUTCOME_NOT_SYNCED, $file->outcome);
        $this->assertSame(409, $file->httpStatus);
        $this->assertSame(ProjectFile::MANUAL_PROJECT, $file->reason);
        $this->assertNull($file->content);
        $this->assertNull($file->commit);
    }

    public function testAGitProjectWithoutItsCheckoutIsNotSynced(): void
    {
        $file = $this->reader->read($this->project(Project::SCM_TYPE_GIT, Project::STATUS_NEW, null, 8), 'site.yml');

        $this->assertSame(ProjectFile::OUTCOME_NOT_SYNCED, $file->outcome);
        $this->assertSame(409, $file->httpStatus);
        $this->assertSame(ProjectFile::NO_CHECKOUT, $file->reason);
        $this->assertNull($file->commit);
    }

    /**
     * regression (final review: a git project that never synced showed a
     * stale directory): before its first sync a git project has no
     * checkout of its own, whatever directory is at its path, such as the
     * checkout of a deleted project with the same ID after a restore of the
     * database: not_synced, before the directory is looked at.
     */
    public function testRegressionAGitProjectThatNeverSyncedIsNotReadWhateverItsDirectoryHolds(): void
    {
        $this->assertFileExists($this->root . '/site.yml');

        foreach ([Project::STATUS_NEW, Project::STATUS_ERROR] as $status) {
            $file = $this->reader->read($this->project(Project::SCM_TYPE_GIT, $status, null, self::PROJECT_ID, null), 'site.yml');

            $this->assertSame(ProjectFile::OUTCOME_NOT_SYNCED, $file->outcome, $status);
            $this->assertSame(409, $file->httpStatus, $status);
            $this->assertSame(ProjectFile::NO_CHECKOUT, $file->reason, $status);
            $this->assertNull($file->content, $status);
            $this->assertNull($file->commit, $status);
        }
    }

    public function testNothingIsReadWhileTheProjectSyncs(): void
    {
        $file = $this->reader->read($this->project(Project::SCM_TYPE_GIT, Project::STATUS_SYNCING), 'site.yml');

        $this->assertSame(ProjectFile::OUTCOME_SYNCING, $file->outcome);
        $this->assertSame(409, $file->httpStatus);
        $this->assertSame(ProjectFile::SYNC_RUNNING, $file->reason);
        $this->assertNull($file->content);
    }

    /**
     * A sync that moved the checkout to another commit while the file was
     * read may have changed it half-way: the text is not shown.
     */
    public function testAFileReadWhileTheCommitChangedIsNotShown(): void
    {
        $reader = $this->readerBeforeOpen(function (): void {
            file_put_contents($this->root . '/.git/refs/heads/main', self::OTHER_SHA1 . "\n");
        });

        $file = $reader->read($this->project(), 'site.yml');

        $this->assertSame(ProjectFile::OUTCOME_SYNCING, $file->outcome);
        $this->assertSame(409, $file->httpStatus);
        $this->assertSame(ProjectFile::CHECKOUT_CHANGED, $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(self::SHA1, $file->commit, 'the commit the read started at');
    }

    public function testACheckoutWithoutACommitIsStillRead(): void
    {
        unlink($this->root . '/.git/refs/heads/main');

        $file = $this->read('site.yml');

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome);
        $this->assertNull($file->commit);
    }

    public function testInlineVaultValuesAreMaskedAndCounted(): void
    {
        $yaml = self::fixtureContent('inline.yml');
        $this->put($this->root, 'group_vars/all.yml', $yaml);

        $file = $this->read('group_vars/all.yml');
        $lines = explode("\n", (string)$file->content);

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome);
        $this->assertSame(6, $file->maskedValues);
        $this->assertSame(6, substr_count((string)$file->content, VaultValueMasker::MARKER));
        $this->assertStringNotContainsString('$ANSIBLE_VAULT', (string)$file->content);
        $this->assertStringNotContainsString('3631366537333639', (string)$file->content);
        $this->assertCount(count(explode("\n", $yaml)), $lines, 'every line keeps its number');
        $this->assertSame('db_password: !vault |', $lines[2]);
        $this->assertSame('          [vault-encrypted]', $lines[3]);
        $this->assertSame(['', '', '', ''], array_slice($lines, 4, 4));
        $this->assertSame('api:', $lines[8]);
        $this->assertSame('    shell: /bin/bash', $lines[40]);
        $this->assertSame('plain: not encrypted', $lines[48]);
        $this->assertFalse($file->wholeFileVault);
    }

    public function testAFoldedVaultValueIsMaskedToo(): void
    {
        $this->put($this->root, 'vars.yml', "a: !vault >\n  \$ANSIBLE_VAULT;1.1;AES256\n  6162\n\n  6364\nb: 1\n");

        $file = $this->read('vars.yml');

        $this->assertSame("a: !vault >\n  [vault-encrypted]\n\n\n\nb: 1\n", $file->content);
        $this->assertSame(1, $file->maskedValues);
    }

    public function testATagWithoutCiphertextIsNoMaskedValue(): void
    {
        $this->put($this->root, 'vars.yml', "a: !vault |\nb: 1\n");

        $file = $this->read('vars.yml');

        $this->assertSame("a: !vault |\nb: 1\n", $file->content);
        $this->assertSame(0, $file->maskedValues);
    }

    /**
     * regression (final review: vault ciphertext outside `!vault |` and
     * `!vault >` blocks was shown): a quoted value over several lines and a
     * JSON vars file, which has no `!vault` tag, are masked and counted,
     * every line kept (VaultEnvelopeMaskerTest has every form).
     */
    public function testRegressionVaultCiphertextOutsideBlocksIsMaskedAndCounted(): void
    {
        $hex = '36313665373336393663373536643635326436363639373837343735373236353264363936653663';
        $this->put($this->root, 'group_vars/all.json', "{\n  \"db\": {\"__ansible_vault\": \"\$ANSIBLE_VAULT;1.1;AES256\\n{$hex}\"}\n}\n");
        $this->put($this->root, 'vars.yml', "a: !vault \"\$ANSIBLE_VAULT;1.1;AES256\r\n  {$hex}\r\n  {$hex}\"\r\nb: 1\r\n");

        $json = $this->read('group_vars/all.json');
        $yaml = $this->read('vars.yml');

        $this->assertSame("{\n  \"db\": {\"__ansible_vault\": \"" . VaultValueMasker::MARKER . "\"}\n}\n", $json->content);
        $this->assertSame(1, $json->maskedValues);
        $this->assertSame("a: !vault \"" . VaultValueMasker::MARKER . "\n\n  \"\nb: 1\n", $yaml->content);
        $this->assertSame(1, $yaml->maskedValues);
        $this->assertStringNotContainsString($hex, (string)$json->content . (string)$yaml->content);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function wholeFileVaultProvider(): array
    {
        return [
            'a vault file' => [''],
            'with a byte order mark' => ["\xEF\xBB\xBF"],
            'after blank lines' => ["\n\n"],
        ];
    }

    /**
     * @dataProvider wholeFileVaultProvider
     */
    public function testAWholeFileVaultIsShownWithoutItsContent(string $before): void
    {
        $vault = $before . self::fixtureContent('file-1.1.yml');
        $this->put($this->root, 'group_vars/all/vault.yml', $vault);

        $file = $this->read('group_vars/all/vault.yml');

        $this->assertSame(ProjectFile::OUTCOME_VAULT_FILE, $file->outcome);
        $this->assertSame(200, $file->httpStatus);
        $this->assertTrue($file->wholeFileVault);
        $this->assertTrue($file->isAnswered(), 'answered with 200, as a vault badge');
        $this->assertFalse($file->hasContent(), 'without its content');
        $this->assertSame(ProjectFile::WHOLE_FILE_VAULT, $file->reason);
        $this->assertNull($file->content);
        $this->assertSame(strlen($vault), $file->bytes);
        $this->assertSame(self::SHA1, $file->commit);
        $this->assertSame('yaml', $file->language);
    }

    public function testTheCredentialsOfAUrlAreRedacted(): void
    {
        $this->put($this->root, 'requirements.yml', "- src: https://user:tok@host/x.git\n  scm: git\n");

        $file = $this->read('requirements.yml');

        $this->assertSame("- src: https://***@host/x.git\n  scm: git\n", $file->content);
        $this->assertStringNotContainsString('tok', (string)$file->content);
    }

    public function testInvalidUtf8IsScrubbed(): void
    {
        $this->put($this->root, 'latin1.yml', "name: caf\xE9\n");

        $file = $this->read('latin1.yml');

        $this->assertSame("name: caf?\n", $file->content);
        $this->assertTrue(mb_check_encoding((string)$file->content, 'UTF-8'));
        $this->assertSame(11, $file->bytes, 'the size of the file as it is');
    }

    /**
     * The page numbers the lines of the text: a byte order mark is left out
     * and CRLF and CR line ends become LF, so each line keeps the number
     * Ansible and git give it, the masked ones included.
     */
    public function testLineEndsAndAByteOrderMarkKeepTheLineCount(): void
    {
        $this->put($this->root, 'crlf.yml', "\xEF\xBB\xBFa: 1\r\nb: !vault |\r\n  \$ANSIBLE_VAULT;1.1;AES256\r\n  6162\r\nc: 3\r\n");
        $this->put($this->root, 'cr.yml', "a: 1\rb: 2\r");

        $crlf = $this->read('crlf.yml');

        $this->assertSame("a: 1\nb: !vault |\n  [vault-encrypted]\n\nc: 3\n", $crlf->content);
        $this->assertSame(1, $crlf->maskedValues);
        $this->assertSame("a: 1\nb: 2\n", $this->read('cr.yml')->content);
    }

    public function testAnEmptyFileIsShown(): void
    {
        $this->put($this->root, 'empty.yml', '');

        $file = $this->read('empty.yml');

        $this->assertSame(ProjectFile::OUTCOME_SHOWN, $file->outcome);
        $this->assertSame('', $file->content);
        $this->assertSame(0, $file->bytes);
    }

    /**
     * Without a checkout of its own the reader reads through the
     * application's projectCheckout, as it is at each call.
     */
    public function testTheApplicationComponentReadsThroughTheApplicationsCheckout(): void
    {
        $this->swapComponent('projectCheckout', $this->checkout);

        $reader = \Yii::$app->get('projectFileReader');

        $this->assertInstanceOf(ProjectFileReader::class, $reader);
        $this->assertSame(self::PLAYBOOK, $reader->read($this->project(), 'site.yml')->content);
    }

    private function read(mixed $path): ProjectFile
    {
        return $this->reader->read($this->project(), $path);
    }

    private function project(
        string $scmType = Project::SCM_TYPE_GIT,
        string $status = Project::STATUS_SYNCED,
        ?string $localPath = null,
        int $id = self::PROJECT_ID,
        ?int $lastSyncedAt = self::LAST_SYNCED
    ): Project {
        $project = new Project();
        $project->setAttribute('id', $id);
        $project->scm_type = $scmType;
        $project->status = $status;
        $project->local_path = $localPath;
        $project->last_synced_at = $lastSyncedAt;

        return $project;
    }

    private function assertCfgUnreadable(ProjectFile $file): void
    {
        $this->assertSame(ProjectFile::OUTCOME_CFG_UNREADABLE, $file->outcome, $file->path);
        $this->assertSame(409, $file->httpStatus);
        $this->assertSame(ProjectFile::CFG_UNREADABLE, $file->reason);
        $this->assertNull($file->content);
        $this->assertFalse($file->isAnswered());
        $this->assertSame(self::SHA1, $file->commit);
    }

    /**
     * A reader that calls $beforeOpen with the absolute path of the file
     * right before it opens it.
     *
     * @param callable(string): void $beforeOpen
     */
    private function readerBeforeOpen(callable $beforeOpen): ProjectFileReader
    {
        return $this->readerWithHooks(['beforeOpen' => $beforeOpen]);
    }

    /**
     * A reader that calls each hook right before and after it opens the file
     * (beforeOpen, afterOpen: with the file's absolute path) and reads the
     * root's ansible.cfg (beforeCfg, afterCfg: with the checkout's root).
     *
     * @param array<string, callable(string): void> $hooks
     */
    private function readerWithHooks(array $hooks): ProjectFileReader
    {
        return new class ($hooks, ['checkout' => $this->checkout]) extends ProjectFileReader {
            /** @var array<string, callable(string): void> */
            private array $hooks;

            /**
             * @param array<string, callable(string): void> $hooks
             * @param array<string, mixed> $config
             */
            public function __construct(array $hooks, array $config)
            {
                $this->hooks = $hooks;
                parent::__construct($config);
            }

            protected function open(string $path): \SplFileObject
            {
                $this->call('beforeOpen', $path);
                $file = parent::open($path);
                $this->call('afterOpen', $path);

                return $file;
            }

            protected function readVaultSettings(string $root): ?AnsibleCfgVaultSettings
            {
                $this->call('beforeCfg', $root);
                $settings = parent::readVaultSettings($root);
                $this->call('afterCfg', $root);

                return $settings;
            }

            private function call(string $hook, string $path): void
            {
                if (isset($this->hooks[$hook])) {
                    ($this->hooks[$hook])($path);
                }
            }
        };
    }
}
