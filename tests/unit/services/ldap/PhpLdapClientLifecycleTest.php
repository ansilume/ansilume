<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\AdAccountState;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapLookupResult;
use app\services\ldap\LdapService;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\TestCase;

/**
 * The production client (PHP's ldap extension, libldap) against a fake
 * directory server ({@see FakeLdapServer}): the lifecycle findings of the
 * AD campaign.
 *
 * - LC-01/02: the user search asked for no userAccountControl and no
 *   accountExpires, so nothing could tell an account Active Directory
 *   disabled or let expire.
 * - LC-04: nothing searched for an entry by the LDAP UID an account stores
 *   (objectGUID as the escaped bytes of its hexadecimal), so a user renamed
 *   in the directory was missing.
 * - LC-12: a connection the domain controller dropped during ldap/sync
 *   (a restart, an idle timeout) failed every further lookup of the run.
 */
final class PhpLdapClientLifecycleTest extends TestCase
{
    private const GUID = '26b796dd94f1b84ca7f6c8e2b3a1d4e5';

    private ?FakeLdapServer $server = null;

    /** @var array<string, mixed> */
    private array $originalLdapParams = [];

    protected function setUp(): void
    {
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : [];
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        \Yii::$app->params['ldap'] = $this->originalLdapParams;
    }

    /**
     * @param array<string, mixed> $script
     * @return array<string, mixed>
     */
    private function directory(array $script): array
    {
        $this->server = FakeLdapServer::start($script);
        return [
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => $this->server->port,
            'timeout' => 3,
            'baseDn' => 'dc=test',
            'userFilter' => '(uid=%s)',
            'groupFilter' => '(member=%s)',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'objectGUID',
        ];
    }

    /**
     * @param array<string, mixed> $script
     */
    private function service(array $script): LdapService
    {
        \Yii::$app->params['ldap'] = $this->directory($script);
        $service = new LdapService();
        $service->client = ['class' => PhpLdapClient::class];
        return $service;
    }

    /**
     * @param array<string, list<string>> $extra
     * @return array{dn: string, attrs: array<string, list<string>>}
     */
    private function entry(string $name, array $extra = []): array
    {
        return ['dn' => "uid={$name},dc=test", 'attrs' => $extra + [
            'uid' => [$name],
            'mail' => ["{$name}@example.com"],
            'objectGUID' => [(string)hex2bin(self::GUID)],
        ]];
    }

    public function testRegressionTheUserSearchAsksForTheAccountState(): void
    {
        $service = $this->service(['searches' => [
            ['requires' => AdAccountState::ATTRIBUTES, 'entries' => [$this->entry('jdoe', ['userAccountControl' => ['514']])]],
        ]]);

        $lookup = $service->lookup('jdoe');

        $this->assertSame(LdapLookupResult::DISABLED, $lookup->outcome, (string)$lookup->error);
        $this->assertSame(AdAccountState::DISABLED, $lookup->error);
    }

    public function testRegressionTheUidSearchNamesTheBytesOfTheGuid(): void
    {
        $config = LdapConfig::fromArray($this->directory(['searches' => [
            ['requires' => [(string)hex2bin(self::GUID), 'objectGUID', 'uid'], 'entries' => [$this->entry('jsmith')]],
        ]]));
        $client = new PhpLdapClient($config);

        $entry = $client->findUserByUid(self::GUID);

        $this->assertNull($client->getLastError());
        $this->assertNotNull($entry);
        $this->assertSame('jsmith', $entry->first('uid'));
        $this->assertSame(self::GUID, $entry->first('objectGUID'), 'stored as the hexadecimal of its bytes');
    }

    public function testRegressionSyncFindsARenamedUserByTheStoredGuid(): void
    {
        $service = $this->service(['searches' => [
            ['requires' => [(string)hex2bin(self::GUID)], 'entries' => [$this->entry('jsmith')]],
            ['requires' => ['jsmith'], 'entries' => [$this->entry('jsmith')]],
            ['entries' => []],
        ]]);

        $lookup = $service->lookupAccount('jdoe', self::GUID, 'uid=jdoe,dc=test');

        $this->assertSame(LdapLookupResult::FOUND, $lookup->outcome, (string)$lookup->error);
        $this->assertSame('jsmith', $lookup->user?->username);
        $this->assertSame(self::GUID, $lookup->user?->uid);
    }

    public function testAUidTheDirectoryDoesNotHaveIsLookedUpByName(): void
    {
        $service = $this->service(['searches' => [
            ['entries' => []],
            ['requires' => ['jdoe'], 'entries' => []],
        ]]);

        $this->assertSame(LdapLookupResult::MISSING, $service->lookupAccount('jdoe', self::GUID, 'uid=jdoe,dc=test')->outcome);
    }

    public function testAFailedUidSearchChangesNothing(): void
    {
        $service = $this->service(['searches' => [['code' => 32, 'message' => 'No such object']]]);

        $lookup = $service->lookupAccount('jdoe', self::GUID, 'uid=jdoe,dc=test');

        $this->assertSame(LdapLookupResult::SEARCH_FAILED, $lookup->outcome);
        $this->assertStringStartsWith(PhpLdapClient::USER_SEARCH_FAILED, (string)$lookup->error);
    }

    public function testRegressionALostConnectionIsOpenedAgainOnce(): void
    {
        $service = $this->service(['searches' => [
            ['drop' => true],
            ['entries' => [$this->entry('jdoe')]],
            ['drop' => true],
            ['entries' => []],
        ]]);

        $lookup = $service->lookup('jdoe');

        $this->assertSame(LdapLookupResult::FOUND, $lookup->outcome, (string)$lookup->error);
        $this->assertSame('jdoe', $lookup->user?->username);
    }

    public function testRegressionAGroupSearchWhoseConnectionWasLostIsRepeated(): void
    {
        $group = ['dn' => 'cn=Ops,dc=test', 'attrs' => ['cn' => ['Ops']]];
        $service = $this->service(['searches' => [
            ['entries' => [$this->entry('jdoe')]],
            ['drop' => true],
            ['entries' => [$group]],
        ]]);

        $lookup = $service->lookup('jdoe');

        $this->assertSame(LdapLookupResult::FOUND, $lookup->outcome, (string)$lookup->error);
        $this->assertSame(['Ops'], $lookup->user?->groups);
    }

    public function testAConnectionLostTwiceFailsTheLookup(): void
    {
        $service = $this->service(['searches' => [['drop' => true], ['drop' => true]]]);

        $lookup = $service->lookup('jdoe');

        $this->assertSame(LdapLookupResult::SEARCH_FAILED, $lookup->outcome);
    }

    public function testAServiceBindThatFailsOnTheNewConnectionFailsTheLookup(): void
    {
        $service = $this->service(['binds' => [0, 49], 'searches' => [['drop' => true]]]);

        $lookup = $service->lookup('jdoe');

        $this->assertSame(LdapLookupResult::SEARCH_FAILED, $lookup->outcome);
        $this->assertStringContainsString('Service account bind failed', (string)$lookup->error);
    }
}
