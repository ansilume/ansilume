<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Ansible toolchain of the image the tests run in (the app image of
 * docker/php/Dockerfile, built as the other images are, AnsibleToolchainTest)
 * is the one docker/ansible/requirements.in pins, starts without a word on
 * stderr, and shows its collections to www-data, the user of every job and
 * lint run.
 *
 * Regression: built from PyPI, cryptography 51 made every ansible command
 * start with a CryptographyDeprecationWarning (ansible-core 2.22.1 imports
 * DSA), which every job log would have shown, and ansible-lint printed
 * "WARNING: PATH altered to include /opt/ansible/bin" on every lint run while
 * the venv was not on PATH. Up to 2.16.5 the collections the images installed
 * landed in /root/.ansible, which no job read.
 */
class AnsibleToolchainRunTest extends TestCase
{
    private const REQUIREMENTS = 'docker/ansible/requirements.in';

    private const LOCK = 'docker/ansible/requirements.txt';

    /** The site-packages of the venv. */
    private const SITE_PACKAGES = '/opt/ansible/lib/python3.*/site-packages';

    /** Collections that docs/credentials.md names for the images. */
    private const COLLECTIONS = ['community.general', 'ansible.posix', 'community.crypto'];

    /** Where the collections of the `ansible` package are: in the venv, never in a home directory. */
    private const COLLECTIONS_PATH = '~^/opt/ansible/lib/python3\.\d+/site-packages/ansible_collections$~';

    /**
     * Each program Ansilume starts, with the first line of what it prints
     * for --version, %s standing for the pin of its package and {core} for that of ansible-core.
     *
     * @return array<string, array{0: list<string>, 1: string, 2: string}>
     */
    public static function programProvider(): array
    {
        return [
            'ansible-playbook' => [['ansible-playbook', '--version'], 'ansible-core', 'ansible-playbook [core %s]'],
            'ansible-inventory' => [['ansible-inventory', '--version'], 'ansible-core', 'ansible-inventory [core %s]'],
            'ansible-vault' => [['ansible-vault', '--version'], 'ansible-core', 'ansible-vault [core %s]'],
            'ansible-galaxy' => [['ansible-galaxy', '--version'], 'ansible-core', 'ansible-galaxy [core %s]'],
            'ansible-community' => [['ansible-community', '--version'], 'ansible', 'Ansible community version %s'],
            'ansible-lint' => [['ansible-lint', '--version'], 'ansible-lint', 'ansible-lint %s using ansible-core:{core}'],
        ];
    }

    /**
     * @param list<string> $command
     */
    #[DataProvider('programProvider')]
    public function testRegressionTheProgramIsThePinnedOneAndStartsWithoutAWarning(array $command, string $package, string $firstLine): void
    {
        $pins = self::pins();
        [$exitCode, $stdout, $stderr] = self::execute($command);

        $this->assertSame(0, $exitCode, implode(' ', $command) . ": {$stderr}");
        $this->assertSame('', $stderr, implode(' ', $command) . ' writes to stderr, as every job log and lint run would show it.');
        $expected = str_replace('{core}', $pins['ansible-core'], sprintf($firstLine, $pins[$package]));
        $this->assertStringStartsWith($expected, explode("\n", $stdout)[0]);
    }

    public function testRegressionWwwDataSeesTheCollectionsOfTheAnsiblePackage(): void
    {
        $home = sys_get_temp_dir() . '/ansible-home-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($home, 0777));
        chmod($home, 0777);
        try {
            $command = ['env', "ANSIBLE_HOME={$home}", 'ansible-galaxy', 'collection', 'list', '--format', 'json'];
            if (posix_geteuid() === 0) {
                array_unshift($command, 'gosu', 'www-data');
            }
            [$exitCode, $stdout, $stderr] = self::execute($command);
        } finally {
            self::removeTree($home);
        }

        $this->assertSame(0, $exitCode, $stderr);
        $paths = json_decode($stdout, true);
        $this->assertIsArray($paths, $stdout);
        $venv = preg_grep(self::COLLECTIONS_PATH, array_keys($paths));
        $this->assertCount(1, $venv, 'Collection paths: ' . implode(', ', array_keys($paths)));
        foreach (self::COLLECTIONS as $collection) {
            $this->assertArrayHasKey($collection, $paths[reset($venv)], "{$collection} is not in the `ansible` package.");
        }
    }

    /**
     * Interpreter discovery finds the system's Python for the modules of a
     * job on localhost, as before the toolchain moved to /opt/ansible, whose
     * python3.13 comes later on PATH (AnsibleToolchainTest::PATH): a pip
     * task there must not change the Ansible of the image.
     */
    public function testRegressionTheModulesOfLocalhostRunOnTheSystemPython(): void
    {
        [$exitCode, $stdout, $stderr] = self::execute(['ansible', 'localhost', '-i', 'localhost,', '-c', 'local', '-m', 'ansible.builtin.setup', '-a', 'filter=ansible_python']);

        $this->assertSame(0, $exitCode, $stdout . $stderr);
        $this->assertMatchesRegularExpression('~"executable": "/usr/bin/python3[.0-9]*"~', $stdout);
    }

    /**
     * What the update notes after 2.16.5 say (review finding): Ansible's
     * implicit localhost, a localhost the inventory does not name, runs its
     * modules on the Python that runs ansible-playbook, the venv's, as the
     * images up to 2.16.5 ran them on /usr/bin/python3.
     */
    public function testTheModulesOfTheImplicitLocalhostRunOnThePythonOfTheVenv(): void
    {
        [$exitCode, $stdout, $stderr] = self::execute(['ansible', 'localhost', '-i', 'other.example,', '-m', 'ansible.builtin.setup', '-a', 'filter=ansible_python']);

        $this->assertSame(0, $exitCode, $stdout . $stderr);
        $this->assertStringContainsString('"executable": "/opt/ansible/bin/python3"', $stdout);
    }

    /**
     * Regression: python3 -m venv puts Debian's pip (25.1.1) into the venv,
     * and the install of the lock with --ignore-installed laid the pinned
     * pip over it without removing it: its metadata stayed, so the image
     * held two pips and the release scan listed the advisories of 25.1.1.
     * Every package of the venv has one version, and pip that of the lock.
     */
    public function testRegressionEveryPackageOfTheVenvHasOneVersion(): void
    {
        $versions = [];
        foreach (glob(self::SITE_PACKAGES . '/*.dist-info') ?: [] as $dir) {
            $this->assertSame(1, preg_match('~/([^/]+)-([^-/]+)\.dist-info$~', $dir, $match), $dir);
            $versions[strtolower(str_replace('_', '-', $match[1]))][] = $match[2];
        }
        $this->assertArrayHasKey('ansible-core', $versions, 'The venv has ansible-core.');

        foreach ($versions as $package => $found) {
            $this->assertCount(1, $found, "The venv has {$package} " . implode(' and ', $found) . '.');
        }
        $lock = (string)file_get_contents(dirname(__DIR__, 3) . '/' . self::LOCK);
        $this->assertSame(1, preg_match('/^pip==(\S+)/m', $lock, $pip), self::LOCK . ' pins pip.');
        $this->assertSame([$pip[1]], $versions['pip'] ?? []);
    }

    /**
     * The versions requirements.in pins, by package.
     *
     * @return array<string, string>
     */
    private static function pins(): array
    {
        $text = (string)file_get_contents(dirname(__DIR__, 3) . '/' . self::REQUIREMENTS);
        preg_match_all('/^([a-z-]+)==(\S+)$/m', $text, $pins);

        return array_combine($pins[1], $pins[2]);
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string, 2: string}
     */
    private static function execute(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir());
        self::assertIsResource($process, implode(' ', $command) . ' does not start.');
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private static function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
