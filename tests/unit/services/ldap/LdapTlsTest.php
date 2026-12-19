<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapErrorText;
use PHPUnit\Framework\TestCase;

/**
 * LDAPS against a fake directory with a certificate of its own CA: the CA
 * of LDAP_CA_CERT is the one the connection trusts, a certificate it does
 * not trust or that names another host fails with the reason and a hint,
 * and a connection without verification leaves the next one verified.
 *
 * Regressions: TR-F05 of the AD campaign (no setting took the CA of the
 * directory: only LDAPTLS_CACERT in .env, which no document named), TR-F06
 * (every TLS failure said only "Can't contact LDAP server"), and the
 * process-wide LDAPTLS_REQCERT=never that LDAP_VERIFY_PEER=false set up to
 * 2.18.0 (putenv), which turned verification off for every later
 * connection of the PHP worker.
 */
final class LdapTlsTest extends TestCase
{
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/ldap-tls-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700);
        // libldap checks a certificate for `localhost` against the host's
        // own name: the fake directory is named by its address.
        self::issue('IP:127.0.0.1', 'right');
        self::issue('DNS:other.example.test', 'wrong-name');
    }

    public static function tearDownAfterClass(): void
    {
        foreach ((array)glob(self::$dir . '/*') as $file) {
            unlink((string)$file);
        }
        rmdir(self::$dir);
    }

    /**
     * A self-signed certificate for $altName (its subjectAltName, and its
     * CN without the type) that is its own CA: $name.pem (the certificate,
     * LDAP_CA_CERT) and $name.key.
     */
    private static function issue(string $altName, string $name): void
    {
        $config = self::$dir . '/' . $name . '.cnf';
        file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nbasicConstraints = critical,CA:TRUE\n"
            . "keyUsage = critical,keyCertSign,digitalSignature,keyEncipherment\nsubjectAltName = {$altName}\n");
        $options = ['config' => $config, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => substr($altName, (int)strpos($altName, ':') + 1)], $key, $options);
        self::assertNotFalse($csr);
        self::assertNotTrue($csr);
        $cert = openssl_csr_sign($csr, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
        self::assertNotFalse($cert);
        openssl_x509_export_to_file($cert, self::$dir . '/' . $name . '.pem');
        openssl_pkey_export_to_file($key, self::$dir . '/' . $name . '.key');
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{ok: bool, error: ?string, seconds: float}
     */
    private function bind(string $cert, array $overrides, string $operation = 'service-bind'): array
    {
        $server = FakeLdapServer::start([
            'binds' => [0, 0, 0],
            'tls' => ['cert' => self::$dir . '/' . $cert . '.pem', 'key' => self::$dir . '/' . $cert . '.key'],
        ]);
        try {
            $result = LdapClientProcess::run($overrides + [
                'enabled' => true,
                'host' => '127.0.0.1',
                'port' => $server->port,
                'encryption' => 'ldaps',
                'baseDn' => 'dc=test',
                'bindDn' => 'cn=svc,dc=test',
                'bindPassword' => 'svc-secret',
                'timeout' => 3,
            ], $operation, 20);
        } finally {
            $server->stop();
        }
        $this->assertNotNull($result, 'the connection ended within its deadline');
        return $result;
    }

    public function testRegressionTheCaOfLdapCaCertIsTrusted(): void
    {
        $result = $this->bind('right', ['caCert' => self::$dir . '/right.pem']);
        $this->assertTrue($result['ok'], (string)$result['error']);
    }

    public function testRegressionACertificateNoCaVouchesForFailsWithTheReasonAndAHint(): void
    {
        $result = $this->bind('right', []);
        $this->assertFalse($result['ok']);
        $this->assertStringStartsWith("Service account bind failed: Can't contact LDAP server (", (string)$result['error']);
        $this->assertStringContainsString('certificate verify failed', (string)$result['error']);
        $this->assertStringEndsWith('; hint: ' . LdapErrorText::HINT_CERTIFICATE, (string)$result['error']);
    }

    public function testRegressionACertificateOfAnotherHostFailsWithTheReasonAndAHint(): void
    {
        $result = $this->bind('wrong-name', ['caCert' => self::$dir . '/wrong-name.pem']);
        $this->assertFalse($result['ok']);
        $this->assertStringEndsWith('; hint: ' . LdapErrorText::HINT_HOST_NAME, (string)$result['error']);
    }

    public function testRegressionAConnectionWithoutVerificationLeavesTheNextOneVerified(): void
    {
        $unverified = $this->bind('right', ['verifyPeer' => 'false']);
        $this->assertTrue($unverified['ok'], 'verification off takes any certificate');

        $result = $this->bind('right', [], 'service-bind-after-unverified');
        $this->assertFalse($result['ok'], 'the second connection of the process verifies again');
        $this->assertStringEndsWith('; hint: ' . LdapErrorText::HINT_CERTIFICATE, (string)$result['error']);
    }
}
