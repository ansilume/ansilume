<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapMappedGroups;
use PHPUnit\Framework\TestCase;

/**
 * Whether the directory has the group of every key of LDAP_ROLE_MAPPING
 * (critic N2 of the AD campaign): a key that names no group, by a typo or
 * because the group was moved or renamed in the directory, gave its role to
 * nobody, every sign-in and ldap/sync revoked the role from its holders, and
 * ldap/test-connection said OK.
 */
final class LdapMappedGroupsTest extends TestCase
{
    private const GROUP_BASE = 'OU=Groups,DC=corp,DC=example';
    private const ADMINS = 'CN=Ansilume Admins,OU=Groups,DC=corp,DC=example';
    private const USER = 'CN=Jane,OU=Users,DC=corp,DC=example';

    /**
     * @param array<string, string> $mapping
     */
    private function client(array $mapping): FakeLdapClient
    {
        return new FakeLdapClient(LdapConfig::fromArray([
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'DC=corp,DC=example',
            'groupBaseDn' => self::GROUP_BASE,
            'roleMapping' => $mapping,
        ]));
    }

    public function testEveryKeyThatNamesAGroupPasses(): void
    {
        $client = $this->client([self::ADMINS => 'admin', 'Ansilume Operators' => 'operator']);
        $client->addGroupMembership(self::USER, 'Ansilume Admins', self::ADMINS);
        $client->addGroupMembership(self::USER, 'ansilume operators', 'CN=ansilume operators,' . self::GROUP_BASE);

        $this->assertSame(['missing' => [], 'error' => null], LdapMappedGroups::check($client, $client->getConfig()));
    }

    /**
     * regression N2: the mapped group was moved to another OU, so its DN key
     * names no entry; the check names the key, its role and why.
     */
    public function testRegressionADnKeyOfAGroupMovedToAnotherOuFails(): void
    {
        $client = $this->client([self::ADMINS => 'admin']);
        $client->addGroupMembership(self::USER, 'Ansilume Admins', 'CN=Ansilume Admins,OU=Moved,OU=Groups,DC=corp,DC=example');

        $check = LdapMappedGroups::check($client, $client->getConfig());

        $missing = [['key' => self::ADMINS, 'role' => 'admin', 'reason' => LdapMappedGroups::NO_SUCH_DN]];
        $this->assertSame($missing, $check['missing']);
        $this->assertSame(
            sprintf(LdapMappedGroups::NOT_FOUND, 1, sprintf(LdapMappedGroups::KEY, self::ADMINS, 'admin', LdapMappedGroups::NO_SUCH_DN)),
            $check['error']
        );
    }

    public function testRegressionANameKeyWithATypoFails(): void
    {
        $client = $this->client(['Ansilume Admns' => 'admin', 'Ansilume Admins' => 'admin']);
        $client->addGroupMembership(self::USER, 'Ansilume Admins', self::ADMINS);

        $check = LdapMappedGroups::check($client, $client->getConfig());

        $reason = sprintf(LdapMappedGroups::NO_SUCH_NAME, self::GROUP_BASE, 'cn');
        $this->assertSame([['key' => 'Ansilume Admns', 'role' => 'admin', 'reason' => $reason]], $check['missing']);
        $this->assertStringStartsWith('1 key(s) of LDAP_ROLE_MAPPING name no group of the directory: "Ansilume Admns" (role "admin")', (string)$check['error']);
    }

    /**
     * A DN key outside the group search base fails without a read: the
     * group search never finds that group, whether it exists or not.
     */
    public function testADnKeyOutsideTheGroupSearchBaseFailsWithoutALookup(): void
    {
        $outside = 'CN=Ansilume Admins,OU=Elsewhere,DC=corp,DC=example';
        $client = $this->client([$outside => 'admin']);
        $client->addGroupMembership(self::USER, 'Ansilume Admins', $outside);
        $client->setGroupKeyFailure('no lookup expected');

        $check = LdapMappedGroups::check($client, $client->getConfig());

        $this->assertSame(
            [['key' => $outside, 'role' => 'admin', 'reason' => sprintf(LdapMappedGroups::OUTSIDE_GROUP_BASE, self::GROUP_BASE)]],
            $check['missing']
        );
    }

    public function testADnKeyInAnotherSpellingIsUnderTheBaseAndFound(): void
    {
        $client = $this->client(['cn=ansilume admins , ou=groups, dc=corp,dc=example' => 'admin']);
        $client->addGroupMembership(self::USER, 'Ansilume Admins', self::ADMINS);

        $this->assertSame([], LdapMappedGroups::check($client, $client->getConfig())['missing']);
    }

    /**
     * A lookup that fails says nothing about the key: the check fails with
     * its error and stops there.
     */
    public function testALookupThatFailsFailsTheCheckWithItsError(): void
    {
        $client = $this->client(['Missing' => 'viewer', self::ADMINS => 'admin', 'Later' => 'operator']);
        $client->setGroupKeyFailure('Looking up the group failed: Busy');

        $check = LdapMappedGroups::check($client, $client->getConfig());

        $this->assertSame(['missing' => [], 'error' => 'Looking up the group failed: Busy'], $check);
    }

    public function testAFailedServiceBindFailsTheCheckWithTheBindError(): void
    {
        $client = $this->client([self::ADMINS => 'admin']);
        $client->failServiceBind();

        $this->assertSame(['missing' => [], 'error' => FakeLdapClient::SERVICE_BIND_FAILURE], LdapMappedGroups::check($client, $client->getConfig()));
    }

    public function testWithoutAMappingNothingIsChecked(): void
    {
        $client = $this->client([]);
        $client->setGroupKeyFailure('no lookup expected');

        $this->assertSame(['missing' => [], 'error' => null], LdapMappedGroups::check($client, $client->getConfig()));
    }

    public function testTheErrorNamesEveryMissingKey(): void
    {
        $missing = [
            ['key' => 'A', 'role' => 'admin', 'reason' => 'r1'],
            ['key' => 'B', 'role' => 'viewer', 'reason' => 'r2'],
        ];

        $this->assertSame(
            sprintf(LdapMappedGroups::NOT_FOUND, 2, '"A" (role "admin"): r1; "B" (role "viewer"): r2'),
            LdapMappedGroups::errorOf($missing)
        );
        $this->assertNull(LdapMappedGroups::errorOf([]));
    }
}
