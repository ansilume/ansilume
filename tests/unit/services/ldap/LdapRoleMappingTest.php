<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapDistinguishedName;
use app\services\ldap\LdapRoleMapping;
use app\services\ldap\LdapService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LDAP_ROLE_MAPPING as the groups findings of the AD campaign found it:
 *
 * - GR-F06: a value that did not parse (a trailing comma, a `#` that .env
 *   cut, a pair without a group) became an empty mapping without a word,
 *   and the next sign-in or ldap/sync revoked every mapped role.
 * - GR-F13: two keys that differ only by case and map to different roles:
 *   the later one won, by the order of the JSON.
 * - GR-F09: names compared with strtolower(), which folds only A-Z: the key
 *   `groups-äöü-admins` matched no group `groups-ÄÖÜ-Admins`.
 * - GR-F03: names are not unique (a `cn` is unique only in its OU), so a
 *   mapping key can be a group's DN, which only that group matches.
 * - GR-F01: a role name with a trailing blank was kept as written.
 */
final class LdapRoleMappingTest extends TestCase
{
    private const ADMINS_DN = 'CN=Ansilume Admins,OU=Groups,DC=corp,DC=example,DC=com';

    private const FAKE_ADMINS_DN = 'CN=Ansilume Admins,OU=Finance,OU=Users,DC=corp,DC=example,DC=com';

    /** @var array<string, mixed> */
    private array $originalLdapParams = [];

    protected function setUp(): void
    {
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : [];
    }

    protected function tearDown(): void
    {
        \Yii::$app->params['ldap'] = $this->originalLdapParams;
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidValues(): array
    {
        return [
            'trailing comma' => ['{"Ansilume Admins":"admin",}', 'it is no JSON object'],
            'cut at an unquoted # by .env' => ['{"Team', 'it is no JSON object'],
            'a JSON list' => ['["admin"]', 'it is no JSON object'],
            'a string' => ['"admin"', 'it is no JSON object'],
            'empty group (an unquoted $ replaced by Compose)' => ['{"":"admin","Ops":"operator"}', LdapRoleMapping::NO_GROUP],
            'no role name' => ['{"Admins":""}', sprintf(LdapRoleMapping::NO_ROLE, 'Admins')],
            'a role that is no string' => ['{"Admins":1}', sprintf(LdapRoleMapping::NO_ROLE, 'Admins')],
            'one group in two cases, two roles' => ['{"ansilume admins":"viewer","Ansilume Admins":"admin"}', sprintf(LdapRoleMapping::CONFLICT, 'ansilume admins', 'Ansilume Admins')],
            'the same, the other order' => ['{"Ansilume Admins":"admin","ansilume admins":"viewer"}', sprintf(LdapRoleMapping::CONFLICT, 'Ansilume Admins', 'ansilume admins')],
            'one DN in two spellings, two roles' => ['{"CN=Admins,DC=corp":"admin","cn=admins, dc=CORP":"viewer"}', sprintf(LdapRoleMapping::CONFLICT, 'CN=Admins,DC=corp', 'cn=admins, dc=CORP')],
            'umlauts in two cases, two roles' => ['{"Büro":"admin","BÜRO":"viewer"}', sprintf(LdapRoleMapping::CONFLICT, 'Büro', 'BÜRO')],
        ];
    }

    /**
     * regression GR-F06, GR-F13: an invalid mapping is refused with its
     * reason instead of becoming an empty one (or one whose order decides).
     */
    #[DataProvider('invalidValues')]
    public function testRegressionAnInvalidMappingIsRefusedWithItsReason(string $raw, string $reason): void
    {
        $mapping = LdapRoleMapping::parse($raw);

        $this->assertSame([], $mapping->map);
        $this->assertNotNull($mapping->error);
        $this->assertStringStartsWith(sprintf(LdapRoleMapping::INVALID, ''), $mapping->error);
        $this->assertStringContainsString($reason, $mapping->error);
        $config = LdapConfig::fromArray(['roleMapping' => $raw]);
        $this->assertSame($mapping->error, $config->roleMappingError);
        $this->assertSame($mapping->error, $config->configProblem());
        $this->assertFalse($config->rolesAreManaged());
    }

    public function testAnEmptyValueOrObjectMapsNothingWithoutAnError(): void
    {
        foreach (['', '  ', '{}'] as $raw) {
            $mapping = LdapRoleMapping::parse($raw);
            $this->assertSame([], $mapping->map, $raw);
            $this->assertNull($mapping->error, $raw);
        }
        $this->assertNull(LdapRoleMapping::of(null)->error);
        $this->assertNull(LdapConfig::fromArray([])->roleMappingError);
    }

    /**
     * regression GR-F01: a role name and a group name are trimmed, and two
     * spellings of one group that give one role are fine.
     */
    public function testRegressionNamesAndRolesAreTrimmed(): void
    {
        $mapping = LdapRoleMapping::parse('{" Ansilume Ops ":"operator ","ansilume ops":"operator"}');

        $this->assertNull($mapping->error);
        $this->assertSame(['Ansilume Ops' => 'operator', 'ansilume ops' => 'operator'], $mapping->map);
        $this->assertSame(['operator'], $mapping->rolesFor(['ANSILUME OPS'], [], ''));
        $this->assertSame('Viewer', LdapConfig::fromArray(['defaultRole' => ' Viewer '])->defaultRole);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function groupNames(): array
    {
        return [
            'umlauts lower in the key, upper in the directory' => ['groups-äöü-admins', 'groups-ÄÖÜ-Admins', true],
            'umlauts upper in the key, lower in the directory' => ['GROUPS-ÄÖÜ-ADMINS', 'groups-äöü-admins', true],
            'mixed' => ['GROUPS-äöü-ADMINS', 'groups-ÄÖÜ-Admins', true],
            'capital sharp s' => ['STRASSE-ẞ', 'strasse-ß', true],
            'accented capitals' => ['ÉQUIPE ÇA', 'équipe ça', true],
            'ASCII only' => ['ansilume admins', 'Ansilume Admins', true],
            'blanks around the key' => ['  Ansilume Admins ', 'Ansilume Admins', true],
            'another name' => ['Ansilume Admins', 'Ansilume Admin', false],
            'an accent is another letter' => ['Buro', 'Büro', false],
        ];
    }

    /**
     * regression GR-F09: names compare without case, of every letter.
     */
    #[DataProvider('groupNames')]
    public function testRegressionGroupNamesCompareWithoutCaseOfEveryLetter(string $key, string $group, bool $matches): void
    {
        $mapping = LdapRoleMapping::of([$key => 'admin']);

        $this->assertSame($matches ? ['admin'] : [], $mapping->rolesFor([$group], [], ''));
    }

    public function testRegressionTheServiceMapsAKeyWithLowerCaseUmlautsToTheDirectorysGroup(): void
    {
        \Yii::$app->params['ldap'] = ['roleMapping' => '{"groups-äöü-admins":"admin"}'];

        $this->assertSame(['admin'], (new LdapService())->mapGroupsToRoles(['groups-ÄÖÜ-Admins']));
    }

    /**
     * regression GR-F03: a DN key gives its role to the members of that one
     * group, not to those of another group of the same name.
     */
    public function testRegressionADnKeyMatchesOnlyTheGroupOfThatDn(): void
    {
        $mapping = LdapRoleMapping::of([self::ADMINS_DN => 'admin', 'Ansilume Viewers' => 'viewer']);

        $this->assertSame([], $mapping->rolesFor(['Ansilume Admins'], [self::FAKE_ADMINS_DN], ''), 'a group of the same name elsewhere');
        $this->assertSame(['admin'], $mapping->rolesFor(['Ansilume Admins'], [self::ADMINS_DN], ''));
        $this->assertSame(
            ['admin'],
            $mapping->rolesFor([], ['cn=ansilume admins, ou=GROUPS,dc=corp, dc=example,dc=com'], ''),
            'case and blanks around , and = do not matter'
        );
        $this->assertSame(['Ansilume Viewers'], $mapping->nameKeys(), 'the keys that are names');
    }

    /**
     * regression (review of the AD campaign): the canonical form read the
     * escapes of a DN and joined its values without escaping them again, so
     * a group named `Ansilume Admins,OU=Groups` in a parent OU of the mapped
     * group (`CN=Ansilume Admins\,OU\3DGroups,OU=IT,…`, as Active Directory
     * writes it) shared the form of the DN key and its members got the role.
     *
     * @return array<string, array{0: string}>
     */
    public static function forgedDeeperDns(): array
    {
        return [
            'as AD escapes it' => ['CN=Ansilume Admins\\,OU\\3DGroups,DC=corp,DC=example,DC=com'],
            'with an escaped comma only' => ['CN=Ansilume Admins\\,OU=Groups,DC=corp,DC=example,DC=com'],
            'hex-escaped' => ['CN=Ansilume Admins\\2COU\\3DGroups,DC=corp,DC=example,DC=com'],
            'an escaped plus' => ['CN=Ansilume Admins\\+OU\\=Groups,DC=corp,DC=example,DC=com'],
            'an escaped semicolon' => ['CN=Ansilume Admins\\;OU=Groups,DC=corp,DC=example,DC=com'],
        ];
    }

    #[DataProvider('forgedDeeperDns')]
    public function testRegressionAGroupNameWithAnEscapedSeparatorMatchesNoDeeperDnKey(string $forged): void
    {
        $mapping = LdapRoleMapping::of([self::ADMINS_DN => 'admin']);

        $this->assertNotSame(LdapDistinguishedName::canonical(self::ADMINS_DN), LdapDistinguishedName::canonical($forged));
        $this->assertSame([], $mapping->rolesFor(['Ansilume Admins,OU=Groups'], [$forged], ''));
        $this->assertSame(['admin'], $mapping->rolesFor(['Ansilume Admins'], [self::ADMINS_DN], ''));
    }

    public function testRegressionAServiceGivesAForgedGroupInAParentOuNoRoleOfADnKey(): void
    {
        $forged = 'CN=Ansilume Admins\\,OU\\3DGroups,DC=corp,DC=example,DC=com';
        $params = ['enabled' => true, 'host' => 'fake', 'baseDn' => 'DC=corp,DC=example,DC=com', 'attrUsername' => 'uid', 'attrUid' => 'entryUUID', 'roleMapping' => [self::ADMINS_DN => 'admin']];
        \Yii::$app->params['ldap'] = $params;
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $client->addUser('mallory', 'uid=mallory,DC=corp,DC=example,DC=com', 'pw', ['uid' => 'mallory', 'entryUUID' => 'g-m']);
        $client->addGroupMembership('uid=mallory,DC=corp,DC=example,DC=com', 'Ansilume Admins,OU=Groups', $forged);
        $svc = new LdapService();
        $svc->client = $client;

        $this->assertSame([], $svc->authenticate('mallory', 'pw')?->roles);
    }

    public function testAServiceWithADnKeyLeavesTheSameNamedGroupOfAnotherOuWithoutTheRole(): void
    {
        $params = ['enabled' => true, 'host' => 'fake', 'baseDn' => 'DC=corp,DC=example,DC=com', 'attrUsername' => 'uid', 'attrUid' => 'entryUUID', 'roleMapping' => [self::ADMINS_DN => 'admin']];
        \Yii::$app->params['ldap'] = $params;
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $client->addUser('mallory', 'uid=mallory,DC=corp,DC=example,DC=com', 'pw', ['uid' => 'mallory', 'entryUUID' => 'g-m']);
        $client->addGroupMembership('uid=mallory,DC=corp,DC=example,DC=com', 'Ansilume Admins', self::FAKE_ADMINS_DN);
        $client->addUser('anna', 'uid=anna,DC=corp,DC=example,DC=com', 'pw', ['uid' => 'anna', 'entryUUID' => 'g-a']);
        $client->addGroupMembership('uid=anna,DC=corp,DC=example,DC=com', 'Ansilume Admins', self::ADMINS_DN);
        $svc = new LdapService();
        $svc->client = $client;

        $this->assertSame([], $svc->authenticate('mallory', 'pw')?->roles);
        $anna = $svc->authenticate('anna', 'pw');
        $this->assertSame(['admin'], $anna?->roles);
        $this->assertSame([self::ADMINS_DN], $anna->groupDns);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function distinguishedNames(): array
    {
        return [
            'as AD writes it' => [self::ADMINS_DN, 'cn=ansilume admins,ou=groups,dc=corp,dc=example,dc=com'],
            'blanks around , and =' => [' CN = Ansilume Admins , OU=Groups ,DC=corp,DC=example,DC=com ', 'cn=ansilume admins,ou=groups,dc=corp,dc=example,dc=com'],
            'an escaped comma' => ['CN=Betrieb\\, Süd,OU=Groups,DC=corp', 'cn=betrieb\\, süd,ou=groups,dc=corp'],
            'a hex-escaped comma' => ['CN=Betrieb\\2C SÜD,OU=Groups,DC=corp', 'cn=betrieb\\, süd,ou=groups,dc=corp'],
            'a value with = and +, escaped' => ['CN=a\\=b\\+c,DC=corp', 'cn=a\\=b\\+c,dc=corp'],
            'an = of a value not escaped' => ['CN=a=b,DC=corp', 'cn=a\\=b,dc=corp'],
            'a multi-valued RDN in any order' => ['UID=x+CN=a,DC=corp', 'cn=a+uid=x,dc=corp'],
            'escaped blanks at the ends stay' => ['CN=\\ a\\20,DC=corp', 'cn=\\ a\\ ,dc=corp'],
            'an escaped blank inside is a blank' => ['CN=a\\ b,DC=corp', 'cn=a b,dc=corp'],
            'an escaped # at the start' => ['CN=\\#1,DC=corp', 'cn=\\#1,dc=corp'],
            'an escaped backslash' => ['CN=a\\\\,DC=corp', 'cn=a\\\\,dc=corp'],
            'a value that is no UTF-8' => ['CN=\\FF,DC=corp', null],
            'an OID type' => ['2.5.4.3=Admins,DC=corp', '2.5.4.3=admins,dc=corp'],
            'a group name with a comma' => ['Betrieb, Süd', null],
            'one RDN' => ['CN=Admins', null],
            'a plain name' => ['Ansilume Admins', null],
            'an empty value' => ['CN=,DC=corp', null],
            'a type with a blank' => ['Common Name=Admins,DC=corp', null],
        ];
    }

    #[DataProvider('distinguishedNames')]
    public function testCanonicalFormOfADistinguishedName(string $dn, ?string $canonical): void
    {
        $this->assertSame($canonical, LdapDistinguishedName::canonical($dn));
    }
}
