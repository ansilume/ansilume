<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\tests\unit\docker\DatabaseHealthcheckTest;
use PHPUnit\Framework\TestCase;

/**
 * Contract: the update notes of the database's health check and backup
 * (docs/updating.md) name the check the compose files run, say why
 * MARIADB_AUTO_UPGRADE is set with the lines the mariadb image logs when it
 * creates the check's user (as a start of mariadb:10.11 on a data directory
 * of mariadb:10.11.2 logged them on 2026-12-09), what happens without it,
 * how to see the database healthy, the backup as Before you update gave
 * it then, and how to go back.
 */
final class DatabaseHealthcheckUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.17.0 or older: the database\'s health check and backup';

    private const SECTION_ANCHOR = 'after-updating-from-2170-or-older-the-databases-health-check-and-backup';

    private const UPDATING = 'docs/updating.md';

    /** What the image's entrypoint logs when it creates the check's user, as it logged it. */
    private const ENTRYPOINT_LOG = "```\n"
        . "[Note] [Entrypoint]: MariaDB healthcheck configuration file missing, assuming desirable\n"
        . "[Note] [Entrypoint]: Backing up system database to system_mysql_backup_10.11.2-MariaDB.sql.zst\n"
        . "[Note] [Entrypoint]: Creating healthcheck users\n"
        . "```";

    public function testTheSectionFollowsTheRedisNotesAndRollsBack(): void
    {
        $this->assertUpdateSectionBetween(Redis812UpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, DevelopmentStackUpdateDocsContractTest::UPDATE_SECTION);
        $this->assertSame(self::SECTION_ANCHOR, str_replace(' ', '-', (string)preg_replace('/[^a-z0-9 -]/', '', strtolower(ltrim(self::UPDATE_SECTION, '# ')))));
        $this->assertMentions(
            'To roll back from the update after 2.17.0 (the database\'s health check and backup; no migration), pin 2.17.0: it needs nothing else. See **Going back** at the end of [After updating from 2.17.0 or older](#' . self::SECTION_ANCHOR . ').',
            $this->flat(self::UPDATING, '## Rollback'),
            'the rollback'
        );
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $this->assertMentions('**Going back.** The images of 2.17.0 run with the new compose files, so pinning 2.17.0 needs nothing else.', $section, self::UPDATE_SECTION);
        // A quickstart source installation is a git checkout too, whose .env
        // names no compose file: a plain `up -d` starts the development stack.
        $this->assertMentions('so it adds `-f docker-compose.prebuilt.yml` to the second command: `docker compose -f docker-compose.prebuilt.yml up -d`.', $section, self::UPDATE_SECTION);
    }

    /** The check the notes name is the one the compose files run. */
    public function testTheNotesNameTheCheckTheComposeFilesRun(): void
    {
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $check = implode(' ', array_slice(DatabaseHealthcheckTest::HEALTHCHECK, 1));

        $this->assertMentions("It runs the image's `{$check}` now", $flat, self::UPDATE_SECTION);
        $this->assertMentions('ran `mysqladmin ping` with the database user\'s password on its command line, which `docker inspect` shows, and counted a refused login as alive.', $flat, self::UPDATE_SECTION);
    }

    public function testTheNotesSayWhyAutoUpgradeIsSet(): void
    {
        $section = $this->section(self::UPDATING, self::UPDATE_SECTION);
        $flat = $this->flat(self::UPDATING, self::UPDATE_SECTION);

        $this->assertStringContainsString(self::ENTRYPOINT_LOG, $section);
        $this->assertMentions('Without the variable such a database stays unhealthy (`healthcheck innodb_initialized failed`), and the app, which waits for it, never starts.', $flat, self::UPDATE_SECTION);
        $this->assertMentions('runs `mariadb-upgrade` when the line of the image moves, after the same backup; a patch release of 10.11 does not.', $flat, self::UPDATE_SECTION);
        $this->assertStringContainsString("```bash\ndocker inspect -f '{{.State.Health.Status}}' ansilume_db    # healthy\n```", $section);
    }

    /**
     * The backup the notes give is the one Before you update gave then: it
     * stays as it was, as the notes of MariaDB 12.3, which come first, give
     * the backup of today (DatabaseCommandsDocsContractTest::PAST_BACKUPS).
     */
    public function testTheNotesGiveTheBackupOfBeforeYouUpdate(): void
    {
        $this->assertMentions(
            'the same program under the name the images of MariaDB 11 and later keep: `' . DatabaseCommandsDocsContractTest::BACKUP_UNTIL_2_17_2 . '`.',
            $this->flat(self::UPDATING, self::UPDATE_SECTION),
            self::UPDATE_SECTION
        );
    }
}
