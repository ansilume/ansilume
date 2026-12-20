<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every image of the release pipeline upgrades the packages of its
 * distribution right after the FROM of the stage that ships
 * (NginxBaseImageTest, DebianPackageUpgradeTest), and the build job builds
 * with the GitHub Actions cache of its image and architecture. The upgrade
 * has to run in every run: a cached layer keeps the packages of the day it
 * was built, as long as the base image stays the same.
 *
 * Regression: the release scans of 2.18.0 and 2.19.0 (2026-12-18/19) failed
 * on busybox 1.37.0-r32 of the arm64 nginx image, which Alpine had not yet
 * rebuilt. Once Alpine had 1.37.0-r35 (2026-12-20), the re-run of 2.18.0
 * took `RUN apk upgrade --no-cache --ignore nginx` from the cache (`CACHED`),
 * shipped r32 again and failed its scan the same way; only deleting the
 * nginx caches of the tags made the upgrade run. The build job now hands
 * each Dockerfile a value of its own for every run and attempt
 * (`PACKAGE_UPGRADE_RUN`), declared in the shipping stage before the
 * upgrade: a RUN after an ARG whose value changed misses the cache.
 */
class ReleasePackageUpgradeCacheTest extends TestCase
{
    private const RELEASE = '.github/workflows/release.yml';

    private const ARG = 'PACKAGE_UPGRADE_RUN';

    private const VALUE = '${{ github.run_id }}-${{ github.run_attempt }}';

    /**
     * @return array<string, array{0: string}>
     */
    public static function releasedDockerfileProvider(): array
    {
        $files = [];
        foreach (self::buildJob()['strategy']['matrix']['target'] as $target) {
            $files[(string)$target['slug']] = [(string)$target['dockerfile']];
        }

        return $files;
    }

    public function testRegressionTheBuildHandsEveryRunAValueOfItsOwn(): void
    {
        $build = null;
        foreach (self::buildJob()['steps'] as $step) {
            if (str_starts_with((string)($step['uses'] ?? ''), 'docker/build-push-action@')) {
                $build = $step;
            }
        }
        $this->assertNotNull($build, 'The build job builds with docker/build-push-action.');
        $this->assertNotEmpty($build['with']['cache-from'] ?? null, 'The build reads the GitHub Actions cache, which is why the upgrade needs a value of its own.');

        $args = preg_split('/\R/', trim((string)($build['with']['build-args'] ?? ''))) ?: [];
        $this->assertContains(
            self::ARG . '=' . self::VALUE,
            array_map('trim', $args),
            'The build hands every run and attempt its own PACKAGE_UPGRADE_RUN, so that a re-run upgrades anew.'
        );
    }

    #[DataProvider('releasedDockerfileProvider')]
    public function testRegressionTheUpgradeOfTheShippedStageNeverComesFromTheCache(string $file): void
    {
        $dockerfile = (string)file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        preg_match_all('/^(FROM|RUN|COPY|ADD|ARG|ENV|WORKDIR|USER|EXPOSE|CMD|ENTRYPOINT)\s+(.*)$/m', $dockerfile, $matches, PREG_SET_ORDER);

        $last = null;
        foreach ($matches as $index => $instruction) {
            if ($instruction[1] === 'FROM') {
                $last = $index;
            }
        }
        $this->assertNotNull($last, "{$file} has a FROM");

        $declared = false;
        $upgrade = null;
        foreach (array_slice($matches, $last + 1) as $instruction) {
            if ($instruction[1] !== 'ARG') {
                $upgrade = $instruction;
                break;
            }
            $declared = $declared || trim($instruction[2]) === self::ARG;
        }

        $this->assertNotNull($upgrade, "{$file}: an instruction follows the shipping stage's FROM");
        $this->assertSame('RUN', $upgrade[1], "{$file}: the shipping stage starts with the package upgrade");
        $this->assertMatchesRegularExpression('/\b(apk upgrade|apt-get upgrade)\b/', $upgrade[2], "{$file}: the shipping stage starts with the package upgrade");
        $this->assertTrue($declared, "{$file}: the shipping stage declares ARG " . self::ARG . ' before its package upgrade, so that the upgrade never comes from the cache');
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildJob(): array
    {
        $workflow = Yaml::parseFile(dirname(__DIR__, 3) . '/' . self::RELEASE);

        return $workflow['jobs']['build'];
    }
}
