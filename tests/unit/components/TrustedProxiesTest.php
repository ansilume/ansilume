<?php

declare(strict_types=1);

namespace app\tests\unit\components;

use app\components\TrustedProxies;
use PHPUnit\Framework\TestCase;
use yii\web\Request;

/**
 * regression (AD campaign N3): Ansilume had no way to see a client's address
 * behind a proxy. PHP gets the peer of the bundled nginx as REMOTE_ADDR, and
 * Yii's request trusted no proxy, so behind a TLS proxy, a NAT or Docker's
 * userland proxy every client had one address, and 100 wrong passwords from
 * anyone throttled every sign-in, the local superadmin's too.
 * TRUSTED_PROXIES names the proxies whose X-Forwarded-For Yii believes; a
 * header a client sends itself is never believed.
 */
final class TrustedProxiesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server = [];

    private ?string $env = null;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $env = $_ENV['TRUSTED_PROXIES'] ?? null;
        $this->env = is_string($env) ? $env : null;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        if ($this->env === null) {
            unset($_ENV['TRUSTED_PROXIES']);
        } else {
            $_ENV['TRUSTED_PROXIES'] = $this->env;
        }
    }

    public function testEachValidEntryTrustsXForwardedForOnly(): void
    {
        $this->assertSame(
            ['172.18.0.1' => ['X-Forwarded-For'], '10.0.0.0/8' => ['X-Forwarded-For'], '2001:db8::/32' => ['X-Forwarded-For']],
            TrustedProxies::trustedHosts(' 172.18.0.1, ,10.0.0.0/8,proxy.example.com,10.0.0.0/33, 2001:db8::/32 ,private'),
        );
        $this->assertSame(['proxy.example.com', '10.0.0.0/33', 'private'], TrustedProxies::ignoredEntries(' 172.18.0.1, ,10.0.0.0/8,proxy.example.com,10.0.0.0/33, 2001:db8::/32 ,private'));
        $this->assertSame([], TrustedProxies::trustedHosts(''));
        $this->assertSame([], TrustedProxies::ignoredEntries(''));
    }

    /**
     * The request of config/web.php with TRUSTED_PROXIES set to $configured,
     * for a request from $peer with the headers $headers.
     *
     * @param array<string, string> $headers
     */
    private function request(?string $configured, string $peer, array $headers): Request
    {
        if ($configured === null) {
            unset($_ENV['TRUSTED_PROXIES']);
        } else {
            $_ENV['TRUSTED_PROXIES'] = $configured;
        }
        /** @var array{components: array{request: array<string, mixed>}} $config */
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $_SERVER['REMOTE_ADDR'] = $peer;
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST', 'HTTP_FORWARDED', 'HTTPS'] as $key) {
            unset($_SERVER[$key]);
        }
        foreach ($headers as $name => $value) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $settings = $config['components']['request'];
        unset($settings['parsers']);
        return new Request($settings);
    }

    public function testWithoutTrustedProxiesNoForwardingHeaderIsBelieved(): void
    {
        $request = $this->request(null, '172.18.0.1', ['X-Forwarded-For' => '198.51.100.7', 'Forwarded' => 'for=198.51.100.8']);

        $this->assertSame('172.18.0.1', $request->getUserIP());
    }

    public function testRegressionBehindATrustedProxyEachClientHasItsOwnAddress(): void
    {
        $first = $this->request('172.18.0.1', '172.18.0.1', ['X-Forwarded-For' => '198.51.100.7']);
        $this->assertSame('198.51.100.7', $first->getUserIP());

        $second = $this->request('172.16.0.0/12', '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9']);
        $this->assertSame('203.0.113.9', $second->getUserIP());
    }

    public function testAnAddressAClientPutInFrontOfTheProxysIsNotBelieved(): void
    {
        $request = $this->request('172.18.0.1', '172.18.0.1', ['X-Forwarded-For' => '192.0.2.1, 198.51.100.7']);

        $this->assertSame('198.51.100.7', $request->getUserIP(), 'The right-most address the trusted proxy appended.');
    }

    public function testTheChainOfTwoTrustedProxiesIsFollowed(): void
    {
        $request = $this->request('172.18.0.1,10.1.2.3', '172.18.0.1', ['X-Forwarded-For' => '192.0.2.1, 198.51.100.7, 10.1.2.3']);

        $this->assertSame('198.51.100.7', $request->getUserIP());
    }

    public function testAClientThatIsNoTrustedProxyCannotNameAnotherAddress(): void
    {
        $request = $this->request('172.18.0.1', '198.51.100.7', ['X-Forwarded-For' => '192.0.2.1']);

        $this->assertSame('198.51.100.7', $request->getUserIP());
    }

    public function testATrustedProxyChangesNeitherTheProtocolNorTheHostNorTheForwardedHeader(): void
    {
        $request = $this->request('172.18.0.1', '172.18.0.1', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'evil.example.com',
            'Forwarded' => 'for=192.0.2.1;proto=https',
        ]);

        $this->assertFalse($request->getIsSecureConnection());
        $this->assertFalse($request->getHeaders()->has('X-Forwarded-Host'));
        $this->assertSame('172.18.0.1', $request->getUserIP(), 'Forwarded is not believed.');
    }
}
