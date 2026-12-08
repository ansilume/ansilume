<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\TestCase;

/**
 * Every image takes the Composer binary from one line tag of the official
 * composer image (composer:<major>.<minor>), of a line that still gets
 * fixes. A line tag brings each patch release of the line with the next
 * build, as every build pulls (`pull: true`); the tag of a patch release
 * would keep its advisories.
 *
 * Regression: 2.16.4 built with composer:2.10, which got no more fixes once
 * 2.11.0 came out (2026-10-29): Composer 2.10.3 was affected by
 * GHSA-jhfp-4ppm-crmm (High, 8.8), which --no-scripts and --no-plugins do
 * not prevent, while the build stages of the prebuilt images run composer
 * install, and by four more advisories fixed in 2.11.2 and 2.11.3. Raise
 * OLDEST_LINE when Composer releases a new minor line, together with the
 * three Dockerfiles and the manual source update of docs/updating.md
 * (ManualSourceUpdateDocsContractTest).
 */
class ComposerImageTest extends TestCase
{
    private const OLDEST_LINE = '2.11';

    /** The Dockerfiles that copy the Composer binary in. */
    private const DOCKERFILES = ['docker/php/Dockerfile', 'docker/php/Dockerfile.prod', 'docker/runner/Dockerfile'];

    /** A use of the official composer image, by any of its names. */
    private const COMPOSER_IMAGE = '~^(?:docker\.io/)?(?:library/)?composer(?:[:@]\S+)?$~i';

    /** The line tag every Dockerfile uses. */
    private const LINE_TAG = '/^composer:(\d+\.\d+)$/';

    public function testRegressionEveryImageTakesComposerFromOneLineThatGetsFixes(): void
    {
        $images = [];
        foreach (self::DOCKERFILES as $file) {
            $found = self::composerImagesIn((string)file_get_contents(dirname(__DIR__, 3) . '/' . $file));
            $this->assertCount(1, $found, "{$file} takes the Composer binary from one composer image: " . implode(', ', $found));
            $images[$file] = $found[0];
        }

        $this->assertCount(1, array_unique($images), 'One Composer line for every image: ' . (string)json_encode($images));
        $image = reset($images);
        $this->assertSame(1, preg_match(self::LINE_TAG, $image, $line), "{$image} is a line tag, composer:<major>.<minor>, so that each build gets the line's patch releases.");
        $this->assertTrue(version_compare($line[1], self::OLDEST_LINE, '>='), "Composer {$line[1]} is older than the oldest line that still gets fixes, " . self::OLDEST_LINE);
    }

    /**
     * The reader finds the composer image in FROM and COPY --from, by every
     * name Docker Hub gives it, and leaves out comments, other images and a
     * stage named composer, which the prebuilt Dockerfiles have.
     */
    public function testTheComposerImagesOfADockerfileAreRead(): void
    {
        $dockerfile = "FROM php:8.5-cli AS composer\n# COPY --from=composer:2.6 /usr/bin/composer /usr/bin/composer\n"
            . "COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer\n"
            . "COPY --from=docker.io/library/composer:2 /usr/bin/composer /x\nFROM composer@sha256:abc AS c\n"
            . "COPY --from=composer /usr/bin/composer /y\nCOPY --from=composerx:1 /a /b\n";

        $this->assertSame(
            ['composer:2.10', 'docker.io/library/composer:2', 'composer@sha256:abc'],
            self::composerImagesIn($dockerfile)
        );
        $this->assertSame(0, preg_match(self::LINE_TAG, 'composer:2'));
        $this->assertSame(0, preg_match(self::LINE_TAG, 'composer:2.11.3'));
        $this->assertSame(1, preg_match(self::LINE_TAG, 'composer:2.11'));
    }

    /**
     * The composer images of the FROM and COPY --from instructions of $text,
     * in their order; a stage named composer is no image.
     *
     * @return list<string>
     */
    private static function composerImagesIn(string $text): array
    {
        $images = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*(FROM\s+(\S+)|COPY\s+--from=(\S+))/i', $line, $instruction) !== 1) {
                continue;
            }
            $image = ($instruction[3] ?? '') !== '' ? $instruction[3] : $instruction[2];
            if (preg_match(self::COMPOSER_IMAGE, $image) === 1 && !self::isStage($text, $image)) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /** Whether $name is a stage of $text (FROM … AS $name), which COPY --from names without pulling. */
    private static function isStage(string $text, string $name): bool
    {
        return preg_match('/^\s*FROM\s+\S+\s+AS\s+' . preg_quote($name, '/') . '\s*$/mi', $text) === 1;
    }
}
