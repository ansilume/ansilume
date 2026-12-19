<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\AdAccountState;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapLookupResult;
use app\services\ldap\LdapService;
use PHPUnit\Framework\TestCase;

/**
 * LdapService reads whether Active Directory disabled an account or let it
 * expire, and ldap/sync finds an account by its LDAP UID.
 *
 * Regression (LC-01, LC-02): a lookup answered FOUND for an account Active
 * Directory disabled (userAccountControl 514) or let expire, so ldap/sync
 * kept it active with its sessions, API tokens and roles; a directory that
 * accepted the bind of such an account signed it in.
 *
 * Regression (LC-04): ldap/sync looked an account up by its Ansilume
 * username only; a user renamed in the directory was missing.
 */
final class LdapServiceAccountStateTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $originalLdapParams = [];

    /** @var array<string, mixed> */
    private const PARAMS = [
        'enabled' => true,
        'host' => 'fake',
        'baseDn' => 'dc=test',
        'attrUsername' => 'uid',
        'attrEmail' => 'mail',
        'attrUid' => 'entryUUID',
    ];

    protected function setUp(): void
    {
        $this->originalLdapParams = is_array(\Yii::$app->params['ldap'] ?? null) ? \Yii::$app->params['ldap'] : [];
        \Yii::$app->params['ldap'] = self::PARAMS;
    }

    protected function tearDown(): void
    {
        \Yii::$app->params['ldap'] = $this->originalLdapParams;
    }

    /**
     * @param array<string, string> $attributes
     */
    private function service(array $attributes): LdapService
    {
        $client = new FakeLdapClient(LdapConfig::fromArray(self::PARAMS));
        $client->addUser('jdoe', 'uid=jdoe,dc=test', 'pw', ['uid' => 'jdoe', 'mail' => 'jdoe@example.com', 'entryUUID' => 'uuid-jdoe'] + $attributes);
        $svc = new LdapService();
        $svc->client = $client;
        return $svc;
    }

    private function expiredYesterday(): string
    {
        return (string)((time() - 86400 + AdAccountState::FILETIME_UNIX_OFFSET) * AdAccountState::FILETIME_PER_SECOND);
    }

    public function testALookupOfAnAccountTheDirectoryDisabledAnswersDisabled(): void
    {
        $svc = $this->service(['userAccountControl' => '514']);
        $lookup = $svc->lookup('jdoe');

        $this->assertSame(LdapLookupResult::DISABLED, $lookup->outcome);
        $this->assertNull($lookup->user);
        $this->assertSame(AdAccountState::DISABLED, $lookup->error);
        $this->assertSame(AdAccountState::DISABLED, $svc->getLastError(), 'ldap/test-user says why');
    }

    public function testALookupOfAnExpiredAccountAnswersDisabled(): void
    {
        $lookup = $this->service(['userAccountControl' => '512', 'accountExpires' => $this->expiredYesterday()])->lookup('jdoe');

        $this->assertSame(LdapLookupResult::DISABLED, $lookup->outcome);
        $this->assertSame(AdAccountState::EXPIRED, $lookup->error);
    }

    public function testALookupOfAnEnabledAccountFindsIt(): void
    {
        $lookup = $this->service(['userAccountControl' => '512', 'accountExpires' => AdAccountState::NEVER_EXPIRES])->lookup('jdoe');

        $this->assertSame(LdapLookupResult::FOUND, $lookup->outcome);
        $this->assertSame('jdoe', $lookup->user?->username);
    }

    public function testTheSignInOfADisabledOrExpiredAccountIsRefusedEvenWhenTheBindSucceeds(): void
    {
        foreach ([['userAccountControl' => '514'], ['accountExpires' => $this->expiredYesterday()]] as $attributes) {
            $svc = $this->service($attributes);
            $this->assertNull($svc->authenticate('jdoe', 'pw'));
            $this->assertSame(
                isset($attributes['userAccountControl']) ? AdAccountState::DISABLED : AdAccountState::EXPIRED,
                $svc->getLastError()
            );
        }
        $this->assertNotNull($this->service(['userAccountControl' => '512'])->authenticate('jdoe', 'pw'));
    }

    public function testLookupAccountFindsARenamedUserByTheStoredUid(): void
    {
        $svc = $this->service([]);
        $client = $svc->client;
        $this->assertInstanceOf(FakeLdapClient::class, $client);
        // Renamed in the directory: the entry, its DN and UID stay.
        $client->removeUser('jdoe');
        $client->addUser('jsmith', 'uid=jdoe,dc=test', 'pw', ['uid' => 'jsmith', 'mail' => 'jdoe@example.com', 'entryUUID' => 'uuid-jdoe']);

        $this->assertSame(LdapLookupResult::MISSING, $svc->lookup('jdoe')->outcome, 'by the old name: missing');
        $lookup = $svc->lookupAccount('jdoe', 'uuid-jdoe', 'uid=jdoe,dc=test');
        $this->assertSame(LdapLookupResult::FOUND, $lookup->outcome);
        $this->assertSame('jsmith', $lookup->user?->username);
        $this->assertSame('uuid-jdoe', $lookup->user?->uid);
    }

    public function testLookupAccountWithAnUnknownUidLooksTheUsernameUp(): void
    {
        $svc = $this->service([]);
        $this->assertSame(LdapLookupResult::FOUND, $svc->lookupAccount('jdoe', 'uuid-gone', 'uid=jdoe,dc=test')->outcome);
        $this->assertSame(LdapLookupResult::MISSING, $svc->lookupAccount('nobody', 'uuid-gone', 'uid=nobody,dc=test')->outcome);
        // An account whose UID is its DN (no UID attribute) is looked up by name.
        $this->assertSame(LdapLookupResult::FOUND, $svc->lookupAccount('jdoe', 'uid=jdoe,dc=test', 'uid=jdoe,dc=test')->outcome);
        $this->assertSame(LdapLookupResult::FOUND, $svc->lookupAccount('jdoe', '', '')->outcome);
    }

    public function testAFailedUidSearchIsAFailedLookup(): void
    {
        $svc = $this->service([]);
        $client = $svc->client;
        $this->assertInstanceOf(FakeLdapClient::class, $client);
        $client->failSearch();
        $lookup = $svc->lookupAccount('jdoe', 'uuid-jdoe', 'uid=jdoe,dc=test');
        $this->assertSame(LdapLookupResult::SEARCH_FAILED, $lookup->outcome);

        $client->failSearch(false);
        $client->failServiceBind();
        $this->assertSame(LdapLookupResult::BIND_FAILED, $svc->lookupAccount('jdoe', 'uuid-jdoe', 'uid=jdoe,dc=test')->outcome);
    }
}
