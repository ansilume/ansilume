<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\LdapController;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSettings;
use app\services\ldap\PhpLdapClient;
use app\tests\integration\DbTestCase;
use yii\console\ExitCode;

/**
 * ldap/test-connection and ldap/sync with the transport findings of the AD
 * campaign: test-connection shows the settings as they are used (port,
 * URIs, verification, CA, timeout), reads the search bases and warns of
 * settings that expose passwords; a setting that cannot be used fails
 * test-connection and stops ldap/sync before the first user.
 *
 * Regressions: TR-F07 (test-connection said OK for a base DN that does not
 * exist and for an anonymous bind that may not search), TR-F15 (no warning
 * of plain LDAP or of an unchecked certificate, no port, URI or
 * verification shown), TR-F03 (a typo of LDAP_ENCRYPTION showed
 * `Encryption: ssl`, which reads as encrypted, and connected in clear text).
 */
final class LdapTransportCommandsTest extends DbTestCase
{
    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    private ?LdapService $originalLdapService = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalLdapParams = is_array(\Yii::$app->params['ldap'] ?? null) ? (array)\Yii::$app->params['ldap'] : null;
        $this->originalLdapService = \Yii::$app->has('ldapService') ? \Yii::$app->get('ldapService') : null;
    }

    protected function tearDown(): void
    {
        if ($this->originalLdapParams !== null) {
            \Yii::$app->params['ldap'] = $this->originalLdapParams;
        } else {
            unset(\Yii::$app->params['ldap']);
        }
        if ($this->originalLdapService !== null) {
            \Yii::$app->set('ldapService', $this->originalLdapService);
        }
        parent::tearDown();
    }

    /**
     * @return LdapController&object{captured: string, errors: string}
     */
    private function controller(): LdapController
    {
        return new class ('ldap', \Yii::$app) extends LdapController {
            public string $captured = '';
            public string $errors = '';

            public function stdout($string): int
            {
                $this->captured .= $string;
                return 0;
            }

            public function stderr($string): int
            {
                $this->errors .= $string;
                return 0;
            }
        };
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function configure(array $overrides): FakeLdapClient
    {
        $params = $overrides + [
            'enabled' => true,
            'host' => 'dc1.example.com',
            'port' => 389,
            'encryption' => 'starttls',
            'baseDn' => 'dc=test',
            'bindDn' => 'cn=svc,dc=test',
            'bindPassword' => 'svc-secret',
            'attrUsername' => 'uid',
            'attrUid' => 'entryUUID',
        ];
        \Yii::$app->params['ldap'] = $params;
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $svc = new LdapService();
        $svc->client = $client;
        \Yii::$app->set('ldapService', $svc);
        return $client;
    }

    public function testTestConnectionShowsTheSettingsAsTheyAreUsed(): void
    {
        $this->configure(['host' => 'dc1.example.com, dc2.example.com', 'timeout' => '9', 'caCert' => '/etc/ssl/ad/ca.pem']);
        $ctrl = $this->controller();
        $this->assertSame(ExitCode::OK, $ctrl->actionTestConnection());
        foreach (
            [
                '[ldap] Port:             389',
                '[ldap] URI:              ldap://dc1.example.com:389 ldap://dc2.example.com:389',
                '[ldap] Encryption:       starttls',
                '[ldap] Verify peer:      yes',
                '[ldap] CA file:          /etc/ssl/ad/ca.pem',
                '[ldap] Timeout:          9 s',
                '[ldap] Service bind:     OK',
                '[ldap] Base DN search:   OK',
            ] as $line
        ) {
            $this->assertStringContainsString($line . "\n", $ctrl->captured);
        }
        $this->assertStringNotContainsString('Warning:', $ctrl->captured);
        $this->assertStringNotContainsString('svc-secret', $ctrl->captured . $ctrl->errors);
    }

    public function testRegressionTestConnectionFailsABaseDnTheServiceAccountCannotRead(): void
    {
        $client = $this->configure([]);
        $client->setSearchBaseFailure(PhpLdapClient::BASE_DN_READ_FAILED . ': No such object');
        $ctrl = $this->controller();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $ctrl->actionTestConnection());
        $this->assertStringContainsString("[ldap] Service bind:     OK\n", $ctrl->captured);
        $this->assertStringContainsString("[ldap] Base DN search:   FAILED\n", $ctrl->captured);
        $this->assertStringContainsString(PhpLdapClient::BASE_DN_READ_FAILED . ': No such object', $ctrl->errors);
    }

    public function testRegressionTestConnectionWarnsOfPlainLdapAndOfAnUncheckedCertificate(): void
    {
        $this->configure(['encryption' => 'none', 'bindDn' => '', 'bindPassword' => '']);
        $plain = $this->controller();
        $this->assertSame(ExitCode::OK, $plain->actionTestConnection());
        $this->assertStringContainsString('[ldap] Warning:          ' . LdapSettings::WARNING_PLAINTEXT . "\n", $plain->captured);
        $this->assertStringContainsString('[ldap] Warning:          ' . LdapSettings::WARNING_ANONYMOUS . "\n", $plain->captured);

        $this->configure(['encryption' => 'ldaps', 'port' => 636, 'verifyPeer' => 'false']);
        $unchecked = $this->controller();
        $unchecked->actionTestConnection();
        $this->assertStringContainsString("[ldap] Verify peer:      no\n", $unchecked->captured);
        $this->assertStringContainsString('[ldap] Warning:          ' . LdapSettings::WARNING_NO_VERIFY . "\n", $unchecked->captured);
    }

    public function testRegressionATypoOfLdapEncryptionFailsTestConnectionAndStopsTheSync(): void
    {
        $this->configure(['encryption' => 'ssl']);
        $ctrl = $this->controller();
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $ctrl->actionTestConnection());
        $this->assertStringContainsString("[ldap] Service bind:     FAILED\n", $ctrl->captured);
        $this->assertStringContainsString("[ldap] Base DN search:   (not tried)\n", $ctrl->captured);
        $this->assertStringContainsString(sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl'), $ctrl->errors);

        $sync = $this->controller();
        $this->assertSame(ExitCode::CONFIG, $sync->actionSync());
        $this->assertSame(sprintf(LdapController::SYNC_CONFIG_INVALID, sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl')), $sync->errors);
    }
}
