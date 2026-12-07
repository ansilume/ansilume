<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The images built on php:8.5 (Debian) take the security updates of their
 * Debian release when they are built: the instruction right after the FROM
 * of the stage that ships (the last one) upgrades the installed packages, as
 * the nginx image does with apk (NginxBaseImageTest). A builder stage
 * (composer) ships nothing and is left as it is.
 *
 * Regression: the release pipeline of 2.16.3 (2026-12-07) stopped at the
 * scan of the app and runner images: php:8.5-fpm and php:8.5-cli still had
 * OpenSSL 3.5.9-1~deb13u1 while Debian 13 had 3.5.10-1~deb13u1 with fixes of
 * high severity (CVE-2026-124709, CVE-2026-107494, CVE-2026-95692 and more),
 * and grype --only-fixed --fail-on high refused them. The official PHP
 * images are rebuilt only now and then, so they lag behind the fixes of
 * their distribution for days.
 */
class DebianPackageUpgradeTest extends TestCase
{
    /** What the instruction after the shipping stage's FROM runs. */
    public const UPGRADE = 'apt-get update && apt-get upgrade -y --no-install-recommends && rm -rf /var/lib/apt/lists/*';

    /**
     * @return array<string, array{0: string}>
     */
    public static function dockerfileProvider(): array
    {
        return [
            'the prebuilt app image' => ['docker/php/Dockerfile.prod'],
            'the runner image' => ['docker/runner/Dockerfile'],
            'the development image' => ['docker/php/Dockerfile'],
        ];
    }

    #[DataProvider('dockerfileProvider')]
    public function testRegressionTheShippedStageUpgradesItsDebianPackagesFirst(string $file): void
    {
        $dockerfile = (string)file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        preg_match_all('/^(FROM|RUN|COPY|ADD|ARG|ENV|WORKDIR|USER|EXPOSE|CMD|ENTRYPOINT)\s+(.*)$/m', $dockerfile, $instructions, PREG_SET_ORDER);
        $last = null;
        foreach ($instructions as $index => $instruction) {
            if ($instruction[1] === 'FROM') {
                $last = $index;
            }
        }
        $this->assertNotNull($last, "{$file} has a FROM");
        $this->assertMatchesRegularExpression('/^php:\d+\.\d+-(fpm|cli)\b/', trim($instructions[$last][2]), "{$file} ships a stage of the Debian PHP image");

        $next = array_values(array_filter(
            array_slice($instructions, $last + 1),
            static fn (array $instruction): bool => $instruction[1] !== 'ARG'
        ))[0] ?? null;
        $this->assertNotNull($next, "{$file}: an instruction follows the shipping stage's FROM");
        $this->assertSame(['RUN', self::UPGRADE], [$next[1], trim($next[2])], "{$file}: the first instruction of the shipping stage upgrades the Debian packages");
    }
}
