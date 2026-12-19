<?php

declare(strict_types=1);

namespace app\tests\unit\docker;

use PHPUnit\Framework\TestCase;

/**
 * Regression (GR-F08 of the AD campaign): `docker compose up -d` after a
 * change of .env, such as an LDAP_* setting, recreates the app container,
 * which may get another address on the network. nginx resolved `app` once,
 * at its start (`fastcgi_pass app:9000;`), and Compose leaves nginx running
 * when it recreates the app: nginx answered `502 Bad Gateway` (or sent the
 * requests to the container that now had the app's old address) until it
 * was restarted, while the app was healthy.
 *
 * The nginx of the dev stack and the prebuilt image
 * (docker/nginx/default.conf) and the deploy role's look the app up through
 * Docker's DNS server at request time: a variable in fastcgi_pass, with a
 * resolver whose answers expire.
 */
final class NginxResolvesTheAppTest extends TestCase
{
    private const CONFIGS = ['docker/nginx/default.conf', 'deploy/roles/ansilume/templates/nginx.conf'];

    public function testRegressionNginxLooksTheAppUpAgainWhileItRuns(): void
    {
        foreach (self::CONFIGS as $file) {
            $config = $this->read($file);
            $this->assertSame(1, preg_match('/^\s*resolver 127\.0\.0\.11 valid=(\d+)s ipv6=off;$/m', $config, $resolver), "{$file}: Docker's DNS server");
            $this->assertLessThanOrEqual(30, (int)$resolver[1], "{$file}: the answers expire soon");
            $this->assertMatchesRegularExpression('/^\s*set \$ansilume_php_upstream app:9000;$/m', $config, $file);
            $this->assertSame(1, preg_match_all('/^\s*fastcgi_pass\s+([^;]+);$/m', $config, $passes), "{$file}: one fastcgi_pass");
            $this->assertSame(['$ansilume_php_upstream'], $passes[1], "{$file}: through the variable, never a name resolved at the start");
        }
    }

    private function read(string $file): string
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $this->assertIsString($text, $file);

        return $text;
    }
}
