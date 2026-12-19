<?php

declare(strict_types=1);

namespace app\tests\integration\commands;

use app\commands\LdapController;
use app\models\User;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSyncStatus;
use app\tests\integration\DbTestCase;
use yii\console\ExitCode;

/**
 * ldap/sync records each run with LDAP enabled that is no dry run in
 * ldap_sync_status (LdapSyncStatus), which bin/diagnose and /metrics read.
 *
 * Regression (AD campaign, critic: offboarding): offboarding depends on a
 * cron line the operator adds, and up to 2.18.0 nothing showed when
 * ldap/sync last succeeded: a cron line that stopped, or a sync that failed
 * every night, left the accounts the directory disabled active with their
 * sessions and API tokens, unnoticed.
 */
final class LdapSyncStatusTest extends DbTestCase
{
    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    private ?object $originalLdapService = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalLdapParams = is_array(\Yii::$app->params['ldap'] ?? null) ? (array)\Yii::$app->params['ldap'] : null;
        $this->originalLdapService = \Yii::$app->has('ldapService') ? \Yii::$app->get('ldapService') : null;
        // Only the accounts of this test: those other tests left are local
        // here, inside the test's transaction.
        User::updateAll(['auth_source' => User::AUTH_SOURCE_LOCAL], ['auth_source' => User::AUTH_SOURCE_LDAP]);
        \Yii::$app->db->createCommand()->delete(LdapSyncStatus::TABLE)->execute();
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

    public function testRegressionASuccessfulRunIsRecorded(): void
    {
        $this->directoryWithOneUser();
        $before = time();

        $this->assertSame(ExitCode::OK, $this->controller()->actionSync());

        $status = $this->recorded();
        $this->assertNotNull($status);
        $this->assertSame(0, $status['last_exit_code']);
        $this->assertGreaterThanOrEqual($before, $status['last_run_at']);
        $this->assertLessThanOrEqual(time(), $status['last_run_at']);
        $this->assertSame($status['last_run_at'], $status['last_success_at']);
    }

    /**
     * A failed run records its time and exit code and keeps the last
     * success, which is what an alert watches.
     */
    public function testAFailedRunKeepsTheLastSuccess(): void
    {
        (new LdapSyncStatus(\Yii::$app->db))->record(0, 1700000000);
        $this->directoryWithOneUser()->failServiceBind();

        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $this->controller()->actionSync());

        $status = $this->recorded();
        $this->assertNotNull($status);
        $this->assertSame(1, $status['last_exit_code']);
        $this->assertGreaterThan(1700000000, $status['last_run_at']);
        $this->assertSame(1700000000, $status['last_success_at']);
    }

    public function testAnIncompleteConfigurationIsRecordedWithItsExitCode(): void
    {
        $this->configure(['enabled' => true, 'host' => '', 'baseDn' => '']);

        $this->assertSame(ExitCode::CONFIG, $this->controller()->actionSync());

        $status = $this->recorded();
        $this->assertNotNull($status);
        $this->assertSame(ExitCode::CONFIG, $status['last_exit_code']);
        $this->assertNull($status['last_success_at']);
    }

    /**
     * A dry run changes nothing, and with LDAP disabled there is no sync
     * whose age would matter: its exit code 78 for the active LDAP account
     * alerts through cron.
     */
    public function testADryRunAndADisabledLdapRecordNothing(): void
    {
        $this->directoryWithOneUser();
        $dry = $this->controller();
        $dry->dryRun = true;
        $this->assertSame(ExitCode::OK, $dry->actionSync());
        $this->assertNull($this->recorded());

        $this->configure(['enabled' => false]);
        $this->assertSame(ExitCode::CONFIG, $this->controller()->actionSync());
        $this->assertNull($this->recorded());
    }

    /**
     * A run that cannot be recorded (no table: the migrations did not run)
     * says so and keeps its own exit code.
     */
    public function testARunThatCannotBeRecordedSaysSoAndKeepsItsExitCode(): void
    {
        $this->configure(['enabled' => true, 'host' => '', 'baseDn' => '']);
        $controller = $this->controller();
        $db = \Yii::$app->db;
        $prefix = $db->tablePrefix;
        $db->tablePrefix = 'no_such_';
        try {
            $code = $controller->actionSync();
        } finally {
            $db->tablePrefix = $prefix;
        }

        $this->assertSame(ExitCode::CONFIG, $code);
        $this->assertStringContainsString(strstr(LdapSyncStatus::RECORD_FAILED, '(', true), $controller->errors);
        $this->assertStringContainsString('bin/diagnose and /metrics do not see it.', $controller->errors);
        $this->assertStringNotContainsString('INSERT', $controller->errors, 'A database error by its class and codes only.');
        $this->assertNull($this->recorded());
    }

    /**
     * @return array{last_run_at: int, last_exit_code: int, last_success_at: int|null}|null
     */
    private function recorded(): ?array
    {
        return (new LdapSyncStatus(\Yii::$app->db))->read();
    }

    private function directoryWithOneUser(): FakeLdapClient
    {
        $client = $this->configure([
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
        ]);
        $user = new User();
        $user->username = 'sync-status-' . uniqid('', true);
        $user->email = $user->username . '@ldap.local';
        $user->markAsLdapManaged();
        $user->ldap_uid = 'guid-' . $user->username;
        $user->ldap_dn = 'uid=' . $user->username . ',dc=test';
        $user->generateAuthKey();
        $user->status = User::STATUS_ACTIVE;
        $user->created_at = time();
        $user->updated_at = time();
        $this->assertTrue($user->save(false));
        $client->addUser((string)$user->username, (string)$user->ldap_dn, 'pw', [
            'uid' => (string)$user->username,
            'mail' => (string)$user->email,
            'entryUUID' => (string)$user->ldap_uid,
        ]);

        return $client;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function configure(array $params): FakeLdapClient
    {
        \Yii::$app->params['ldap'] = $params;
        $service = new LdapService();
        $client = new FakeLdapClient(LdapConfig::fromArray($params));
        $service->client = $client;
        \Yii::$app->set('ldapService', $service);

        return $client;
    }

    /**
     * @return LdapController&object{errors: string}
     */
    private function controller(): LdapController
    {
        return new class ('ldap', \Yii::$app) extends LdapController {
            public string $errors = '';

            public function stdout($string): int
            {
                return 0;
            }

            public function stderr($string): int
            {
                $this->errors .= $string;
                return 0;
            }
        };
    }
}
