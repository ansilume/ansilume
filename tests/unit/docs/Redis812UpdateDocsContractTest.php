<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Contract: the update notes for Redis 8.12 (docs/updating.md), the
 * troubleshooting entry for a Redis that cannot load its data after going
 * back, and the Rollback say what the move did when it was run on
 * 2026-12-10: Redis 8.12.2 loaded what 8.10.5 saved into redis_data when
 * its container stopped (sessions with their expiry and the queue kept),
 * while Redis 8.10 and 7.2 exited on what 8.12 wrote (RDB format 17) and
 * `docker compose up -d` ended with "dependency failed to start"; removing
 * the container and the volume let 8.10 start again, empty. The git way
 * back (`git checkout main -- docker-compose.yml docker/mysql/my.cnf` on
 * the tag, the my.cnf too since main's compose file runs MariaDB 12.3) was
 * run in a clone: the next `git checkout main` takes the files back without
 * a conflict. RedisImageTest checks the image of the three places and that
 * every line has notes with a way back.
 */
final class Redis812UpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.17.1 or older: Redis 8.12';

    private const SECTION_ANCHOR = 'after-updating-from-2171-or-older-redis-812';

    private const UPDATING = 'docs/updating.md';

    private const TROUBLESHOOTING = 'docs/troubleshooting.md';

    private const RDB_ENTRY = '## Redis does not start after going back: "Can\'t handle RDB format version 17"';

    private const RDB_ANCHOR = 'redis-does-not-start-after-going-back-cant-handle-rdb-format-version-17';

    /** The image of this move and the one it replaces. */
    private const IMAGE = 'redis:8.12-alpine';

    private const OLD_IMAGE = 'redis:8.10-alpine';

    /** What Redis 8.10 logged before it exited on the data of Redis 8.12. */
    private const REFUSAL = "```\n# Can't handle RDB format version 17\n# Fatal error loading the DB, check server logs. Exiting.\n```";

    /** What `docker compose up -d` ended with while the redis container could not start. */
    private const DEPENDENCY_FAILED = '`dependency failed to start: container ansilume_redis is unhealthy`';

    /** The way back as it was run. */
    private const WAY_BACK = "```bash\ndocker compose rm -sf redis\ndocker volume rm ansilume_redis_data\ndocker compose up -d\n```";

    /** The same for an installation the quickstart made from source, whose .env names no compose file. */
    private const WAY_BACK_QUICKSTART_SOURCE = "```bash\ndocker compose -f docker-compose.prebuilt.yml rm -sf redis\ndocker volume rm ansilume_redis_data\ndocker compose -f docker-compose.prebuilt.yml up -d\n```";

    /** How a source installation started from docker-compose.yml keeps Redis 8.12 on the code of 2.17.1, as run in a clone. */
    private const KEEP_REDIS_812_FROM_SOURCE = "```bash\ngit checkout v2.17.1\ngit checkout main -- docker-compose.yml docker/mysql/my.cnf\ndocker compose up -d --build\n```";

    public function testTheSectionFollowsTheMoveToMariadb123AndRollsBack(): void
    {
        $this->assertUpdateSectionBetween(Mariadb123UpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, DatabaseHealthcheckUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, self::anchor(self::UPDATE_SECTION));
        $this->assertSame(self::RDB_ANCHOR, self::anchor(self::RDB_ENTRY));
        $this->assertMentions(
            'To roll back from the update after 2.17.1 (Redis 8.12; no migration), pin 2.17.1 and keep the compose file of the newer release: it needs nothing else, and Redis stays on 8.12',
            $this->flat(self::UPDATING, '## Rollback'),
            'the rollback'
        );
        $this->assertMentions('[After updating from 2.17.1 or older](#' . self::SECTION_ANCHOR . ')', $this->flat(self::UPDATING, '## Rollback'), 'the rollback');
        // Review finding: a source installation has no images to pin, and
        // `git checkout v2.17.1` alone brings back Redis 8.10.
        $this->assertMentions('(a source installation started from `docker-compose.yml`, which builds its images: `git checkout v2.17.1`, then `git checkout main -- docker-compose.yml docker/mysql/my.cnf`, as the compose file of `main` runs MariaDB 12.3 since the update after 2.17.2)', $this->flat(self::UPDATING, '## Rollback'), 'the rollback');
        $this->assertMentions('(troubleshooting.md#' . self::RDB_ANCHOR . ')', $this->flat(self::UPDATING, self::UPDATE_SECTION), self::UPDATE_SECTION);
        $this->assertMentions('(updating.md#' . self::SECTION_ANCHOR . ')', $this->flat(self::TROUBLESHOOTING, self::RDB_ENTRY), self::RDB_ENTRY);
    }

    /**
     * The notes name the image of the move and the one before it, say why
     * the line moves, and name the containers the commands use. Which image
     * the three places run today is RedisImageTest's: the next move of the
     * line must not fail the notes of this one.
     */
    public function testTheNotesNameTheImagesAndTheContainers(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.prebuilt.yml'] as $file) {
            $compose = Yaml::parse($this->read($file));
            $this->assertIsArray($compose);
            $this->assertSame('ansilume_redis', $compose['services']['redis']['container_name'] ?? null, "the redis container of {$file}, which the commands name");
        }
        $defaults = Yaml::parse($this->read('deploy/roles/ansilume/defaults/main.yaml'));
        $this->assertIsArray($defaults);
        $this->assertSame('ansilume', $defaults['ansilume_compose_project'] ?? null, 'the deploy role names its volume ansilume_redis_data');
        $this->assertStringContainsString('container_name: {{ ansilume_compose_project }}_redis', $this->read('deploy/roles/ansilume/templates/docker-compose.yaml'), 'the container the notes name for the deploy role');

        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                'runs `' . self::IMAGE . '` instead of `' . self::OLD_IMAGE . '`.',
                '8.12 came out on 2026-11-22, so the fixes of 8.10 are expected to end around 2027-05-22.',
                'Its image runs on the same Alpine 3.23, which gets fixes until 2027-11-01',
                '8.12 removes no command and no setting that Ansilume uses',
                'set it to `' . self::IMAGE . '`, or a copy of it, or remove the setting.',
                '**An external Redis** (`REDIS_HOST` names a Redis of your own) is not changed by the update.',
                '`ansilume_redis_local: false` runs none.',
                'the deploy role names the container `<ansilume_compose_project>_redis`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertStringContainsString("```bash\ndocker exec ansilume_redis redis-server --version    # Redis server v=8.12.2 or later\n```", $this->section(self::UPDATING, self::UPDATE_SECTION));
    }

    /** The update keeps the data: 8.12 loads what 8.10 saved when it stopped. */
    public function testTheNotesSayThatNobodyIsSignedOut(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertMentions('**Nobody is signed out.** Redis 8.10 saves its data into the volume `redis_data` when its container stops, and Redis 8.12 loads it at its start: the sessions, the cache and the queue of project syncs stay.', $section, self::UPDATE_SECTION);
        $this->assertMentions('`Loading RDB produced by version 8.10.5`', $section, self::UPDATE_SECTION);
    }

    /**
     * Going back keeps Redis 8.12 with the images pinned; a compose file of
     * 2.17.1, or the image alone set back, makes Redis 8.10 exit until the
     * container and the volume are removed. The troubleshooting entry gives
     * the same way, in both forms of the commands.
     */
    public function testTheWayBackIsTheOneThatWasRun(): void
    {
        $raw = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $entry = $this->section(self::TROUBLESHOOTING, self::RDB_ENTRY);
        $flatEntry = $this->flat(self::TROUBLESHOOTING, self::RDB_ENTRY);

        foreach (
            [
                'pin the images of 2.17.1 (`ANSILUME_IMAGE_TAG=2.17.1`, see [Rollback](#rollback)): 2.17.1 runs on Redis 8.12 too, and Redis keeps its data.',
                'sets the pin in `.env` and starts with `docker compose -f docker-compose.prebuilt.yml up -d`.',
                'run the role of this release with `ansilume_version: "v2.17.1"`: the role you run keeps Redis 8.12.',
                'runs `' . self::OLD_IMAGE . '`, or `redis:7.2-alpine` up to 2.14.0, on the volume `redis_data`.',
                'The same happens when only the image goes back',
                'Removing only the container is not enough: the next start loads `redis_data` again.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        $this->assertStringContainsString(self::KEEP_REDIS_812_FROM_SOURCE, $raw, 'a source installation keeps the compose file of this release');
        foreach ([self::UPDATE_SECTION => [$raw, $section], self::RDB_ENTRY => [$entry, $flatEntry]] as $where => [$text, $flat]) {
            $this->assertStringContainsString(self::REFUSAL, $text, "{$where} quotes the log of Redis 8.10");
            $this->assertStringContainsString(self::WAY_BACK, $text, "{$where} gives the way back");
            $this->assertStringContainsString(self::WAY_BACK_QUICKSTART_SOURCE, $text, "{$where} gives it for an installation the quickstart made from source");
            $this->assertMentions(self::DEPENDENCY_FAILED, $flat, $where);
            $this->assertMentions('everyone is signed out (a user who signed in with **Remember me** is signed in again by its cookie, everyone else signs in again)', $flat, $where);
            // Review finding: the lint runs of the queue go with the volume too.
            $this->assertMentions('A lint run that waited in the queue never comes: its job template or project shows **Lint queued** until you save the job template again or click **Run Lint** on the project\'s page', $flat, $where);
        }
        $this->assertMentions('A Redis older than 8.12, such as the `' . self::OLD_IMAGE . '` of 2.17.1 and older or the `redis:7.2-alpine` of 2.14.0 and older', $flatEntry, self::RDB_ENTRY);
    }

    /**
     * The anchor GitHub gives a heading.
     */
    private static function anchor(string $heading): string
    {
        return str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim($heading, '# '))));
    }
}
