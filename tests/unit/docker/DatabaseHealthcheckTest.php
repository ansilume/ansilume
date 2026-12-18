<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The bundled database is checked with the image's own healthcheck.sh, and
 * nothing names a MariaDB client by its mysql name.
 *
 * Regression: up to 2.17.0 the db service of docker-compose.yml,
 * docker-compose.prebuilt.yml and the deploy role checked its health with
 * `mysqladmin ping -u <user> -p<password>`: the password stood in the
 * container's configuration (`docker inspect`), mysqladmin counted a refused
 * login as alive, and the images of MariaDB 11 and later no longer ship the
 * mysql names (mysqladmin, mysqldump, mysql), so a move of the line would
 * have left every installation unhealthy, its app never started. The backup
 * of the docs and the quickstart ran mysqldump.
 *
 * healthcheck.sh logs in with the user the image created for it
 * (.my-healthcheck.cnf in the data directory); older images created none
 * (10.11.2 did not, 10.11.4 did), and MARIADB_AUTO_UPGRADE=1 creates it at
 * the next start of such a data directory (verified 2026-12-09 on one initialised by
 * mariadb:10.11.2: without it `--innodb_initialized` fails with
 * `Access denied for user 'root'@'localhost'`). It also runs mariadb-upgrade
 * when the line moves, after a backup of the system tables; a patch release
 * of the same line starts as before.
 */
class DatabaseHealthcheckTest extends TestCase
{
    use RendersDeployRole;

    /** The health check of the db service, as the mariadb image documents it. */
    public const HEALTHCHECK = ['CMD', 'healthcheck.sh', '--connect', '--innodb_initialized'];

    /** A MariaDB client by its mysql name, which the images of 11 and later no longer ship. */
    private const MYSQL_CLIENT = '/(?:^|[\s\'"`(;|&])mysql(?:dump|admin|check|import|show|slap|binlog|_upgrade)?(?=[\s\'"`]|$)/';

    /** Where commands for the database stand. */
    private const SCANNED = ['bin', 'deploy', '.github', 'docker', 'docs', 'README.md', 'docker-compose.yml', 'docker-compose.prebuilt.yml'];

    /** The plans of past work, which quote what they changed. */
    private const NOT_SCANNED = ['docs/superpowers/'];

    /** The update notes of docs/updating.md, which name the commands as they were. */
    private const UPDATE_NOTES = "\n## After updating from ";

    public function testRegressionEveryDbServiceChecksItsHealthWithHealthcheckSh(): void
    {
        foreach ($this->dbServices() as $where => $db) {
            $this->assertSame(self::HEALTHCHECK, $db['healthcheck']['test'] ?? null, "{$where}: the health check of the db service");
            $this->assertSame('1', (string)($db['environment']['MARIADB_AUTO_UPGRADE'] ?? ''), "{$where}: MARIADB_AUTO_UPGRADE creates the health check's user for a data directory without one");
        }
    }

    /** The health check holds no credential, which `docker inspect` would show. */
    public function testTheHealthCheckHoldsNoCredential(): void
    {
        foreach ($this->dbServices() as $where => $db) {
            $test = implode(' ', (array)($db['healthcheck']['test'] ?? []));
            $this->assertDoesNotMatchRegularExpression('/-p|--password|PASSWORD|\$\{/', $test, $where);
        }
    }

    public function testRegressionNothingNamesAClientByItsMysqlName(): void
    {
        $found = [];
        foreach ($this->scannedFiles() as $file) {
            $text = $this->scannedText($file);
            foreach (preg_split('/\R/', $text) ?: [] as $number => $line) {
                if (preg_match(self::MYSQL_CLIENT, $line) === 1) {
                    $found[] = "{$file}:" . ($number + 1) . ": {$line}";
                }
            }
        }

        $this->assertSame([], $found, 'The MariaDB images of 11 and later ship only the mariadb names: mariadb, mariadb-dump, mariadb-admin, healthcheck.sh.');
    }

    /** The scan finds what it is for, and leaves the paths and SQL that only look alike. */
    public function testTheScanFindsTheMysqlNamesOnly(): void
    {
        foreach (
            [
                'mysqldump -u"$MYSQL_USER" x > backup.sql',
                'test: ["CMD", "mysqladmin", "ping"]',
                'docker compose exec -T db mysql -uroot -e "SELECT 1"',
                'mysql_upgrade --force',
                // The shapes a review found the first pattern blind to.
                "docker compose exec -T db sh -c 'mysql -u\"\$MYSQL_USER\" x' < backup.sql",
                'docker exec ansilume_db mysql -uroot',
                'docker exec "$db_container" mysql -uroot',
            ] as $line
        ) {
            $this->assertSame(1, preg_match(self::MYSQL_CLIENT, $line), $line);
        }
        foreach (
            [
                '- db_data:/var/lib/mysql',
                '- ./docker/mysql/my.cnf:/etc/mysql/conf.d/my.cnf',
                "SELECT user, host FROM mysql.user WHERE user = 'root'",
                'docker compose exec -T db mariadb-dump -u"$MYSQL_USER"',
                'community.mysql only redirects to `ansible.mysql`',
                'MYSQL_PASSWORD: ${DB_PASSWORD}',
            ] as $line
        ) {
            $this->assertSame(0, preg_match(self::MYSQL_CLIENT, $line), $line);
        }
    }

    /**
     * The db service of every definition: the two compose files and the
     * deploy role's template, from source and prebuilt.
     *
     * @return array<string, array<mixed>>
     */
    private function dbServices(): array
    {
        $services = [];
        foreach (['docker-compose.yml', 'docker-compose.prebuilt.yml'] as $file) {
            $compose = Yaml::parseFile(dirname(__DIR__, 3) . '/' . $file);
            $this->assertIsArray($compose);
            $services[$file] = $compose['services']['db'] ?? null;
        }
        $services['the deploy role'] = $this->renderDeployTemplate(false, ['ansilume_db_local' => true])['services']['db'] ?? null;
        $services['the deploy role, prebuilt'] = $this->renderDeployTemplate(true, ['ansilume_db_local' => true])['services']['db'] ?? null;
        foreach ($services as $where => $db) {
            $this->assertIsArray($db, "{$where} has a db service");
        }

        /** @var array<string, array<mixed>> $services */
        return $services;
    }

    /**
     * @return list<string> the files of SCANNED, relative to the root
     */
    private function scannedFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach (self::SCANNED as $path) {
            if (is_file("{$root}/{$path}")) {
                $files[] = $path;
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$path}", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $relative = substr((string)$file, strlen($root) + 1);
                if ($file instanceof \SplFileInfo && $file->isFile() && !self::isNotScanned($relative)) {
                    $files[] = $relative;
                }
            }
        }
        sort($files);
        $this->assertContains('bin/quickstart', $files);

        return $files;
    }

    private static function isNotScanned(string $relative): bool
    {
        foreach (self::NOT_SCANNED as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text of a scanned file; of docs/updating.md without its update
     * notes, which say what a release changed, the commands of before
     * included: its backup, its update paths and its Rollback stay.
     */
    private function scannedText(string $file): string
    {
        $text = (string)file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        if ($file !== 'docs/updating.md') {
            return $text;
        }
        $notes = strpos($text, self::UPDATE_NOTES);
        $rollback = strpos($text, "\n## Rollback\n", (int)$notes);
        $this->assertNotFalse($notes, 'docs/updating.md has update notes');
        $this->assertNotFalse($rollback, 'docs/updating.md has its Rollback after the update notes');
        $this->assertStringContainsString("mariadb-dump --single-transaction -u", substr($text, 0, $notes), 'the backup of Before you update is scanned');

        return substr($text, 0, $notes) . substr($text, $rollback);
    }
}
