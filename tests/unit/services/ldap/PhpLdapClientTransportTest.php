<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapErrorText;
use app\services\ldap\LdapSettings;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The transport of the real PhpLdapClient (PHP's ldap extension, libldap)
 * against FakeLdapServer and sockets that never answer: every operation is
 * bounded by LDAP_TIMEOUT, and a setting that cannot be used opens no
 * connection. Each case runs in a child process with a deadline
 * ({@see LdapClientProcess}), so that a call that blocks fails the test.
 *
 * Regressions of the AD campaign (transport): TR-F01, a domain controller
 * that took the connection and never answered blocked a sign-in, and with
 * it a php-fpm worker, without end (5 such sign-ins took the whole instance
 * down); TR-F03, a typo of LDAP_ENCRYPTION (`ssl`, `tls`, `start_tls`)
 * connected without TLS and sent the service account's password in clear
 * text; TR-F14, a bind DN with an empty password was sent, which Active
 * Directory takes for an anonymous bind; TR-F07, a base DN that does not
 * exist passed the diagnostics; TR-F08, a user bind that got no answer was
 * recorded as a wrong password.
 */
final class PhpLdapClientTransportTest extends TestCase
{
    /** Seconds a child may take before the test fails: far above LDAP_TIMEOUT (1 s). */
    private const DEADLINE = 20;

    protected function setUp(): void
    {
        if (!extension_loaded('ldap')) {
            $this->markTestSkipped('The ldap extension is not loaded.');
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function params(int $port, array $overrides = []): array
    {
        return $overrides + [
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => $port,
            'encryption' => 'none',
            'timeout' => 1,
            'baseDn' => 'dc=test',
            'bindDn' => 'cn=svc,dc=test',
            'bindPassword' => 'svc-secret',
            'userFilter' => '(uid=%s)',
            'attrUid' => 'entryUUID',
        ];
    }

    /**
     * @param array{binds?: list<int|string|array{code: int, message: string}>, searches?: list<array<string, mixed>>} $script
     * @param array<string, mixed> $overrides
     * @return array{ok: bool, error: ?string, seconds: float}
     */
    private function runAgainst(array $script, string $operation, array $overrides = []): array
    {
        $server = FakeLdapServer::start($script);
        try {
            /** @var 'service-bind'|'user-bind'|'find-user'|'search-bases'|'service-bind-after-user-bind' $operation */
            $result = LdapClientProcess::run($this->params($server->port, $overrides), $operation, self::DEADLINE);
        } finally {
            $server->stop();
        }
        $this->assertNotNull($result, "{$operation} did not end within " . self::DEADLINE . ' s: no LDAP_TIMEOUT bounds it');
        return $result;
    }

    private function assertTimedOut(array $result, string $context): void
    {
        $this->assertFalse($result['ok']);
        $this->assertLessThan(6.0, $result['seconds'], 'bounded by LDAP_TIMEOUT (1 s), not by the deadline');
        $this->assertStringStartsWith($context . ': Timed out', (string)$result['error']);
        $this->assertStringContainsString(sprintf(LdapErrorText::HINT_TIMED_OUT, 1), (string)$result['error']);
    }

    public function testRegressionAServiceBindThatIsNeverAnsweredEndsAtTheTimeout(): void
    {
        $result = $this->runAgainst(['binds' => ['hang']], 'service-bind');
        $this->assertTimedOut($result, 'Service account bind failed');
    }

    public function testRegressionAStartTlsThatIsNeverAnsweredEndsAtTheTimeout(): void
    {
        // FakeLdapServer answers no StartTLS request.
        $result = $this->runAgainst([], 'service-bind', ['encryption' => 'starttls']);
        $this->assertTimedOut($result, 'STARTTLS failed');
    }

    public function testRegressionAUserSearchThatIsNeverAnsweredEndsAtTheTimeout(): void
    {
        $result = $this->runAgainst(['binds' => [0], 'searches' => [['hang' => true]]], 'find-user');
        $this->assertTimedOut($result, PhpLdapClient::USER_SEARCH_FAILED);
    }

    public function testRegressionAUserBindThatIsNeverAnsweredIsNoWrongPassword(): void
    {
        $result = $this->runAgainst(['binds' => [0, 'hang']], 'user-bind');
        $this->assertFalse($result['ok']);
        $this->assertLessThan(6.0, $result['seconds']);
        $prefix = (string)strstr(PhpLdapClient::USER_BIND_NO_VERDICT, '%s', true);
        $this->assertStringStartsWith($prefix . PhpLdapClient::USER_BIND_FAILED . ': Timed out', (string)$result['error']);
    }

    public function testRegressionAUserBindWhoseConnectionDropsIsNoWrongPassword(): void
    {
        $result = $this->runAgainst(['binds' => [0, 'drop']], 'user-bind');
        $this->assertFalse($result['ok']);
        $this->assertSame(
            sprintf(PhpLdapClient::USER_BIND_NO_VERDICT, PhpLdapClient::USER_BIND_FAILED . ": Can't contact LDAP server; hint: " . LdapErrorText::HINT_UNREACHABLE),
            $result['error'],
        );
    }

    /**
     * @return array<string, array{0: 'service-bind'|'find-user'}>
     */
    public static function operationsThatBindTheServiceAccountFirst(): array
    {
        return ['service bind' => ['service-bind'], 'user search of a sign-in' => ['find-user']];
    }

    /**
     * Regression (AD re-test F1): the service bind on a connection that
     * never worked was sent again on a new one after `Can't contact LDAP
     * server`, so a domain controller that took the connection and never
     * ended the TLS handshake (or one that could not be reached) cost every
     * LDAP sign-in twice LDAP_TIMEOUT per entry of LDAP_HOST (10.35 s at the
     * default 5 s), and the hint said `no connection` instead of that it
     * timed out.
     *
     * @param 'service-bind'|'find-user' $operation
     */
    #[DataProvider('operationsThatBindTheServiceAccountFirst')]
    public function testRegressionATlsHandshakeThatNeverEndsCostsOneTimeout(string $operation): void
    {
        [$result, $connected] = $this->runAgainstAListener($operation, ['encryption' => 'ldaps', 'timeout' => 2]);
        $this->assertTrue($connected);
        $this->assertFalse($result['ok']);
        $this->assertGreaterThanOrEqual(1.9, $result['seconds'], 'it waited for the handshake');
        $this->assertLessThan(3.5, $result['seconds'], 'one LDAP_TIMEOUT (2 s), not two');
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server; hint: " . sprintf(LdapErrorText::HINT_CONNECT_TIMED_OUT, 2),
            $result['error'],
        );
    }

    /**
     * Regression (AD re-test F1): a service bind whose new connection is
     * dropped is not sent a second time: only a connection that worked can
     * have been lost.
     */
    public function testRegressionAServiceBindOnANewConnectionIsSentOnce(): void
    {
        $result = $this->runAgainst(['binds' => ['drop', 0]], 'service-bind');
        $this->assertFalse($result['ok']);
        $this->assertSame("Service account bind failed: Can't contact LDAP server; hint: " . LdapErrorText::HINT_UNREACHABLE, $result['error']);
    }

    public function testTheServiceBindOfAConnectionThatWorkedAndWasLostIsSentOnANewOne(): void
    {
        // The service bind, the user's, then the service bind of the group
        // search, which the directory drops: sent again on a new connection.
        $result = $this->runAgainst(['binds' => [0, 0, 'drop', 0]], 'service-bind-after-user-bind');
        $this->assertTrue($result['ok'], (string)$result['error']);
        $this->assertNull($result['error']);
    }

    public function testAServiceBindRefusedOnAConnectionThatWorkedIsNotSentAgain(): void
    {
        $result = $this->runAgainst(['binds' => [0, 0, 49, 0]], 'service-bind-after-user-bind');
        $this->assertFalse($result['ok']);
        $this->assertSame('Service account bind failed: Invalid credentials', $result['error']);
    }

    public function testAWrongPasswordIsStillInvalidCredentials(): void
    {
        $result = $this->runAgainst(['binds' => [0, 49]], 'user-bind');
        $this->assertFalse($result['ok']);
        $this->assertSame(PhpLdapClient::USER_BIND_FAILED . ': Invalid credentials', $result['error']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function encryptionTypos(): array
    {
        return ['ssl' => ['ssl'], 'tls' => ['tls'], 'start_tls' => ['start_tls'], 'ldap' => ['ldap']];
    }

    #[DataProvider('encryptionTypos')]
    public function testRegressionATypoOfLdapEncryptionOpensNoConnection(string $typo): void
    {
        [$result, $connected] = $this->runAgainstAListener('service-bind', ['encryption' => $typo]);
        $this->assertFalse($result['ok']);
        $this->assertSame(sprintf(LdapSettings::ENCRYPTION_INVALID, $typo), $result['error']);
        $this->assertFalse($connected, 'nothing, the password least of all, was sent');
    }

    public function testRegressionABindDnWithoutPasswordOpensNoConnection(): void
    {
        [$result, $connected] = $this->runAgainstAListener('service-bind', ['bindPassword' => '']);
        $this->assertFalse($result['ok']);
        $this->assertSame(LdapSettings::BIND_PASSWORD_MISSING, $result['error']);
        $this->assertFalse($connected, 'no bind that Active Directory would take for an anonymous one');
    }

    public function testRegressionAMissingBaseDnFailsTheReadOfTheSearchBases(): void
    {
        $result = $this->runAgainst(
            ['binds' => [0], 'searches' => [['code' => 32, 'message' => '0000208D: NameErr: DSID-03100241, problem 2001 (NO_OBJECT)']]],
            'search-bases',
        );
        $this->assertFalse($result['ok']);
        $this->assertSame(PhpLdapClient::BASE_DN_READ_FAILED . ': No such object', $result['error']);
    }

    public function testAnAnonymousBindThatMayNotReadTheGroupBaseFailsIt(): void
    {
        $result = $this->runAgainst(
            ['binds' => [0], 'searches' => [['code' => 0], ['code' => 1, 'message' => '000004DC: LdapErr: DSID-0C090A5C']]],
            'search-bases',
            ['groupBaseDn' => 'ou=groups,dc=test'],
        );
        $this->assertFalse($result['ok']);
        $this->assertSame(PhpLdapClient::GROUP_BASE_DN_READ_FAILED . ': Operations error', $result['error']);
    }

    public function testSearchBasesThatExistPass(): void
    {
        $result = $this->runAgainst(['binds' => [0], 'searches' => [['code' => 0], ['code' => 0]]], 'search-bases', ['groupBaseDn' => 'ou=groups,dc=test']);
        $this->assertTrue($result['ok']);
        $this->assertNull($result['error']);
    }

    /**
     * The result of $operation against a socket that takes connections and
     * never answers, and whether the client connected to it.
     *
     * @param 'service-bind'|'user-bind'|'find-user'|'search-bases' $operation
     * @param array<string, mixed> $overrides
     * @return array{0: array{ok: bool, error: ?string, seconds: float}, 1: bool}
     */
    private function runAgainstAListener(string $operation, array $overrides): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($listener, false), ':'), 1);
        try {
            $result = LdapClientProcess::run($this->params($port, $overrides), $operation, self::DEADLINE);
            $this->assertNotNull($result, "{$operation} did not end: it connected and waits for an answer");
            // A connection the client opened waits in the backlog: the
            // listener is readable.
            $read = [$listener];
            $write = null;
            $except = null;
            $pending = stream_select($read, $write, $except, 0);
        } finally {
            fclose($listener);
        }
        return [$result, $pending === 1];
    }
}
