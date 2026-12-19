<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\helpers\FileHelper;
use PHPUnit\Framework\TestCase;

/**
 * An installation the quickstart made from source runs
 * docker-compose.prebuilt.yml through -f, and Compose reads no override
 * beside a file that -f names: the quickstart names the override with a
 * further -f.
 *
 * Regression (AD campaign, re-test D2): docs/ldap.md mounts the CA of the
 * directory (LDAP_CA_CERT) with a docker-compose.override.yml. Up to 2.18.0
 * `bin/quickstart --update` of a source installation recreated the
 * containers from `-f docker-compose.prebuilt.yml` alone, without the mount,
 * and every LDAP connection failed until the operator started the stack
 * again with both files; the same held for OUTBOUND_CA_BUNDLE.
 */
final class QuickstartComposeOverrideTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quickstart_override_' . uniqid('', true);
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->dir);
    }

    public function testNoOverrideAddsNothing(): void
    {
        $this->assertSame('[-f docker-compose.prebuilt.yml]', $this->composeArgs());
    }

    public function testRegressionTheOverrideIsNamedAfterThePrebuiltFile(): void
    {
        touch($this->dir . '/docker-compose.override.yml');

        $this->assertSame('[-f docker-compose.prebuilt.yml -f docker-compose.override.yml]', $this->composeArgs());
    }

    /**
     * The first of the names Compose looks for, as Compose picks it (and
     * the deploy role, tasks/main.yaml).
     */
    public function testTheFirstNameComposeLooksForWins(): void
    {
        touch($this->dir . '/docker-compose.override.yaml');
        touch($this->dir . '/compose.override.yaml');

        $this->assertSame('[-f docker-compose.prebuilt.yml -f compose.override.yaml]', $this->composeArgs());
    }

    /**
     * Each place that names the prebuilt file with -f, the update and the
     * first start of a source installation, names the override too.
     */
    public function testEveryCommandOfTheSourceModeNamesTheOverride(): void
    {
        $quickstart = $this->quickstart();
        $this->assertSame(2, substr_count($quickstart, 'COMPOSE_ARGS="-f ${COMPOSE_FILE}"' . "\n"));
        $this->assertSame(
            2,
            substr_count($quickstart, 'COMPOSE_ARGS="-f ${COMPOSE_FILE}"' . "\n" . '        COMPOSE_ARGS="${COMPOSE_ARGS}$(compose_override_args)"')
            + substr_count($quickstart, 'COMPOSE_ARGS="-f ${COMPOSE_FILE}"' . "\n" . '    COMPOSE_ARGS="${COMPOSE_ARGS}$(compose_override_args)"'),
        );
    }

    /**
     * COMPOSE_ARGS as the quickstart sets it in source mode, in brackets,
     * run under the quickstart's set -euo pipefail.
     */
    private function composeArgs(): string
    {
        $this->assertSame(1, preg_match('/^compose_override_args\(\) \{.*?\n\}/ms', $this->quickstart(), $function));
        $script = "set -euo pipefail\n" . $function[0] . "\n"
            . 'COMPOSE_FILE="docker-compose.prebuilt.yml"' . "\n"
            . 'COMPOSE_ARGS="-f ${COMPOSE_FILE}"' . "\n"
            . 'COMPOSE_ARGS="${COMPOSE_ARGS}$(compose_override_args)"' . "\n"
            . 'printf "[%s]" "$COMPOSE_ARGS"' . "\n";
        $process = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, ['PATH' => (string)getenv('PATH')]);
        $this->assertIsResource($process);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $err);

        return $out;
    }

    private function quickstart(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 3) . '/bin/quickstart');
    }
}
