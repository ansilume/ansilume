<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use app\helpers\FileHelper;
use PHPUnit\Framework\TestCase;

/**
 * Runs the block of docker/php/entrypoint.sh (the dev image) that reads the
 * DB_* settings of .env under /bin/sh with set -e, as the app container
 * runs it, with a .env of the test's.
 *
 * Regression (SURF-09 of the AD campaign): the block sourced the whole .env
 * with sh (`set -a; . /var/www/.env`). The minimum Active Directory config
 * of docs/ldap.md, which phpdotenv reads, ended the entrypoint with
 * `Syntax error: "(" unexpected` (LDAP_USER_FILTER) or `Accounts,…: not
 * found` (an unquoted bind DN), so the app container of a source checkout
 * restarted without end; and sh removed the double quotes of a JSON value,
 * so php-fpm got LDAP_ROLE_MAPPING={AnsilumeAdmins:admin} and mapped no
 * group while `php yii` mapped them. The block now exports only the DB_*
 * values, read with phpdotenv (docker/php/database-env.php).
 */
class EntrypointDatabaseEnvTest extends TestCase
{
    private const ENTRYPOINT = 'docker/php/entrypoint.sh';

    /** The block, from the check of DB_HOST to its fi. */
    private const BLOCK = '/^    if \[ -z "\$\{DB_HOST:-\}" \] && \[ -f \/var\/www\/\.env \]; then\n.*?^    fi$/ms';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/entrypoint-db-env-' . uniqid('', true);
        mkdir($this->directory, 0o700, true);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);
    }

    public function testRegressionTheActiveDirectoryConfigOfTheDocsLeavesTheEntrypointRunning(): void
    {
        $env = "DB_HOST=db\nDB_PORT=3306\nDB_USER=ansilume\nDB_PASSWORD=secret\n" . $this->docsBlock('Minimum viable config (Active Directory)');

        $run = $this->runBlock($env);

        $this->assertSame(0, $run['status'], 'the entrypoint goes on: ' . $run['err']);
        $this->assertSame('', $run['err']);
        $this->assertSame("DB_HOST=db\nDB_PORT=3306\nDB_USER=ansilume\nDB_PASSWORD=secret\nLDAP_ROLE_MAPPING=\n", $run['out'], 'the DB_* values, and nothing of LDAP for php-fpm, which reads .env itself');
    }

    public function testAValueWithBlanksQuotesAndDollarsIsExportedAsPhpdotenvReadsIt(): void
    {
        $run = $this->runBlock("DB_HOST=db\nDB_USER=\"a'b\"\nDB_PASSWORD='p \$x \"y\" `id`; z'\n");

        $this->assertSame(0, $run['status'], $run['err']);
        $this->assertSame("DB_HOST=db\nDB_PORT=\nDB_USER=a'b\nDB_PASSWORD=p \$x \"y\" `id`; z\nLDAP_ROLE_MAPPING=\n", $run['out']);
    }

    public function testAnEnvFileThatPhpdotenvCannotReadEndsTheEntrypointWithoutItsValues(): void
    {
        $run = $this->runBlock("DB_HOST=db\nDB_PASSWORD=top secret value\n");

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('phpdotenv cannot parse', $run['err']);
        $this->assertStringContainsString('[entrypoint] ERROR: the database settings of', $run['err']);
        $this->assertStringNotContainsString('top secret', $run['err'] . $run['out'], 'no value of the file is repeated');
        $this->assertSame('', $run['out'], 'the entrypoint ends in the block');
    }

    public function testTheDocsConfigBlocksAreReadByPhpdotenvWithTheirRoleMapping(): void
    {
        foreach (['Minimum viable config (Active Directory)', 'Minimum viable config (OpenLDAP)'] as $heading) {
            $values = \Dotenv\Dotenv::parse($this->docsBlock($heading));
            $this->assertSame('true', $values['LDAP_ENABLED'] ?? null, $heading);
            if (isset($values['LDAP_ROLE_MAPPING'])) {
                $this->assertIsArray(json_decode((string)$values['LDAP_ROLE_MAPPING'], true), $heading . ': the mapping decodes as JSON');
            }
        }
    }

    /**
     * Runs the block with $env as /var/www/.env and prints the DB_* values
     * (and LDAP_ROLE_MAPPING, which it must not export) after it.
     *
     * @return array{status: int, out: string, err: string}
     */
    private function runBlock(string $env): array
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/' . self::ENTRYPOINT);
        $this->assertSame(1, preg_match(self::BLOCK, $source, $m), 'the block of ' . self::ENTRYPOINT);
        $envFile = $this->directory . '/.env';
        file_put_contents($envFile, $env);
        $block = str_replace(
            ['/var/www/docker/php/database-env.php', '/var/www/.env'],
            [dirname(__DIR__, 3) . '/docker/php/database-env.php', $envFile],
            $m[0]
        );
        $script = "set -e\n" . $block . "\n"
            . 'for n in DB_HOST DB_PORT DB_USER DB_PASSWORD LDAP_ROLE_MAPPING; do eval "printf \'%s=%s\\n\' \"\$n\" \"\${$n:-}\""; done' . "\n";
        file_put_contents($this->directory . '/run.sh', $script);

        $process = proc_open(['/bin/sh', $this->directory . '/run.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string)getenv('PATH')]);
        $this->assertIsResource($process);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['status' => proc_close($process), 'out' => $out, 'err' => $err];
    }

    /**
     * The ```env block under $heading of docs/ldap.md.
     */
    private function docsBlock(string $heading): string
    {
        $docs = (string)file_get_contents(dirname(__DIR__, 3) . '/docs/ldap.md');
        $pattern = '/^### ' . preg_quote($heading, '/') . "\n\n```env\n(.*?)```/ms";
        $this->assertSame(1, preg_match($pattern, $docs, $m), $heading);
        return $m[1];
    }
}
