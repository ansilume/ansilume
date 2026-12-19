<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapConfig;
use app\services\ldap\LdapGroupKeyRead;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\TestCase;

/**
 * PhpLdapClient::hasGroupOfKey(), PHP's ldap extension and libldap against
 * a fake directory server ({@see FakeLdapServer}): the lookups with which
 * ldap/test-connection checks that every key of LDAP_ROLE_MAPPING names a
 * group (critic N2 of the AD campaign).
 */
final class PhpLdapClientGroupKeysTest extends TestCase
{
    private const GROUP_BASE = 'ou=groups,dc=test';
    private const ADMINS = 'cn=Ansilume Admins,ou=groups,dc=test';

    private ?FakeLdapServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /**
     * @param array{binds?: list<int>, searches?: list<array<string, mixed>>} $script
     */
    private function client(array $script): PhpLdapClient
    {
        $this->server = FakeLdapServer::start($script);
        return new PhpLdapClient(LdapConfig::fromArray([
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => $this->server->port,
            'timeout' => 3,
            'baseDn' => 'dc=test',
            'groupBaseDn' => self::GROUP_BASE,
            'groupNameAttr' => 'cn',
        ]));
    }

    public function testADnKeyIsReadAsItsOwnEntry(): void
    {
        $client = $this->client(['searches' => [[
            'base' => self::ADMINS,
            'requires' => ['1.1'],
            'entries' => [['dn' => self::ADMINS, 'attrs' => []]],
        ]]]);

        $this->assertTrue($client->hasGroupOfKey(self::ADMINS));
        $this->assertNull($client->getLastError());
    }

    /**
     * regression N2: the DN of a group moved to another OU names no entry,
     * which the directory answers with noSuchObject: no group, no error.
     */
    public function testRegressionADnKeyWithoutAnEntryNamesNoGroup(): void
    {
        $client = $this->client(['searches' => [['code' => 32, 'message' => 'No such object']]]);

        $this->assertFalse($client->hasGroupOfKey(self::ADMINS));
        $this->assertNull($client->getLastError());
    }

    public function testADnKeyTheDirectoryCannotReadAsADnNamesNoGroup(): void
    {
        $client = $this->client(['searches' => [['code' => 34, 'message' => 'invalid DN']]]);

        $this->assertFalse($client->hasGroupOfKey(self::ADMINS));
        $this->assertNull($client->getLastError());
    }

    public function testANameKeyIsSearchedUnderTheGroupSearchBase(): void
    {
        $client = $this->client(['searches' => [[
            'base' => self::GROUP_BASE,
            'requires' => ['cn', 'Ansilume Admins', '1.1'],
            'entries' => [['dn' => self::ADMINS, 'attrs' => []]],
        ]]]);

        $this->assertTrue($client->hasGroupOfKey('Ansilume Admins'));
        $this->assertNull($client->getLastError());
    }

    public function testANameKeyThatNoEntryHasNamesNoGroup(): void
    {
        $client = $this->client(['searches' => [['base' => self::GROUP_BASE, 'entries' => []]]]);

        $this->assertFalse($client->hasGroupOfKey('Ansilume Admns'));
        $this->assertNull($client->getLastError());
    }

    /**
     * A name with filter characters is one value of an equality filter: the
     * directory gets the name as it is, never a substring filter or a
     * filter that does not parse.
     */
    public function testANameKeyIsEscapedInTheFilter(): void
    {
        $client = $this->client(['searches' => [['requires' => ['Ops (*)\\'], 'entries' => []]]]);

        $this->assertFalse($client->hasGroupOfKey('Ops (*)\\'));
        $this->assertNull($client->getLastError());
        $this->assertSame('(cn=Ops \\28\\2a\\29\\5c)', LdapGroupKeyRead::nameFilter($client->getConfig(), 'Ops (*)\\'));
    }

    /**
     * A name search that fails, also with noSuchObject (the group search
     * base itself is gone), says nothing about the key: null, with why.
     */
    public function testALookupThatFailsAnswersNullWithTheDirectoryError(): void
    {
        $client = $this->client(['searches' => [['code' => 32, 'message' => 'No such object']]]);

        $this->assertNull($client->hasGroupOfKey('Ansilume Admins'));
        $this->assertSame(sprintf(LdapGroupKeyRead::FAILED, 'Ansilume Admins') . ': No such object', $client->getLastError());
    }

    public function testAReadOfADnKeyThatFailsAnswersNullWithTheDirectoryError(): void
    {
        $client = $this->client(['searches' => [['code' => 10]]]);

        $this->assertNull($client->hasGroupOfKey(self::ADMINS));
        $this->assertSame(sprintf(LdapGroupKeyRead::FAILED, self::ADMINS) . ': Referral', $client->getLastError());
    }

    public function testAFailedServiceBindAnswersNullWithTheBindError(): void
    {
        $client = $this->client(['binds' => [49]]);

        $this->assertNull($client->hasGroupOfKey(self::ADMINS));
        $this->assertSame('Service account bind failed: Invalid credentials', $client->getLastError());
    }

    public function testEachLookupReportsOnlyItsOwnOutcome(): void
    {
        $client = $this->client(['searches' => [['code' => 1], ['entries' => [['dn' => self::ADMINS, 'attrs' => []]]]]]);
        $this->assertNull($client->hasGroupOfKey(self::ADMINS));

        $this->assertTrue($client->hasGroupOfKey(self::ADMINS));
        $this->assertNull($client->getLastError());
    }
}
