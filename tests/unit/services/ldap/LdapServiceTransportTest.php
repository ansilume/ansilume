<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapLookupResult;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSettings;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\TestCase;

/**
 * LdapService with the transport findings of the AD campaign: a setting
 * that cannot be used refuses every sign-in and lookup before the directory
 * is asked, the diagnostics read the search bases and name the settings as
 * they are used, a user bind that got no answer is no wrong password, and a
 * failed service bind at sign-in is logged.
 */
final class LdapServiceTransportTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $originalLdapParams = [];

    protected function setUp(): void
    {
        $this->originalLdapParams = is_array(\Yii::$app->params['ldap'] ?? null) ? \Yii::$app->params['ldap'] : [];
    }

    protected function tearDown(): void
    {
        \Yii::$app->params['ldap'] = $this->originalLdapParams;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function params(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => true,
            'host' => 'dc1.example.com',
            'port' => 636,
            'encryption' => 'ldaps',
            'baseDn' => 'dc=test',
            'bindDn' => 'cn=svc,dc=test',
            'bindPassword' => 'svc-secret',
            'attrUsername' => 'uid',
            'attrUid' => 'entryUUID',
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: LdapService, 1: FakeLdapClient}
     */
    private function service(array $params): array
    {
        \Yii::$app->params['ldap'] = $params;
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $client->addUser('jdoe', 'uid=jdoe,dc=test', 'secret', ['uid' => 'jdoe', 'entryUUID' => 'u-1']);
        $svc = new LdapService();
        $svc->client = $client;
        return [$svc, $client];
    }

    public function testRegressionASettingThatCannotBeUsedRefusesTheSignInBeforeTheDirectory(): void
    {
        [$svc, $client] = $this->service($this->params(['encryption' => 'ssl']));
        $this->assertNull($svc->authenticate('jdoe', 'secret'));
        $this->assertSame(sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl'), $svc->getLastError());
        $this->assertSame(0, $client->userBinds, 'the password was not sent');

        $lookup = $svc->lookup('jdoe');
        $this->assertSame(LdapLookupResult::NOT_USABLE, $lookup->outcome);
        $this->assertSame(sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl'), $lookup->error);
        $this->assertSame(LdapLookupResult::NOT_USABLE, $svc->lookupAccount('jdoe', 'u-1', 'uid=jdoe,dc=test')->outcome);
    }

    public function testTheDiagnosticsNameTheSettingsAsTheyAreUsed(): void
    {
        [$svc] = $this->service($this->params(['host' => 'dc1.example.com dc2.example.com', 'verifyPeer' => 'false', 'timeout' => '7', 'caCert' => '/etc/ssl/ad/ca.pem']));
        $diag = $svc->diagnose();
        $this->assertSame(636, $diag['port']);
        $this->assertSame('ldaps://dc1.example.com:636 ldaps://dc2.example.com:636', $diag['uri']);
        $this->assertFalse($diag['verify_peer']);
        $this->assertSame('/etc/ssl/ad/ca.pem', $diag['ca_cert']);
        $this->assertSame(7, $diag['timeout']);
        $this->assertTrue($diag['service_bind']);
        $this->assertTrue($diag['base_dn_search']);
        $this->assertNull($diag['error']);
        $this->assertSame([LdapSettings::WARNING_NO_VERIFY], $diag['warnings']);
    }

    public function testRegressionTheDiagnosticsFailABaseDnTheServiceAccountCannotRead(): void
    {
        [$svc, $client] = $this->service($this->params());
        $client->setSearchBaseFailure(PhpLdapClient::BASE_DN_READ_FAILED . ': No such object');
        $diag = $svc->diagnose();
        $this->assertTrue($diag['service_bind']);
        $this->assertFalse($diag['base_dn_search']);
        $this->assertSame(PhpLdapClient::BASE_DN_READ_FAILED . ': No such object', $diag['error']);
    }

    public function testTheDiagnosticsOfARefusedSettingTryNoBind(): void
    {
        [$svc] = $this->service($this->params(['timeout' => 'abc']));
        $diag = $svc->diagnose();
        $this->assertFalse($diag['service_bind']);
        $this->assertNull($diag['base_dn_search']);
        $this->assertSame(sprintf(LdapSettings::TIMEOUT_INVALID, 'abc', 1, 120), $diag['error']);

        [$off] = $this->service($this->params(['enabled' => false, 'encryption' => 'tls']));
        $this->assertSame(sprintf(LdapSettings::ENCRYPTION_INVALID, 'tls'), $off->diagnose()['error']);
    }

    /**
     * The client's text of a user bind that failed before the directory
     * judged the password is kept: up to 2.18.0 every failed user bind was
     * recorded as invalid credentials, a lost connection included.
     */
    public function testRegressionAUserBindWithoutVerdictIsNoWrongPassword(): void
    {
        [$svc, $client] = $this->service($this->params());
        $reason = sprintf(PhpLdapClient::USER_BIND_NO_VERDICT, "User bind failed: Can't contact LDAP server");
        $client->refuseBind('jdoe', $reason);
        $this->assertNull($svc->authenticate('jdoe', 'secret'));
        $this->assertSame($reason, $svc->getLastError());

        $client->refuseBind('jdoe', 'User bind failed: Invalid credentials');
        $this->assertNull($svc->authenticate('jdoe', 'secret'));
        $this->assertSame(sprintf(LdapService::USER_BIND_FAILED, LdapService::INVALID_CREDENTIALS), $svc->getLastError(), 'the directory text of a judged password stays out');
    }

    public function testAFailedServiceBindAtSignInIsLogged(): void
    {
        [$svc, $client] = $this->service($this->params());
        $client->failServiceBind();
        $logger = \Yii::getLogger();
        $before = count($logger->messages);
        $this->assertNull($svc->authenticate('jdoe', 'secret'));
        $logged = array_slice($logger->messages, $before);
        $texts = array_map(static fn (array $m): string => is_string($m[0]) ? $m[0] . '|' . $m[2] : '', $logged);
        $this->assertContains(sprintf(LdapService::SIGN_IN_SERVICE_BIND_FAILED, FakeLdapClient::SERVICE_BIND_FAILURE) . '|ldap', $texts);
        foreach ($texts as $text) {
            $this->assertStringNotContainsString('secret', $text, 'no password is logged');
        }
    }
}
