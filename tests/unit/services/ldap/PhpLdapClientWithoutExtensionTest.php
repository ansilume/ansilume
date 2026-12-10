<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapException;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\TestCase;

/**
 * PhpLdapClient on a PHP without the ldap extension, as the released app
 * image was up to 2.10.1. The test PHP loads the extension, so the client
 * is built in a PHP process of its own, which this test starts with
 * PHP_INI_SCAN_DIR naming a copy of the ini files this process read,
 * without those that load ldap.
 *
 * PHPUnit's #[RunInSeparateProcess] cannot serve: since PHPUnit 13 it hands
 * the child process a -d extension=... for every extension this process
 * loaded, so the child loaded ldap again and the test failed.
 */
final class PhpLdapClientWithoutExtensionTest extends TestCase
{
    /** What the child process runs: it builds the client and reports what happened as JSON. */
    private const CHILD = <<<'PHP'
        require $argv[1];
        $report = ['ldap' => extension_loaded('ldap'), 'exception' => null, 'message' => null];
        try {
            new \app\services\ldap\PhpLdapClient(\app\services\ldap\LdapConfig::fromArray([]));
        } catch (\Throwable $e) {
            $report['exception'] = get_class($e);
            $report['message'] = $e->getMessage();
        }
        echo json_encode($report);
        PHP;

    public function testWithoutTheExtensionTheClientCannotBeBuilt(): void
    {
        $scanDir = self::scanDirWithoutLdap();
        try {
            $report = self::runChild($scanDir);
        } finally {
            if ($scanDir !== null) {
                array_map('unlink', glob($scanDir . '/*') ?: []);
                rmdir($scanDir);
            }
        }

        $this->assertFalse($report['ldap'], 'the test process runs without the ldap extension');
        $this->assertSame(LdapException::class, $report['exception']);
        $this->assertSame(PhpLdapClient::EXTENSION_NOT_LOADED, $report['message']);
    }

    /**
     * A copy of the ini files this process read, without those that load
     * ldap; null when this process has no ldap extension either.
     */
    private static function scanDirWithoutLdap(): ?string
    {
        if (!extension_loaded('ldap')) {
            return null;
        }
        $dir = sys_get_temp_dir() . '/ansilume-without-ldap-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        foreach (explode(',', (string)php_ini_scanned_files()) as $ini) {
            $ini = trim($ini);
            if ($ini !== '' && preg_match('/^\s*extension\s*=\s*"?ldap(\.so)?"?\s*$/mi', (string)file_get_contents($ini)) !== 1) {
                copy($ini, $dir . '/' . basename($ini));
            }
        }

        return $dir;
    }

    /**
     * Runs CHILD in a new PHP process, with the scan directory given or,
     * without one, this process's.
     *
     * @return array{ldap: bool, exception: ?string, message: ?string}
     */
    private static function runChild(?string $scanDir): array
    {
        $env = getenv();
        if ($scanDir !== null) {
            $env['PHP_INI_SCAN_DIR'] = $scanDir;
        }
        $command = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if ($ini !== false) {
            $command[] = '-c';
            $command[] = $ini;
        }
        array_push($command, '-r', self::CHILD, '--', dirname(__DIR__, 4) . '/vendor/autoload.php');

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($process, 'the child process starts');
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, 'the child process ends cleanly: ' . $out . $err);
        $report = json_decode($out, true);
        self::assertIsArray($report, 'the child process reports as JSON: ' . $out . $err);
        self::assertIsBool($report['ldap'] ?? null);

        /** @var array{ldap: bool, exception: ?string, message: ?string} $report */
        return $report;
    }
}
