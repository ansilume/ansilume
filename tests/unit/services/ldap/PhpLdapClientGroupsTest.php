<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapConfig;
use app\services\ldap\LdapGroup;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\TestCase;

/**
 * The group search of the production client against a fake directory
 * ({@see FakeLdapServer}) that answers as Active Directory does:
 *
 * - GR-F12: Active Directory answers a search without the paged results
 *   control with at most MaxPageSize (1000) entries and `Size limit
 *   exceeded`. The client searched without it, so a user in more groups
 *   failed every sign-in (and, up to GR-F02's fix, lost their roles). The
 *   Samba test bed does not enforce MaxPageSize: only this test shows it.
 * - GR-F07: groups were searched under LDAP_BASE_DN only; LDAP_GROUP_BASE_DN
 *   names another base.
 * - GR-F03: the client answered only the names of the groups, so no mapping
 *   could tell two groups of one name apart; it answers their DNs too.
 */
final class PhpLdapClientGroupsTest extends TestCase
{
    private const USER_DN = 'uid=jdoe,dc=test';

    private ?FakeLdapServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /**
     * @param list<array<string, mixed>> $searches
     * @param array<string, mixed> $overrides
     */
    private function client(array $searches, array $overrides = []): PhpLdapClient
    {
        $this->server = FakeLdapServer::start(['searches' => $searches]);
        return new PhpLdapClient(LdapConfig::fromArray($overrides + [
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => $this->server->port,
            'timeout' => 3,
            'baseDn' => 'dc=test',
            'userFilter' => '(uid=%s)',
            'groupFilter' => '(member=%s)',
        ]));
    }

    /**
     * @return array{dn: string, attrs: array<string, list<string>>}
     */
    private static function group(string $name, string $ou = 'groups'): array
    {
        return ['dn' => "cn={$name},ou={$ou},dc=test", 'attrs' => ['cn' => [$name]]];
    }

    /**
     * regression GR-F12: the group search asks page by page with the paged
     * results control and reads every page, as Active Directory needs for
     * a user in more groups than MaxPageSize.
     */
    public function testRegressionTheGroupSearchReadsEveryPageOfAPagedAnswer(): void
    {
        $client = $this->client([
            ['paged' => true, 'entries' => [self::group('g1'), self::group('g2')], 'cookie' => 'page-2'],
            ['paged' => true, 'expectCookie' => 'page-2', 'entries' => [self::group('g3')], 'cookie' => 'page-3'],
            ['paged' => true, 'expectCookie' => 'page-3', 'entries' => [self::group('g4')]],
        ]);

        $this->assertSame(['g1', 'g2', 'g3', 'g4'], $client->findUserGroups(self::USER_DN));
        $this->assertNull($client->getLastError());
    }

    /**
     * Without the control, the directory answers `Size limit exceeded`: the
     * search failed, which says nothing of the user's groups.
     */
    public function testAPageThatFailsFailsTheWholeSearch(): void
    {
        $client = $this->client([
            ['paged' => true, 'entries' => [self::group('g1')], 'cookie' => 'page-2'],
            ['code' => 4, 'message' => 'Size limit exceeded'],
        ]);

        $this->assertSame([], $client->findUserGroupEntries(self::USER_DN), 'not the first page as if it were all');
        $this->assertSame(PhpLdapClient::GROUP_SEARCH_FAILED . ': Size limit exceeded', $client->getLastError());
    }

    public function testASearchOfMorePagesThanTheLimitFails(): void
    {
        $pages = [];
        for ($i = 0; $i < PhpLdapClient::GROUP_PAGES_MAX; $i++) {
            $pages[] = ['paged' => true, 'entries' => [self::group("g{$i}")], 'cookie' => "after-{$i}"];
        }
        $client = $this->client($pages);

        $this->assertSame([], $client->findUserGroups(self::USER_DN));
        $this->assertSame(PhpLdapClient::GROUP_SEARCH_FAILED . ': ' . PhpLdapClient::GROUP_SEARCH_TOO_MANY, $client->getLastError());
        $this->assertSame(PhpLdapClient::GROUP_PAGE_SIZE * PhpLdapClient::GROUP_PAGES_MAX, 100000, 'the limit the message names');
    }

    public function testADirectoryThatIgnoresTheControlAnswersEveryGroupAtOnce(): void
    {
        $client = $this->client([['entries' => [self::group('g1'), self::group('g2')]]]);

        $this->assertSame(['g1', 'g2'], $client->findUserGroups(self::USER_DN));
        $this->assertNull($client->getLastError());
    }

    /**
     * regression GR-F03: each group comes with its DN, so that two groups of
     * one name in different OUs are told apart; a group without a name
     * still has its DN.
     */
    public function testRegressionEachGroupComesWithItsDn(): void
    {
        $client = $this->client([['entries' => [
            self::group('Ansilume Admins'),
            self::group('Ansilume Admins', 'finance'),
            ['dn' => 'cn=nameless,dc=test', 'attrs' => []],
        ]]]);

        $this->assertEquals(
            [
                new LdapGroup('cn=Ansilume Admins,ou=groups,dc=test', 'Ansilume Admins'),
                new LdapGroup('cn=Ansilume Admins,ou=finance,dc=test', 'Ansilume Admins'),
                new LdapGroup('cn=nameless,dc=test', ''),
            ],
            $client->findUserGroupEntries(self::USER_DN)
        );
    }

    /**
     * GR-F07: LDAP_GROUP_BASE_DN is where groups are searched; without it,
     * LDAP_BASE_DN.
     */
    public function testTheGroupSearchRunsUnderTheGroupBaseDn(): void
    {
        $client = $this->client([['base' => 'ou=groups,dc=corp', 'entries' => [self::group('g1')]]], ['groupBaseDn' => 'ou=groups,dc=corp']);
        $this->assertSame(['g1'], $client->findUserGroups(self::USER_DN));
        $this->assertNull($client->getLastError());
        $this->server?->stop();

        $client = $this->client([['base' => 'dc=test', 'entries' => [self::group('g1')]]]);
        $this->assertSame(['g1'], $client->findUserGroups(self::USER_DN));
        $this->server?->stop();

        $client = $this->client([['base' => 'ou=groups,dc=corp', 'entries' => [self::group('g1')]]]);
        $this->assertSame([], $client->findUserGroups(self::USER_DN));
        $this->assertSame(PhpLdapClient::GROUP_SEARCH_FAILED . ': No such object', $client->getLastError());
    }
}
