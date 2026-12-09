<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every image runs one Ansible toolchain from PyPI: the community package
 * `ansible` (its collections), the ansible-core it was released with and
 * ansible-lint, in the virtualenv /opt/ansible, its commands linked into
 * /usr/local/bin, every package
 * pinned with its hash in docker/ansible/requirements.txt, which pip-compile
 * makes from docker/ansible/requirements.in. The ansible-core line still gets
 * fixes, and each move of the line comes with update notes.
 *
 * Regression: up to 2.16.5 the images installed Debian trixie's `ansible`
 * 12.0.0 with ansible-core 2.19.11. 2.19 reached its end of life in November
 * 2026 and 2.19.11 lacked the fixes of 2.19.15 and later; ansible.posix 2.1.0
 * of that bundle had CVE-2026-11837 in authorized_key. The images also ran
 * `ansible-galaxy collection install --ignore-certs`, which downloaded
 * without TLS verification into /root/.ansible, where no job looked: the
 * collections the comments promised were never the ones jobs ran.
 * AnsibleToolchainRunTest checks the toolchain the test container runs.
 */
class AnsibleToolchainTest extends TestCase
{
    /** The oldest ansible-core line the images may run. */
    private const OLDEST_LINE = '2.22';

    /**
     * The end of life of each ansible-core line the images may run: the month
     * of the support matrix (docs.ansible.com, "Release and maintenance",
     * checked 2026-12-08), from its first day. The test fails from then on: a
     * line past its end of life gets no fix, as 2.19 got none after November
     * 2026 while the images still ran it. Add the next line with its date
     * when you move to it.
     */
    private const END_OF_LIFE = [
        '2.22' => '2028-05-01',
    ];

    private const DOCKERFILES = ['docker/php/Dockerfile', 'docker/php/Dockerfile.prod', 'docker/runner/Dockerfile'];

    private const REQUIREMENTS = 'docker/ansible/requirements.in';

    private const LOCK = 'docker/ansible/requirements.txt';

    /** The packages requirements.in pins to one version. */
    private const PINNED = ['ansible', 'ansible-core', 'ansible-lint'];

    private const VENV = 'python3 -m venv --system-site-packages /opt/ansible ';

    private const LINKS = 'ln -s /opt/ansible/bin/ansible* /usr/local/bin/';

    /**
     * The venv last on PATH, for ansible-lint only: first, its python3.13
     * would run the modules of a job on localhost instead of
     * /usr/bin/python3.13 (AnsibleToolchainRunTest).
     */
    private const PATH = 'ENV PATH="${PATH}:/opt/ansible/bin"';

    /** What no instruction of a Dockerfile may hold, with the reason. */
    private const REFUSED = [
        'ansible-galaxy' => 'collections come with the pinned `ansible` package; ansible-galaxy as root installed into /root/.ansible, which no job reads',
        '--ignore-certs' => 'it downloads without TLS verification',
        '--break-system-packages' => 'pip must not change the system interpreter: the image build failed on Debian\'s python3-cryptography',
        '/opt/ansible-lint' => 'ansible-lint lives in /opt/ansible, with the Ansible it lints for',
    ];

    /** Debian packages of Ansible, which the images no longer install. */
    private const DEBIAN_ANSIBLE = ['ansible', 'ansible-core'];

    /**
     * @return array<string, array{0: string}>
     */
    public static function dockerfileProvider(): array
    {
        $cases = [];
        foreach (self::DOCKERFILES as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    #[DataProvider('dockerfileProvider')]
    public function testRegressionTheImageRunsThePinnedAnsibleFromPyPi(string $file): void
    {
        $this->assertSame([], self::problemsOf(self::read($file)), $file);
    }

    public function testTheProblemsOfADockerfileAreFound(): void
    {
        $old = "RUN apt-get update && apt-get install -y \\\n    git \\\n    ansible \\\n    python3-venv \\\n"
            . "    && python3 -m venv --system-site-packages /opt/ansible-lint \\\n"
            . "    && /opt/ansible-lint/bin/pip install --no-cache-dir ansible-lint\n"
            . "# ansible-galaxy collection install --ignore-certs in a comment is no instruction\n"
            . "RUN ansible-galaxy collection install --force --ignore-certs community.general\n";

        $this->assertSame([
            'Debian\'s `ansible` is installed: Ansible comes from docker/ansible/requirements.txt.',
            'No virtualenv /opt/ansible: ' . self::VENV,
            'No pinned install: /opt/ansible/bin/pip install --require-hashes … -r /tmp/ansible-requirements.txt of COPY docker/ansible/requirements.txt /tmp/ansible-requirements.txt.',
            'No ' . self::LINKS . ': the runner and a job whose Token credential sets PATH find Ansible in /usr/local/bin.',
            'No ' . self::PATH . '.',
            'ansible-galaxy: ' . self::REFUSED['ansible-galaxy'] . '.',
            '--ignore-certs: ' . self::REFUSED['--ignore-certs'] . '.',
            '/opt/ansible-lint: ' . self::REFUSED['/opt/ansible-lint'] . '.',
        ], self::problemsOf($old));
        $this->assertSame([], self::problemsOf(self::read(self::DOCKERFILES[2])));
    }

    /**
     * The Debian Python libraries that modules and plugins of playbooks use
     * (pywinrm, kerberos, selinux …), which apt's `ansible` brought along up
     * to 2.16.5, are the same in every image.
     */
    public function testEveryImageInstallsTheSameDebianPythonLibraries(): void
    {
        $libraries = [];
        foreach (self::DOCKERFILES as $file) {
            $libraries[$file] = self::debianPythonLibrariesOf($file);
        }

        $this->assertCount(1, array_unique(array_map('json_encode', $libraries)), (string)json_encode($libraries));
        $this->assertContains('python3-winrm', reset($libraries));
        $this->assertContains('python3-jmespath', reset($libraries));
    }

    /**
     * The Debian Python libraries a Dockerfile installs, sorted, without
     * pip and venv; docs/runners.md installs the same on a runner without
     * Docker (RunnerWithoutDockerDocsContractTest).
     *
     * @return list<string>
     */
    public static function debianPythonLibrariesOf(string $file = 'docker/runner/Dockerfile'): array
    {
        $libraries = array_values(array_filter(
            self::aptPackagesOf(self::read($file)),
            static fn (string $package): bool => str_starts_with($package, 'python3-') && !in_array($package, ['python3-pip', 'python3-venv'], true)
        ));
        sort($libraries);

        return $libraries;
    }

    public function testRegressionTheLockPinsEveryPackageWithItsHash(): void
    {
        $lock = self::lockOf(self::read(self::LOCK));

        $this->assertNotEmpty($lock);
        foreach ($lock as $name => $entry) {
            $this->assertMatchesRegularExpression('/^\d+(\.\d+)*$/', $entry['version'], "{$name} is pinned to one release.");
            $this->assertNotSame(0, $entry['hashes'], "{$name} has no --hash: pip install --require-hashes refuses the lock.");
        }
    }

    public function testTheLockIsMadeFromTheRequirements(): void
    {
        $lock = self::lockOf(self::read(self::LOCK));
        $requirements = self::requirementsOf(self::read(self::REQUIREMENTS));

        $this->assertSame(self::PINNED, array_values(array_intersect(self::PINNED, array_keys(array_filter(
            $requirements,
            static fn (array $requirement): bool => $requirement['operator'] === '=='
        )))), 'requirements.in pins ansible, ansible-core and ansible-lint to one release each.');
        foreach ($requirements as $name => $requirement) {
            $this->assertArrayHasKey($name, $lock, self::LOCK . " lacks {$name}: make it anew (" . self::REQUIREMENTS . ').');
            if ($requirement['operator'] === '') {
                continue;
            }
            $this->assertTrue(
                version_compare($lock[$name]['version'], $requirement['version'], $requirement['operator']),
                self::LOCK . " has {$name} {$lock[$name]['version']}, but " . self::REQUIREMENTS . " asks for {$requirement['operator']}{$requirement['version']}: make it anew."
            );
        }
    }

    /** Dependabot proposes the updates of the toolchain, its security fixes among them. */
    public function testDependabotProposesUpdatesOfTheToolchain(): void
    {
        $config = Yaml::parse(self::read('.github/dependabot.yml'));
        $this->assertIsArray($config);
        $pip = array_values(array_filter(
            (array)($config['updates'] ?? []),
            static fn (array $update): bool => ($update['package-ecosystem'] ?? null) === 'pip'
        ));

        $this->assertCount(1, $pip);
        $this->assertSame('/' . dirname(self::LOCK), $pip[0]['directory'] ?? null);
    }

    /**
     * Regression (pull request #31 of 2026-12-08): Dependabot widened
     * requirements.in's `cryptography<51` to `<52` to propose 51.0.1, which
     * still starts every ansible command with the DSA deprecation warning
     * the cap keeps out of job logs. Every upper cap of requirements.in has
     * an ignore rule of the pip entry for the versions it keeps out.
     */
    public function testRegressionDependabotKeepsTheCapsOfTheRequirements(): void
    {
        $config = Yaml::parse(self::read('.github/dependabot.yml'));
        $this->assertIsArray($config);
        $ignored = [];
        foreach ((array)($config['updates'] ?? []) as $update) {
            if (($update['package-ecosystem'] ?? null) !== 'pip') {
                continue;
            }
            foreach ((array)($update['ignore'] ?? []) as $rule) {
                foreach ((array)($rule['versions'] ?? []) as $versions) {
                    $ignored[] = strtolower((string)($rule['dependency-name'] ?? '')) . ' ' . $versions;
                }
            }
        }

        $caps = array_filter(self::requirementsOf(self::read(self::REQUIREMENTS)), static fn (array $requirement): bool => $requirement['operator'] === '<');
        $this->assertArrayHasKey('cryptography', $caps, 'requirements.in caps cryptography.');
        foreach ($caps as $name => $requirement) {
            $this->assertContains("{$name} >={$requirement['version']}", $ignored, ".github/dependabot.yml ignores no {$name} >={$requirement['version']}: Dependabot would widen the cap of requirements.in.");
        }
    }

    public function testRegressionTheAnsibleCoreLineStillGetsFixes(): void
    {
        $line = self::coreLine();

        $this->assertTrue(version_compare($line, self::OLDEST_LINE, '>='), "ansible-core {$line} is older than " . self::OLDEST_LINE . '.');
        $this->assertArrayHasKey($line, self::END_OF_LIFE, "Add the end of life of ansible-core {$line} to END_OF_LIFE (docs.ansible.com, \"Release and maintenance\").");
        $this->assertLessThan(
            self::END_OF_LIFE[$line],
            gmdate('Y-m-d'),
            "ansible-core {$line} reached its end of life: move docker/ansible/requirements.in to a line that gets fixes, with update notes."
        );
    }

    /**
     * A move of the line names its ansible-core in a section "## After
     * updating from …" of docs/updating.md and in its Rollback, as the
     * collections and the Ansible behaviour that jobs see change with it.
     */
    public function testRegressionTheLineHasUpdateNotes(): void
    {
        $this->assertSame([], self::missingUpdateNotes(self::read('docs/updating.md'), self::coreLine()));
    }

    public function testAMoveOfTheLineWithoutUpdateNotesIsFound(): void
    {
        $notes = "## After updating from 2.16.5 or older: ansible-core 2.22\n\nText.\n\n## Rollback\n\nansible-core 2.22.\n";

        $this->assertSame([], self::missingUpdateNotes($notes, '2.22'));
        $this->assertSame([
            'No section "## After updating from …" of docs/updating.md names ansible-core 2.23.',
            'The Rollback of docs/updating.md does not name ansible-core 2.23.',
        ], self::missingUpdateNotes($notes, '2.23'));
    }

    /**
     * What keeps the Dockerfile $text from running the pinned toolchain.
     *
     * @return list<string>
     */
    private static function problemsOf(string $text): array
    {
        $instructions = self::instructionsOf($text);
        $problems = [];
        if (array_intersect(self::DEBIAN_ANSIBLE, self::aptPackagesOf($text)) !== []) {
            $problems[] = 'Debian\'s `ansible` is installed: Ansible comes from docker/ansible/requirements.txt.';
        }
        if (!str_contains($instructions, self::VENV)) {
            $problems[] = 'No virtualenv /opt/ansible: ' . self::VENV;
        }
        $pinned = preg_match('~^COPY docker/ansible/requirements\.txt (\S+)$~m', $instructions, $copy) === 1
            && preg_match('~/opt/ansible/bin/pip install [^\n]*--require-hashes[^\n]* -r ' . preg_quote($copy[1], '~') . '(\s|$)~', $instructions) === 1;
        if (!$pinned) {
            $problems[] = 'No pinned install: /opt/ansible/bin/pip install --require-hashes … -r /tmp/ansible-requirements.txt of COPY docker/ansible/requirements.txt /tmp/ansible-requirements.txt.';
        }
        if (!str_contains($instructions, self::LINKS)) {
            $problems[] = 'No ' . self::LINKS . ': the runner and a job whose Token credential sets PATH find Ansible in /usr/local/bin.';
        }
        if (!in_array(self::PATH, explode("\n", $instructions), true)) {
            $problems[] = 'No ' . self::PATH . '.';
        }
        foreach (self::REFUSED as $text => $reason) {
            if (str_contains($instructions, $text)) {
                $problems[] = "{$text}: {$reason}.";
            }
        }

        return $problems;
    }

    /**
     * The instructions of the Dockerfile $text, one per line: comments left
     * out, continued lines joined.
     */
    private static function instructionsOf(string $text): string
    {
        $lines = array_filter(
            preg_split('/\R/', $text) ?: [],
            static fn (string $line): bool => preg_match('/^\s*#/', $line) !== 1
        );

        return (string)preg_replace('/[ \t]*\\\\\n[ \t]*/', ' ', implode("\n", $lines));
    }

    /**
     * The packages of every apt-get install of the Dockerfile $text.
     *
     * @return list<string>
     */
    private static function aptPackagesOf(string $text): array
    {
        $packages = [];
        preg_match_all('/apt-get install ([^&\n]*)/', self::instructionsOf($text), $installs);
        foreach ($installs[1] as $install) {
            foreach (preg_split('/\s+/', trim($install)) ?: [] as $word) {
                if ($word !== '' && !str_starts_with($word, '-')) {
                    $packages[] = $word;
                }
            }
        }

        return $packages;
    }

    /**
     * The entries of the pip-compile lock $text: each package's version and
     * the number of its hashes.
     *
     * @return array<string, array{version: string, hashes: int}>
     */
    private static function lockOf(string $text): array
    {
        $lock = [];
        $name = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]*)==(\S+)/', $line, $entry) === 1) {
                $name = strtolower($entry[1]);
                $lock[$name] = ['version' => $entry[2], 'hashes' => 0];
            } elseif ($name !== null && preg_match('/^\s+--hash=sha256:[0-9a-f]{64}/', $line) === 1) {
                $lock[$name]['hashes']++;
            } elseif (preg_match('/^[^\s#]/', $line) === 1) {
                $lock['unpinned: ' . trim($line)] = ['version' => '', 'hashes' => 0];
                $name = null;
            }
        }

        return $lock;
    }

    /**
     * Review finding: a line of the regeneration command in the comment of
     * requirements.in lost its '#', which pip (and so pip-compile and
     * Dependabot) cannot read, and requirementsOf() skipped it.
     */
    public function testALineOfRequirementsThatIsNoRequirementFails(): void
    {
        $this->assertSame(['pip' => ['operator' => '', 'version' => '']], self::requirementsOf("# comment \\\n\npip\n"));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('requirements.in has a line that is no requirement: && chown x requirements.txt');
        self::requirementsOf("# make it anew: \\\n  && chown x requirements.txt\nansible==15.1.0\n");
    }

    /**
     * The requirements of requirements.in: each package with its operator
     * and version, both '' for a package without a version. Every line that
     * is neither blank nor a comment must be one.
     *
     * @return array<string, array{operator: string, version: string}>
     */
    private static function requirementsOf(string $text): array
    {
        $requirements = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]*)(?:\s*(==|<=|>=|<|>)\s*(\S+))?$/', $line, $match) !== 1) {
                self::fail("requirements.in has a line that is no requirement: {$line}");
            }
            $requirements[strtolower($match[1])] = ['operator' => $match[2] ?? '', 'version' => $match[3] ?? ''];
        }

        return $requirements;
    }

    /** The ansible-core line that requirements.in pins. */
    private static function coreLine(): string
    {
        $core = self::requirementsOf(self::read(self::REQUIREMENTS))['ansible-core']['version'] ?? '';
        self::assertSame(1, preg_match('/^(\d+\.\d+)\.\d+$/', $core, $line), "ansible-core is pinned to one release: {$core}");

        return $line[1];
    }

    /**
     * What docs/updating.md ($notes) lacks for the ansible-core $line: a
     * section "## After updating from …" that names it, and a Rollback that
     * names it.
     *
     * @return list<string>
     */
    private static function missingUpdateNotes(string $notes, string $line): array
    {
        $name = "ansible-core {$line}";
        $sections = preg_split('/^(?=## )/m', $notes) ?: [];
        $named = static fn (string $prefix): bool => array_filter(
            $sections,
            static fn (string $section): bool => str_starts_with($section, $prefix) && str_contains($section, $name)
        ) !== [];
        $missing = [];
        if (!$named('## After updating from ')) {
            $missing[] = "No section \"## After updating from …\" of docs/updating.md names {$name}.";
        }
        if (!$named("## Rollback\n")) {
            $missing[] = "The Rollback of docs/updating.md does not name {$name}.";
        }

        return $missing;
    }

    private static function read(string $file): string
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        self::assertIsString($text, "{$file} cannot be read.");

        return $text;
    }
}
