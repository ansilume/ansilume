<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The tools of the development stack (docker-compose.yml) and the E2E
 * suite's Playwright image.
 *
 * Regression: they ran from tags that moved or no longer did: MailHog from
 * mailhog/mailhog:latest, unmaintained since 2020 (CVE-2022-50908, amd64
 * only); adminer:4-standalone, which is no longer built (CVE-2026-25892 and
 * four more), with an auto-login that handed every visitor the database;
 * swagger-ui 5.17.14 on Alpine 3.19, past its end of life; and
 * mcr.microsoft.com/playwright:v1.52.0-noble beside "@playwright/test":
 * "^1.55.1" without a lock, whose npm install took whatever release was
 * newest and downloaded its browsers again.
 */
class DevelopmentImagesTest extends TestCase
{
    /** The images whose line a test of its own guards, by a line tag. */
    private const LINE_TAGS = [
        'nginx' => NginxBaseImageTest::class,
        'db' => MariadbImageTest::class,
        'redis' => RedisImageTest::class,
    ];

    /** A tag, then the digest of the image it named when it was pinned. */
    private const PINNED = '/^[a-z0-9.\/-]+:(?!latest@)[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$/';

    /**
     * Every image docker-compose.yml pulls, but those of the guarded lines,
     * names its tag and its digest, so that each update is a change of the
     * file that Dependabot proposes.
     */
    public function testEveryToolOfTheDevelopmentStackIsPinnedByDigest(): void
    {
        $pinned = [];
        foreach ($this->compose()['services'] as $name => $service) {
            if (!isset($service['image']) || isset(self::LINE_TAGS[$name])) {
                continue;
            }
            $this->assertMatchesRegularExpression(self::PINNED, $service['image'], "{$name}: a tag and its digest");
            $pinned[] = $name;
        }

        $this->assertSame(['adminer', 'mailhog', 'swagger'], $pinned);
    }

    /**
     * Mailpit replaced MailHog under its service name, which every .env
     * names (SMTP_HOST=mailhog), on the same ports.
     */
    public function testMailpitKeepsTheNameAndThePortsOfMailhog(): void
    {
        $service = $this->compose()['services']['mailhog'];

        $this->assertStringStartsWith('axllent/mailpit:', $service['image']);
        $this->assertSame(['${DEV_BIND_ADDRESS:-127.0.0.1}:${MAILHOG_PORT:-8025}:8025'], $service['ports']);
        $this->assertStringContainsString("SMTP_HOST=mailhog\n", (string)file_get_contents(dirname(__DIR__, 3) . '/.env.example'));
        $this->assertStringContainsString("SMTP_PORT=1025\n", (string)file_get_contents(dirname(__DIR__, 3) . '/.env.example'));
    }

    /**
     * Regression: Adminer logged in by itself with the database password of
     * its environment, so whoever reached its port had the database. Adminer
     * 5 and later cannot run it (its class moved into a namespace, and the
     * login form sends a token); the container gets no credential.
     */
    public function testRegressionAdminerHoldsNoCredential(): void
    {
        $service = $this->compose()['services']['adminer'];

        $this->assertSame(['ADMINER_DEFAULT_SERVER=${DB_HOST:-db}'], $service['environment']);
        $this->assertArrayNotHasKey('volumes', $service, 'no auto-login mounted over its index.php');
        $this->assertFileDoesNotExist(dirname(__DIR__, 3) . '/docker/adminer/index.php');
    }

    /**
     * The Playwright image, @playwright/test of package.json and the lock
     * are of one release: npm ci installs the lock, and the image's browsers
     * are those of that release, so the build downloads none.
     */
    public function testPlaywrightIsOneReleaseInTheImageThePackageAndTheLock(): void
    {
        $root = dirname(__DIR__, 3);
        $dockerfile = (string)file_get_contents($root . '/docker/playwright/Dockerfile');
        $this->assertSame(1, preg_match('/^FROM mcr\.microsoft\.com\/playwright:v(\d+\.\d+\.\d+)-noble@sha256:[0-9a-f]{64}$/m', $dockerfile, $from), 'the image by its tag and digest');
        $package = json_decode((string)file_get_contents($root . '/tests/e2e/package.json'), true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode((string)file_get_contents($root . '/tests/e2e/package-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($package);
        $this->assertIsArray($lock);

        $release = $from[1];
        $this->assertSame($release, $package['devDependencies']['@playwright/test'] ?? null, 'package.json pins the release of the image, without a range');
        foreach (['@playwright/test', 'playwright', 'playwright-core'] as $name) {
            $this->assertSame($release, $lock['packages']['node_modules/' . $name]['version'] ?? null, "package-lock.json locks {$name} {$release}");
        }
        $this->assertSame($release, $lock['packages']['']['devDependencies']['@playwright/test'] ?? null, 'the lock was made from this package.json');
    }

    public function testThePlaywrightImageInstallsTheLockAndNoBrowsers(): void
    {
        $dockerfile = (string)file_get_contents(dirname(__DIR__, 3) . '/docker/playwright/Dockerfile');

        $this->assertStringContainsString('COPY tests/e2e/package.json tests/e2e/package-lock.json ./', $dockerfile);
        $this->assertStringContainsString('RUN npm ci --ignore-scripts', $dockerfile);
        $this->assertStringNotContainsString('npm install', $dockerfile);
        $this->assertStringNotContainsString('playwright install', $dockerfile);
    }

    /**
     * Regression: COPY tests/e2e/ laid a node_modules of the host (an npm
     * install outside the image) over the one npm ci built from the lock,
     * and so did the results and reports of runs outside it. The build
     * context leaves them out, after .dockerignore takes tests/e2e/ back in.
     */
    public function testRegressionTheBuildContextLeavesOutWhatAnE2eRunOfTheHostLeaves(): void
    {
        $lines = array_map('trim', file(dirname(__DIR__, 3) . '/.dockerignore', FILE_IGNORE_NEW_LINES) ?: []);
        $included = array_search('!tests/e2e/', $lines, true);
        $this->assertIsInt($included, '.dockerignore takes tests/e2e/ back in');

        foreach (['tests/e2e/node_modules', 'tests/e2e/test-results', 'tests/e2e/playwright-report', 'tests/e2e/.auth'] as $path) {
            $excluded = array_search($path, $lines, true);
            $this->assertIsInt($excluded, "{$path} is left out of the build context");
            $this->assertGreaterThan($included, $excluded, "{$path} is left out after !tests/e2e/, which would take it back in");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function compose(): array
    {
        $compose = Yaml::parse((string)file_get_contents(dirname(__DIR__, 3) . '/docker-compose.yml'));
        $this->assertIsArray($compose);

        return $compose;
    }
}
