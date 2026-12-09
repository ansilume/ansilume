<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * .github/dependabot.yml proposes the updates of everything the repository
 * pins: the actions, the Ansible toolchain, the PHP packages and the images
 * of the Dockerfiles and the compose files.
 *
 * Regression: up to 2.17.0 it watched only the actions and the toolchain.
 * The images of the development stack aged unseen: swagger-ui 5.17.14 on an
 * Alpine past its end of life, adminer:4-standalone, which is no longer
 * built (CVE-2026-25892 and four more), MailHog, unmaintained since 2020,
 * and a Playwright image three releases behind its package.
 */
class DependabotConfigTest extends TestCase
{
    /** The lines of these images move only with update notes, which their tests require. */
    private const GUARDED_LINES = ['php', 'nginx', 'mariadb', 'redis'];

    public function testEveryEcosystemThatTheRepositoryPinsIsWatched(): void
    {
        $this->assertSame(
            ['github-actions', 'pip', 'composer', 'docker', 'docker-compose'],
            array_column($this->updates(), 'package-ecosystem')
        );
    }

    /** Each directory with a Dockerfile is watched, and none that has none. */
    public function testEveryDirectoryWithADockerfileIsWatched(): void
    {
        $root = dirname(__DIR__, 3);
        $directories = [];
        foreach (glob($root . '/docker/*/Dockerfile*') ?: [] as $dockerfile) {
            $directories[] = substr(dirname($dockerfile), strlen($root));
        }
        $directories = array_values(array_unique($directories));
        sort($directories);

        $this->assertNotSame([], $directories);
        $this->assertSame($directories, $this->update('docker')['directories'] ?? null);
    }

    /**
     * Of the images whose line a test guards only a patch tag is proposed,
     * in the Dockerfiles and in the compose files: a new line needs its
     * update notes, which a weekly pull request does not bring.
     */
    public function testTheGuardedLinesGetOnlyPatchUpdates(): void
    {
        foreach (['docker', 'docker-compose'] as $ecosystem) {
            $ignored = [];
            foreach ($this->update($ecosystem)['ignore'] ?? [] as $rule) {
                $types = $rule['update-types'] ?? [];
                sort($types);
                $ignored[$rule['dependency-name']] = $types;
            }
            foreach (self::GUARDED_LINES as $image) {
                $this->assertSame(
                    ['version-update:semver-major', 'version-update:semver-minor'],
                    $ignored[$image] ?? null,
                    "{$ecosystem}: {$image} moves its line only with update notes"
                );
            }
        }
    }

    /** A major release of a PHP package is a planned move, never a weekly update. */
    public function testComposerProposesNoMajorRelease(): void
    {
        $composer = $this->update('composer');

        $this->assertContains(
            ['dependency-name' => '*', 'update-types' => ['version-update:semver-major']],
            $composer['ignore'] ?? []
        );
        $this->assertSame('/', $composer['directory'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function updates(): array
    {
        $config = Yaml::parse((string)file_get_contents(dirname(__DIR__, 3) . '/.github/dependabot.yml'));
        $this->assertIsArray($config);
        $this->assertSame(2, $config['version'] ?? null);

        return $config['updates'];
    }

    /**
     * @return array<string, mixed>
     */
    private function update(string $ecosystem): array
    {
        foreach ($this->updates() as $update) {
            if ($update['package-ecosystem'] === $ecosystem) {
                return $update;
            }
        }
        $this->fail("No update of {$ecosystem}");
    }
}
