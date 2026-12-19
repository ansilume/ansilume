<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapConfig;
use app\services\ldap\LdapConnector;
use app\services\ldap\LdapConsoleLines;
use PHPUnit\Framework\TestCase;

/**
 * The texts of the ldap/* console commands that the AD re-test found
 * wrong: the CA file of ldap/test-connection with LDAPTLS_CACERT, and the
 * message of a CA file the PHP processes cannot read.
 */
final class LdapConsoleLinesTest extends TestCase
{
    private string|false $legacy = false;

    protected function setUp(): void
    {
        $this->legacy = getenv('LDAPTLS_CACERT');
    }

    protected function tearDown(): void
    {
        putenv($this->legacy === false ? 'LDAPTLS_CACERT' : 'LDAPTLS_CACERT=' . $this->legacy);
    }

    /**
     * Regression (AD re-test): with LDAPTLS_CACERT and no LDAP_CA_CERT, the
     * line said `the system CAs`, while libldap read LDAPTLS_CACERT.
     */
    public function testRegressionTheCaFileNamesLdaptlsCacert(): void
    {
        putenv('LDAPTLS_CACERT=/etc/ssl/legacy/ca.pem');
        $this->assertSame(sprintf(LdapConsoleLines::CA_FILE_LEGACY, '/etc/ssl/legacy/ca.pem'), LdapConsoleLines::caFile(''));
        $this->assertSame('/etc/ssl/ldap/ca.pem', LdapConsoleLines::caFile('/etc/ssl/ldap/ca.pem'), 'LDAP_CA_CERT comes first');

        putenv('LDAPTLS_CACERT=  ');
        $this->assertSame(LdapConsoleLines::CA_FILE_SYSTEM, LdapConsoleLines::caFile(''));
        putenv('LDAPTLS_CACERT');
        $this->assertSame(LdapConsoleLines::CA_FILE_SYSTEM, LdapConsoleLines::caFile(''));
    }

    /**
     * Regression (AD re-test): the message of a CA file the PHP processes
     * cannot read said where to mount it, not that www-data must read it.
     */
    public function testRegressionAnUnreadableCaFileSaysToMakeItReadable(): void
    {
        if (!extension_loaded('ldap')) {
            $this->markTestSkipped('The ldap extension is not loaded.');
        }
        $opened = LdapConnector::open(LdapConfig::fromArray([
            'enabled' => true,
            'host' => '127.0.0.1',
            'encryption' => 'ldaps',
            'baseDn' => 'dc=test',
            'caCert' => '/nonexistent/ldap-ca.pem',
        ]));

        $this->assertNull($opened['connection']);
        $this->assertSame(sprintf(LdapConnector::CA_CERT_UNREADABLE, '/nonexistent/ldap-ca.pem'), $opened['error']);
        $this->assertStringContainsString('chmod 644', (string)$opened['error']);
    }

    public function testTheChangesOfASync(): void
    {
        $this->assertSame([], LdapConsoleLines::changes([], ['added' => [], 'removed' => []]));
        $this->assertSame(
            ['email a@x → b@x', 'roles +admin,operator -(none)'],
            LdapConsoleLines::changes(['email' => ['from' => 'a@x', 'to' => 'b@x']], ['added' => ['admin', 'operator'], 'removed' => []]),
        );
    }
}
