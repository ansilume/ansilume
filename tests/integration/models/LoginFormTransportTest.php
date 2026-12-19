<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\AuditLog;
use app\models\LoginForm;
use app\services\LoginRateLimiter;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapErrorText;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSettings;
use app\services\ldap\LdapUserProvisioner;
use app\services\ldap\PhpLdapClient;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * Directory sign-ins with the transport findings of the AD campaign: the
 * user always sees the one generic error, and ldap.login.failed records the
 * reason an operator can act on.
 *
 * Regressions: TR-F03, a typo of LDAP_ENCRYPTION sent every password in
 * clear text; TR-F04, a misspelled LDAP_VERIFY_PEER turned verification off;
 * TR-F08, a user bind that got no answer was audited as a wrong password;
 * TR-F01, a domain controller that never answered held the sign-in without
 * end (here with the production client against a socket that never
 * answers).
 */
final class LoginFormTransportTest extends DbTestCase
{
    use RestoresComponents;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        $this->swapComponent('ldapUserProvisioner', new LdapUserProvisioner());
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 0, 'maxFailuresPerIp' => 0]));
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        if ($this->originalLdapParams !== null) {
            \Yii::$app->params['ldap'] = $this->originalLdapParams;
        } else {
            unset(\Yii::$app->params['ldap']);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed>|null $client a client definition; null for a FakeLdapClient with jdoe
     */
    private function directory(array $overrides, ?array $client = null): ?FakeLdapClient
    {
        $params = $overrides + [
            'enabled' => true,
            'host' => 'dc1.example.com',
            'encryption' => 'ldaps',
            'port' => 636,
            'baseDn' => 'dc=test',
            'bindDn' => 'cn=svc,dc=test',
            'bindPassword' => 'svc-secret',
            'attrUsername' => 'uid',
            'attrUid' => 'entryUUID',
        ];
        \Yii::$app->params['ldap'] = $params;
        $service = new LdapService();
        $fake = null;
        if ($client === null) {
            $fake = new FakeLdapClient(LdapConfig::fromArray($params));
            $fake->addUser('tr-jdoe', 'uid=tr-jdoe,dc=test', 'directory-pass-4711', ['uid' => 'tr-jdoe', 'entryUUID' => 'uuid-tr-jdoe']);
            $service->client = $fake;
        } else {
            $service->client = $client;
        }
        $this->swapComponent('ldapService', $service);
        return $fake;
    }

    private function refusedReason(string $username, string $password): string
    {
        $since = (int)AuditLog::find()->max('id');
        $form = new LoginForm();
        $form->username = $username;
        $form->password = $password;
        $this->assertFalse($form->validate());
        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'), 'the one generic error');
        $entry = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_LOGIN_FAILED])->andWhere(['>', 'id', $since])->one();
        $this->assertInstanceOf(AuditLog::class, $entry);
        $metadata = json_decode((string)$entry->metadata, true);
        $this->assertIsArray($metadata);
        return (string)$metadata['reason'];
    }

    public function testRegressionATypoOfLdapEncryptionRefusesTheSignInWithItsReason(): void
    {
        $fake = $this->directory(['encryption' => 'tls']);
        $this->assertSame(sprintf(LdapSettings::ENCRYPTION_INVALID, 'tls'), $this->refusedReason('tr-jdoe', 'directory-pass-4711'));
        $this->assertNotNull($fake);
        $this->assertSame(0, $fake->userBinds, 'no password was sent');
    }

    public function testRegressionAMisspelledVerifyPeerRefusesTheSignInWithItsReason(): void
    {
        $this->directory(['verifyPeer' => 'enabled']);
        $this->assertSame(sprintf(LdapSettings::VERIFY_PEER_INVALID, 'enabled'), $this->refusedReason('tr-jdoe', 'directory-pass-4711'));
    }

    public function testRegressionAUserBindWithoutAnswerIsAuditedAsSuch(): void
    {
        $fake = $this->directory([]);
        $this->assertNotNull($fake);
        $reason = sprintf(PhpLdapClient::USER_BIND_NO_VERDICT, 'User bind failed: Timed out; hint: ' . sprintf(LdapErrorText::HINT_TIMED_OUT, 5));
        $fake->refuseBind('tr-jdoe', $reason);
        $this->assertSame($reason, $this->refusedReason('tr-jdoe', 'directory-pass-4711'));
    }

    public function testRegressionADirectoryThatNeverAnswersRefusesTheSignInWithinTheTimeout(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($listener, false), ':'), 1);
        try {
            $this->directory(['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'starttls', 'timeout' => 1], ['class' => PhpLdapClient::class]);
            $start = microtime(true);
            $reason = $this->refusedReason('tr-nobody', 'any-pass-4711');
            $this->assertLessThan(5.0, microtime(true) - $start, 'bounded by LDAP_TIMEOUT');
            $this->assertSame('STARTTLS failed: Timed out; hint: ' . sprintf(LdapErrorText::HINT_TIMED_OUT, 1), $reason);
        } finally {
            fclose($listener);
        }
    }
}
