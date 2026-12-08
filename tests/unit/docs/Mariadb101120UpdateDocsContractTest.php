<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Contract: the update notes of the release after 2.16.2 (docs/updating.md)
 * say that the bundled database gets MariaDB 10.11.20 with its security
 * fixes by every way of updating, how an operator sees the release it runs
 * (`mariadb --version`, and bin/diagnose in the words it prints, built from
 * its MARIADB_MIN_VERSION), how one that still runs an older 10.11 gets the
 * newest, in the form of each kind of installation, that the data stays in
 * its volume, that an external database is the operator's own, and that
 * going back needs nothing. What they say about the code is checked against
 * it: the line tag of the compose files and the deploy role, the volume, the
 * deploy role's pull, the quickstart's pull.
 *
 * Regression (2.16.3): an installation started without a pull kept MariaDB
 * 10.11.19, without the fixes of 10.11.20, and nothing said so.
 */
final class Mariadb101120UpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.16.2 or older: MariaDB 10.11.20';

    private const SECTION_ANCHOR = 'after-updating-from-2162-or-older-mariadb-101120';

    private const UPDATING = 'docs/updating.md';

    private const DIAGNOSE = 'bin/diagnose';

    private const RELEASE_NOTES = 'https://mariadb.com/docs/release-notes/community-server/10.11/10.11.20';

    private const CHECK = "```bash\ndocker compose exec db mariadb --version    # Distrib 10.11.20-MariaDB, or newer\n```";

    private const PULL = "```bash\ndocker compose pull db && docker compose up -d db\n```";

    private const PULL_QUICKSTART_SOURCE = "```bash\ndocker compose -f docker-compose.prebuilt.yml pull db && docker compose -f docker-compose.prebuilt.yml up -d db\n```";

    /**
     * The section follows the one of the release after 2.16.4, the one of
     * the release after 2.16.0 follows it, and the rollback links to it
     * under the anchor GitHub gives its heading.
     */
    public function testTheSectionFollowsTheReleaseAfter2164(): void
    {
        $this->assertUpdateSectionBetween(Composer211UpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, AnsiblePathsUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
        $this->assertMentions(
            'To roll back from the update after 2.16.2 (MariaDB 10.11.20 of the bundled database; no migration), pin 2.16.2: it needs nothing else, and the database stays on 10.11.20. See **Going back** at the end of [After updating from 2.16.2 or older](#' . self::SECTION_ANCHOR . ').',
            $this->flat(self::UPDATING, '## Rollback'),
            'the rollback'
        );
    }

    /**
     * The release the heading and the check name is the minimum of
     * bin/diagnose, and the image the section names is the line of the
     * compose files and the deploy role.
     */
    public function testTheSectionNamesTheMinimumOfDiagnoseAndTheLine(): void
    {
        $minimum = $this->minimum();
        $image = $this->lineTag();

        $this->assertStringEndsWith('MariaDB ' . $minimum, self::UPDATE_SECTION);
        $this->assertStringContainsString("Distrib {$minimum}-MariaDB, or newer", self::CHECK);
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $this->assertMentions("**The bundled database runs MariaDB {$minimum}.**", $section, self::UPDATE_SECTION);
        $this->assertMentions("Ansilume's compose files and the deploy role name the line, `{$image}`, not a release of it, so every pull brings the newest release of the line,", $section, self::UPDATE_SECTION);
        foreach (['docker-compose.yml', 'docker-compose.prebuilt.yml'] as $file) {
            $compose = Yaml::parseFile($this->root() . '/' . $file);
            $this->assertIsArray($compose);
            $this->assertSame($image, $compose['services']['db']['image'] ?? null, $file);
            $this->assertContains('db_data:/var/lib/mysql', $compose['services']['db']['volumes'] ?? [], "{$file}: the volume the section names");
        }
    }

    public function testTheSectionSaysWhatTheReleaseFixesAndThatEveryUpdatePullsIt(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        foreach (
            [
                'MariaDB 10.11.20 of 2026-11-16 (in the `mariadb:10.11` image since 2026-11-28) fixes 13 CVEs of 10.11.19, with CVSS scores from 4.4 to 7.5, such as CVE-2026-101796 and CVE-2026-101679 (see the [release notes](' . self::RELEASE_NOTES . ')).',
                'and every way of updating pulls it: the quickstart\'s update (`--update`, or **[2] Update**), which pulls every image, the manual update of the prebuilt images (`docker compose pull`), step 2 of the manual source update (`docker compose pull --ignore-buildable`), and the deploy role, which pulls at each run (`pull: always`).',
                'A database that was started without a pull, as by `docker compose up -d` alone, keeps the release it had: the tag `mariadb:10.11` that `docker compose ps` shows does not say which.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertMentions('docker compose pull --ignore-buildable', $this->read(self::UPDATING), 'the manual source update');
        $this->assertMentions('pull: always', $this->read('deploy/roles/ansilume/tasks/stack.yaml'), 'the deploy role');
        $this->assertMatchesRegularExpression('/^\s*\$COMPOSE_CMD \$COMPOSE_ARGS pull < \/dev\/null/m', $this->read('bin/quickstart'), 'the quickstart pulls every image');
    }

    /**
     * How to check, with the lines bin/diagnose prints, built from its own
     * text with its minimum: the operator reads them as diagnose prints them.
     */
    public function testTheSectionShowsHowToCheckInTheWordsOfDiagnose(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $minimum = $this->minimum();

        $this->assertStringContainsString(self::CHECK, $section);
        $ok = $this->diagnoseMessage('ok', 'MariaDB ${version} (service db)');
        $this->assertMentions('`' . str_replace(['${version}', '${MARIADB_MIN_VERSION}'], $minimum, $ok) . '`', $flat, self::UPDATE_SECTION);
        $external = $this->diagnoseMessage('info', 'No bundled database (service db)');
        $this->assertMentions('`' . $external . '`', $flat, self::UPDATE_SECTION);
        $this->assertMentions('or, for an older release, a warning with the commands that pull the newest 10.11, which the **Diagnosis Summary** repeats.', $flat, self::UPDATE_SECTION);
    }

    /**
     * The commands, in the form of each kind of installation: plain where
     * the install directory's docker-compose.yml runs the stack, with -f
     * where the quickstart made it from source (Redis810UpdateDocsContractTest
     * pins why); the data stays in its volume.
     */
    public function testTheSectionGivesTheCommandsForEachKindOfInstallation(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertStringContainsString(self::PULL, $section);
        $this->assertStringContainsString(self::PULL_QUICKSTART_SOURCE, $section);
        foreach (
            [
                'An installation the quickstart made from source, which runs `docker-compose.prebuilt.yml` and whose `.env` names no compose file, adds `-f docker-compose.prebuilt.yml` to both commands, as to each `docker compose` command:',
                'Every other installation runs the plain commands in its install directory: one the quickstart installed from the prebuilt images, one updated by hand with the downloaded `docker-compose.yml`, a source installation started from `docker-compose.yml`, and one of the deploy role, whose next run does the same.',
                'The data stays in the volume `db_data`: the update needs no migration of Ansilume, and no `mariadb-upgrade`, as the database stays on its line.',
                '**Your own image or tag:** a compose file or `ansilume_db_image` that names a release, such as `mariadb:10.11.19`, stays on it. Name the line, `mariadb:10.11`, as Ansilume\'s files do.',
                '**An external database** (`DB_HOST` names no bundled `db`, and `COMPOSE_PROFILES` leaves out `internal-db`, or the deploy role with `ansilume_db_local: false`) is yours to update: keep it on a supported MariaDB or MySQL release with its security fixes.',
                '**Going back.** Nothing to do: this release changes no image tag, no compose file and no schema, and going back to 2.16.2 (see [Rollback](#rollback)) keeps the database on 10.11.20, on which 2.16.2 runs as on every release of the line.',
                'Do not go back to an older release of MariaDB: it brings back the flaws that 10.11.20 fixes.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $flat, self::UPDATE_SECTION);
        }
        $this->assertStringContainsString(
            'pull db && ${4} up -d db (the data stays in its volume)',
            $this->read(self::DIAGNOSE),
            'diagnose names the same commands'
        );
        // and the -f form where docker-compose.prebuilt.yml started the
        // database, each file of the label named, so that an override keeps
        // applying (DiagnoseMariadbVersionTest runs every case)
        $this->assertStringContainsString('*,docker-compose.prebuilt.yml,*', $this->read(self::DIAGNOSE), 'and the -f form');
        $this->assertStringContainsString('command="${command} -f ${file}"', $this->read(self::DIAGNOSE), 'and the -f form');
    }

    /**
     * MARIADB_MIN_VERSION of bin/diagnose.
     */
    private function minimum(): string
    {
        $this->assertSame(1, preg_match('/^MARIADB_MIN_VERSION=(\d+\.\d+\.\d+)$/m', $this->read(self::DIAGNOSE), $match));

        return $match[1];
    }

    /**
     * The image of the deploy role's default, a line tag.
     */
    private function lineTag(): string
    {
        $defaults = Yaml::parseFile($this->root() . '/deploy/roles/ansilume/defaults/main.yaml');
        $this->assertIsArray($defaults);
        $image = (string)($defaults['ansilume_db_image'] ?? '');
        $this->assertMatchesRegularExpression('/^mariadb:\d+\.\d+$/', $image);

        return $image;
    }

    /**
     * The text of the one call of $function in bin/diagnose whose message
     * starts with $start, as written in the script.
     */
    private function diagnoseMessage(string $function, string $start): string
    {
        $this->assertSame(
            1,
            preg_match_all('/^\s*' . $function . ' "(' . preg_quote($start, '/') . '[^"]*)"$/m', $this->read(self::DIAGNOSE), $match),
            "bin/diagnose has one {$function} \"{$start}…\""
        );

        return $match[1][0];
    }

    /**
     * Regression (release pipeline of 2.16.3): the scan stopped its app and
     * runner images, so 2.16.3 has no release. The section says so, names
     * the fix of the images and that 2.16.4 has 2.16.3's changes;
     * docs/releasing.md says why the PHP images upgrade their packages.
     */
    public function testTheSectionSaysThat2163HasNoRelease(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                '**2.16.3 has no release.** The release scan stopped its app and runner images: `php:8.5-fpm` and'
                    . ' `php:8.5-cli` still had OpenSSL 3.5.9-1~deb13u1 while Debian 13 had 3.5.10-1~deb13u1 with fixes of'
                    . ' high severity.',
                'The app, runner and development images now install the updates of their Debian release when they are'
                    . ' built (`apt-get upgrade`), as the nginx image does with those of its Alpine branch.',
                '2.16.3 has no GitHub release, and `latest` stayed on 2.16.2. Do not install or pin 2.16.3; 2.16.4 has'
                    . ' its changes.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'the update notes');
        }
        $this->assertMentions(
            'The images built on `php:8.5` install the updates of their Debian release the same way (`apt-get'
                . ' upgrade`, right after the `FROM` of the stage that ships, `DebianPackageUpgradeTest`)',
            $this->flat('docs/releasing.md', '### Vulnerability scan'),
            'docs/releasing.md'
        );
    }
}
