<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The bundled database of the development stack (docker-compose.yml), of the
 * prebuilt stack (docker-compose.prebuilt.yml) and of the deploy role
 * (ansilume_db_image) is one image, `mariadb:<major>.<minor>`: a line tag,
 * never the tag of a patch release, of a line at least OLDEST_LINE.
 *
 * Why a line tag: MariaDB ships the security fixes of a line in its patch
 * releases, 10.11.20 of 2026-11-16 with 13 CVEs of 10.11.19 (CVSS 4.4 to
 * 7.5), and every pull of `mariadb:10.11` brings the newest of them: the
 * quickstart's update, the manual update of the prebuilt images
 * (`docker compose pull`), step 2 of the manual source update
 * (`docker compose pull --ignore-buildable`) and the deploy role
 * (`pull: always`). A tag such as `mariadb:10.11.20` would keep every
 * installation on that release until the next release of Ansilume. Going
 * back to an older release of Ansilume keeps the newer patch release of the
 * line, as every release names the same tag. bin/diagnose warns about a
 * bundled database older than its MARIADB_MIN_VERSION, which a security
 * release of the line raises, and which has to be a release of this line.
 *
 * MariaDB 10.11 is a long-term support line, with community support until
 * 2028-02-16 (https://mariadb.org/about/#maintenance-policy, checked
 * 2026-12-07). Moving to another line (11.x) changes the data directory:
 * the new server upgrades it (mariadb-upgrade), and the older line cannot
 * use it afterwards, so there is no way back but a backup. Such a move needs
 * update notes in docs/updating.md, a section "## After updating from …"
 * that names the image of the new line, and a new OLDEST_LINE together with
 * every place this test reads.
 */
class MariadbImageTest extends TestCase
{
    use RendersDeployRole;

    /** The oldest MariaDB line the bundled database may run: a long-term support line with community support. */
    private const OLDEST_LINE = '10.11';

    /** The compose files of the repository, each with its one db service. */
    private const COMPOSE_FILES = ['docker-compose.yml', 'docker-compose.prebuilt.yml'];

    /** A line tag of the official image: mariadb:<major>.<minor>, nothing after it. */
    private const LINE_TAG = '/^mariadb:(\d+\.\d+)$/';

    /** The constant of bin/diagnose with the oldest release it accepts. */
    private const MIN_VERSION = '/^MARIADB_MIN_VERSION=(\d+\.\d+\.\d+)$/m';

    public function testRegressionEveryDatabaseIsTheSameLineTag(): void
    {
        $images = [];
        foreach (self::COMPOSE_FILES as $file) {
            $images[$file] = (string)($this->compose($file)['services']['db']['image'] ?? '');
        }
        $images['ansilume_db_image'] = $this->defaultImage();
        $images['the deploy role'] = (string)($this->renderDeployTemplate(false, ['ansilume_db_local' => true])['services']['db']['image'] ?? '');
        $images['the deploy role, prebuilt'] = (string)($this->renderDeployTemplate(true, ['ansilume_db_local' => true])['services']['db']['image'] ?? '');

        $this->assertCount(1, array_unique($images), (string)json_encode($images));
        $line = self::lineOf($images['ansilume_db_image']);
        $this->assertNotNull($line, "A line tag, mariadb:<major>.<minor>, so that every pull brings the newest patch release of the line: {$images['ansilume_db_image']}");
        $this->assertTrue(version_compare($line, self::OLDEST_LINE, '>='), "MariaDB {$line} is older than the oldest line, " . self::OLDEST_LINE);
    }

    /**
     * The check itself: only a line tag counts; the tag of a patch release,
     * a moving tag of another kind and a variant do not.
     */
    public function testOnlyALineTagCounts(): void
    {
        $this->assertSame('10.11', self::lineOf('mariadb:10.11'));
        $this->assertSame('11.4', self::lineOf('mariadb:11.4'));
        foreach (['mariadb:10.11.20', 'mariadb:10.11.20-jammy', 'mariadb:10.11-jammy', 'mariadb:lts', 'mariadb:latest', 'mariadb', 'mysql:8.4', 'docker.io/library/mariadb:10.11.19'] as $image) {
            $this->assertNull(self::lineOf($image), $image);
        }
    }

    /**
     * bin/diagnose warns about a bundled database older than its
     * MARIADB_MIN_VERSION: a release of the line the compose files name, at
     * least the release of the last security fixes, 10.11.20. A move of the
     * line without a new minimum would warn about every new installation.
     */
    public function testTheMinimumOfDiagnoseIsAReleaseOfTheLine(): void
    {
        $this->assertSame(1, preg_match(self::MIN_VERSION, $this->read('bin/diagnose'), $minimum), 'bin/diagnose sets MARIADB_MIN_VERSION=<major>.<minor>.<patch>');
        $line = (string)self::lineOf($this->defaultImage());

        $this->assertStringStartsWith($line . '.', $minimum[1], "MARIADB_MIN_VERSION {$minimum[1]} is a release of the line {$line}");
        $this->assertTrue(version_compare($minimum[1], '10.11.20', '>='), 'At least the release with the security fixes of 2026-11-16.');
    }

    public function testTheReadmeNamesTheLine(): void
    {
        $badge = 'badge/MariaDB-' . self::lineOf($this->defaultImage()) . '-';

        $this->assertStringContainsString($badge, $this->read('README.md'));
    }

    /**
     * Every line has update notes: a section "## After updating from …" of
     * docs/updating.md that names its image. A move of the line fails here
     * until its notes exist, which say that it cannot be taken back.
     */
    public function testTheLineHasUpdateNotes(): void
    {
        $this->assertTrue(self::hasUpdateNotes($this->read('docs/updating.md'), $this->defaultImage()), 'No section "## After updating from …" of docs/updating.md names `' . $this->defaultImage() . '`.');
    }

    /**
     * The check itself: a move to 11.4 without notes is found, and a
     * section in a code block counts for nothing.
     */
    public function testAMoveOfTheLineWithoutUpdateNotesIsFound(): void
    {
        $section = "## After updating from 2.20.0 or older: MariaDB 11.4\n\nIt runs `mariadb:11.4`.\n";

        $this->assertFalse(self::hasUpdateNotes($this->read('docs/updating.md'), 'mariadb:11.4'), 'the docs of today after a move to 11.4');
        $this->assertTrue(self::hasUpdateNotes($section, 'mariadb:11.4'));
        $this->assertFalse(self::hasUpdateNotes("```\n" . $section . "```\n", 'mariadb:11.4'), 'a heading in a code block');
        $this->assertFalse(self::hasUpdateNotes("## Rollback\n\nIt runs `mariadb:11.4`.\n", 'mariadb:11.4'), 'another section');
    }

    /**
     * The line of $image, null where it is no line tag of the official image.
     */
    private static function lineOf(string $image): ?string
    {
        return preg_match(self::LINE_TAG, $image, $line) === 1 ? $line[1] : null;
    }

    /**
     * Whether a section "## After updating from …" of the Markdown $notes
     * names `$image`; a line in a code block is no heading.
     */
    private static function hasUpdateNotes(string $notes, string $image): bool
    {
        $inCode = false;
        $inUpdate = false;
        foreach (preg_split('/\R/', $notes) ?: [] as $line) {
            if (!$inCode && str_starts_with($line, '## ')) {
                $inUpdate = str_starts_with($line, '## After updating from ');
                continue;
            }
            // A fence line opens or closes a code block.
            $inCode = $inCode !== (preg_match('/^\s*```/', $line) === 1);
            if ($inUpdate && str_contains($line, '`' . $image . '`')) {
                return true;
            }
        }

        return false;
    }

    private function defaultImage(): string
    {
        $defaults = Yaml::parseFile(dirname(__DIR__, 3) . '/deploy/roles/ansilume/defaults/main.yaml');
        $this->assertIsArray($defaults);

        return (string)($defaults['ansilume_db_image'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function compose(string $file): array
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 3) . '/' . $file);
        $this->assertIsArray($compose);

        return $compose;
    }

    private function read(string $file): string
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $this->assertIsString($text, "{$file} cannot be read.");

        return $text;
    }
}
