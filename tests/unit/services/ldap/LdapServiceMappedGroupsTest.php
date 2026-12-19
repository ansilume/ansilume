<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapMappedGroups;
use app\services\ldap\LdapService;
use PHPUnit\Framework\TestCase;

/**
 * LdapService and the keys of LDAP_ROLE_MAPPING that name no group (critic
 * N2 of the AD campaign): diagnose(), which ldap/test-connection and
 * GET /api/v1/admin/ldap/test print, fails with the keys named, and a
 * sign-in's result says whether a mapped group gave its roles.
 */
final class LdapServiceMappedGroupsTest extends TestCase
{
    private const ADMINS = 'cn=Admins,ou=groups,dc=test';
    private const USER_DN = 'uid=jdoe,dc=test';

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
     * @param array<string, mixed> $extra
     * @return array{0: LdapService, 1: FakeLdapClient}
     */
    private function service(array $extra = []): array
    {
        $params = $extra + [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrUid' => 'entryUUID',
            'roleMapping' => [self::ADMINS => 'admin', 'Ops' => 'operator'],
        ];
        \Yii::$app->params['ldap'] = $params;
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $client->addUser('jdoe', self::USER_DN, 'pw', ['uid' => 'jdoe', 'entryUUID' => 'guid-jdoe']);
        $service = new LdapService();
        $service->client = $client;
        return [$service, $client];
    }

    public function testADiagnosisWhoseKeysAllNameAGroupPasses(): void
    {
        [$service, $client] = $this->service();
        $client->addGroupMembership(self::USER_DN, 'Admins', self::ADMINS);
        $client->addGroupMembership(self::USER_DN, 'Ops');

        $diag = $service->diagnose();

        $this->assertNull($diag['error']);
        $this->assertSame([], $diag['role_mapping']['missing_keys']);
    }

    /**
     * regression N2: the mapped admin group was moved to another OU; the
     * diagnosis said OK, and the next ldap/sync revoked admin from every
     * LDAP admin. Now it fails and names the key.
     */
    public function testRegressionADiagnosisFailsForAMappedGroupMovedToAnotherOu(): void
    {
        [$service, $client] = $this->service();
        $client->addGroupMembership(self::USER_DN, 'Admins', 'cn=Admins,ou=moved,ou=groups,dc=test');
        $client->addGroupMembership(self::USER_DN, 'Ops');

        $diag = $service->diagnose();

        $missing = [['key' => self::ADMINS, 'role' => 'admin', 'reason' => LdapMappedGroups::NO_SUCH_DN]];
        $this->assertTrue($diag['service_bind']);
        $this->assertTrue($diag['base_dn_search']);
        $this->assertSame($missing, $diag['role_mapping']['missing_keys']);
        $this->assertSame(LdapMappedGroups::errorOf($missing), $diag['error']);
    }

    public function testKeysAreNotCheckedWhenTheServiceBindFails(): void
    {
        [$service, $client] = $this->service();
        $client->failServiceBind();

        $diag = $service->diagnose();

        $this->assertNull($diag['role_mapping']['missing_keys']);
        $this->assertSame(FakeLdapClient::SERVICE_BIND_FAILURE, $diag['error']);
    }

    public function testKeysAreNotCheckedWhenASearchBaseCannotBeRead(): void
    {
        [$service, $client] = $this->service();
        $client->setSearchBaseFailure('Reading LDAP_BASE_DN failed: No such object');

        $diag = $service->diagnose();

        $this->assertNull($diag['role_mapping']['missing_keys']);
        $this->assertSame('Reading LDAP_BASE_DN failed: No such object', $diag['error']);
    }

    public function testKeysAreNotCheckedWhileLdapCannotBeUsed(): void
    {
        [$service] = $this->service(['host' => '']);

        $this->assertNull($service->diagnose()['role_mapping']['missing_keys']);
    }

    public function testALookupOfAKeyThatFailsFailsTheDiagnosis(): void
    {
        [$service, $client] = $this->service();
        $client->setGroupKeyFailure('Looking up the group failed: Busy');

        $diag = $service->diagnose();

        $this->assertSame('Looking up the group failed: Busy', $diag['error']);
        $this->assertSame([], $diag['role_mapping']['missing_keys']);
    }

    /**
     * A setting that refuses every sign-in is the first problem; the keys
     * are reported all the same.
     */
    public function testAnInvalidFilterIsTheErrorAndTheMissingKeysAreListed(): void
    {
        [$service] = $this->service(['groupFilter' => '(member=x)']);

        $diag = $service->diagnose();

        $this->assertStringContainsString('LDAP_GROUP_FILTER is invalid', (string)$diag['error']);
        $this->assertCount(2, (array)$diag['role_mapping']['missing_keys']);
    }

    public function testASignInSaysWhetherAMappedGroupGaveItsRoles(): void
    {
        [$service, $client] = $this->service(['defaultRole' => 'viewer']);
        $client->addGroupMembership(self::USER_DN, 'Ops');
        $mapped = $service->authenticate('jdoe', 'pw');
        $this->assertNotNull($mapped);
        $this->assertTrue($mapped->inMappedGroup);
        $this->assertSame(['operator'], $mapped->roles);

        [$service, $client] = $this->service(['defaultRole' => 'viewer']);
        $client->addGroupMembership(self::USER_DN, 'Admins', 'cn=Admins,ou=moved,ou=groups,dc=test');
        $unmapped = $service->authenticate('jdoe', 'pw');
        $this->assertNotNull($unmapped);
        $this->assertFalse($unmapped->inMappedGroup, 'LDAP_DEFAULT_ROLE gave its role, no mapped group');
        $this->assertSame(['viewer'], $unmapped->roles);
    }
}
