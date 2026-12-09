<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real report_development_mode() of bin/diagnose in bash, with the
 * YII_ENV and the bindings of nginx that the case gives it.
 *
 * Regression: with YII_ENV=dev, config/web.php serves gii and the debug
 * toolbar to every address (allowedIPs '*'), and docker-compose.yml publishes
 * nginx on every address of the host, so a development stack on a machine
 * that others reach let them write and run code in its app container
 * through gii, whose .env holds every secret. .env.example warned of it, but
 * nothing told an operator whose stack was open: diagnose warns, in its
 * section and in the summary.
 */
class DiagnoseDevelopmentModeTest extends TestCase
{
    /** The advice of the warning. */
    private const ADVICE = '. Set YII_ENV=prod in .env, or publish nginx on 127.0.0.1 only (.env.example, NGINX_PORT), then docker compose up -d';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function exposedProvider(): array
    {
        return [
            'IPv4, every address' => ["0.0.0.0:8080\n", 'every address of this host (0.0.0.0:8080)'],
            'both families' => ["0.0.0.0:8080\n:::8080\n", 'every address of this host (0.0.0.0:8080), every address of this host (:::8080)'],
            'an empty address' => [":8080\n", 'every address of this host (:8080)'],
            'one address of the LAN' => ["192.168.1.20:8080\n", '192.168.1.20:8080'],
            'loopback and the LAN' => ["127.0.0.1:8080\n10.0.0.5:8080\n", '10.0.0.5:8080'],
        ];
    }

    #[DataProvider('exposedProvider')]
    public function testRegressionADevelopmentStackThatOthersReachIsWarnedOf(string $bindings, string $where): void
    {
        [$output, $problem] = $this->report('dev', $bindings);

        $expected = "YII_ENV is dev and nginx is published on {$where}: gii and the debug toolbar let everyone who reaches it write and run code in the app container";
        $this->assertSame("warn: {$expected}" . self::ADVICE . "\n", $output);
        $this->assertSame($expected, $problem);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function loopbackProvider(): array
    {
        return [
            'IPv4 loopback' => ["127.0.0.1:8080\n"],
            'both loopbacks' => ["127.0.0.1:8080\n::1:8080\n"],
            'another loopback address' => ["127.0.0.2:8080\n"],
        ];
    }

    #[DataProvider('loopbackProvider')]
    public function testADevelopmentStackOnLoopbackIsFine(string $bindings): void
    {
        [$output, $problem] = $this->report('dev', $bindings);

        $this->assertSame("ok: YII_ENV is dev, and nginx is published on loopback only: gii and the debug toolbar reach no other host\n", $output);
        $this->assertSame('', $problem);
    }

    public function testProductionServesNeitherWhereverNginxListens(): void
    {
        [$output, $problem] = $this->report('prod', "0.0.0.0:8080\n");

        $this->assertSame("ok: YII_ENV is prod: no gii, no debug toolbar\n", $output);
        $this->assertSame('', $problem);
    }

    /** A YII_ENV that could not be read is no production: diagnose says it does not know. */
    public function testAYiiEnvThatCouldNotBeReadIsUnknown(): void
    {
        [$output, $problem] = $this->report('', "0.0.0.0:8080\n");

        $this->assertSame("warn: YII_ENV could not be read from the app container: whether gii and the debug toolbar are on is unknown\n", $output);
        $this->assertSame('', $problem);
    }

    /** An nginx that publishes no port reaches no other host: no warning. */
    public function testANginxThatPublishesNothingIsFine(): void
    {
        [$output] = $this->report('dev', '');

        $this->assertStringStartsWith('ok: YII_ENV is dev, and nginx is published on loopback only', $output);
    }

    /**
     * Regression: diagnose read the bindings of a running nginx only, so a
     * stack whose nginx was stopped or not found ("docker compose ps" of
     * another project directory) was reported as published on loopback
     * only, and the next "docker compose up -d" published it on every
     * address. Without an nginx container it says it does not know.
     */
    public function testRegressionNoNginxContainerIsNoLoopback(): void
    {
        [$output, $problem] = $this->report('dev', '', false);

        $this->assertSame("warn: YII_ENV is dev and no nginx container of this stack was found: whether gii and the debug toolbar reach other hosts is unknown (docker-compose.yml publishes nginx on every address unless NGINX_PORT names one)\n", $output);
        $this->assertSame('', $problem);
        $this->assertSame("ok: YII_ENV is prod: no gii, no debug toolbar\n", $this->report('prod', '', false)[0]);
    }

    /**
     * The section reads YII_ENV as web/index.php does, as www-data, and the
     * summary repeats the problem.
     */
    public function testDiagnoseReadsYiiEnvAsTheWebAppAndRepeatsTheProblem(): void
    {
        $diagnose = (string)file_get_contents(dirname(__DIR__, 3) . '/bin/diagnose');
        $index = (string)file_get_contents(dirname(__DIR__, 3) . '/web/index.php');

        $this->assertStringContainsString('Dotenv\Dotenv::createUnsafeImmutable(dirname(__DIR__));', $index);
        $this->assertStringContainsString("define('YII_ENV', \$_ENV['YII_ENV'] ?? 'prod');", $index);
        $this->assertStringContainsString('dev_env=$(docker exec -u www-data "$app_container" php -r', $diagnose);
        $this->assertStringContainsString('echo $_ENV["YII_ENV"] ?? "prod";', $diagnose);
        $this->assertStringContainsString('report_development_mode "$dev_env" "$dev_nginx" <<< "$dev_bindings"', $diagnose);
        // A stopped nginx counts, with the bindings it is configured with.
        $this->assertStringContainsString('dev_nginx=$(docker compose ps -aq nginx 2>/dev/null | head -1 || true)', $diagnose);
        $this->assertStringContainsString("docker inspect -f '{{range \$p, \$b := .HostConfig.PortBindings}}", $diagnose);
        $this->assertStringContainsString("# YII_ENV as web/index.php reads it: the environment of the container first,\n# then .env for what it lacks", $diagnose);
        $this->assertStringContainsString('warn "development mode: ${dev_exposure_problem} (see Development Mode)"', $diagnose);
    }

    /**
     * @return array{0: string, 1: string} what it printed, dev_exposure_problem
     */
    private function report(string $yiiEnv, string $bindings, bool $nginxFound = true): array
    {
        $diagnose = (string)file_get_contents(dirname(__DIR__, 3) . '/bin/diagnose');
        $this->assertSame(1, preg_match('/^report_development_mode\(\) \{.*?\n\}/ms', $diagnose, $function), 'report_development_mode() of bin/diagnose');
        $harness = "set -euo pipefail\n"
            . "ok() { printf 'ok: %s\\n' \"\$1\"; }\nwarn() { printf 'warn: %s\\n' \"\$1\"; }\n"
            . $function[0] . "\n"
            . "report_development_mode \"\${YII-}\" \"\${NGINX-}\" <<< \"\${BINDINGS-}\"\n"
            . "printf '%s' \"\$dev_exposure_problem\" > \"\$PROBLEM\"\n";
        $problemFile = (string)tempnam(sys_get_temp_dir(), 'diagnose-dev');

        $process = proc_open(
            ['bash', '-c', $harness],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['YII' => $yiiEnv, 'NGINX' => $nginxFound ? '0123456789ab' : '', 'BINDINGS' => rtrim($bindings, "\n"), 'PROBLEM' => $problemFile, 'PATH' => (string)getenv('PATH')]
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $error = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error);
        $problem = (string)file_get_contents($problemFile);
        unlink($problemFile);

        return [$output, $problem];
    }
}
