<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\controllers\MetricsController;
use app\services\ldap\LdapSyncStatus;
use app\tests\integration\DbTestCase;

/**
 * /metrics reads the runs of ldap/sync from ldap_sync_status while LDAP is
 * enabled (ansilume_ldap_sync_last_success_timestamp), and nothing while it
 * is disabled. Regression (AD campaign, critic: offboarding): nothing
 * showed when ldap/sync last succeeded.
 */
final class MetricsLdapSyncTest extends DbTestCase
{
    /** @var array<string, mixed> */
    private array $params = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->params = \Yii::$app->params;
        \Yii::$app->db->createCommand()->delete(LdapSyncStatus::TABLE)->execute();
    }

    protected function tearDown(): void
    {
        \Yii::$app->params = $this->params;
        parent::tearDown();
    }

    public function testTheRecordedRunsAreCollectedWhileLdapIsEnabled(): void
    {
        $this->enableLdap(true);
        $status = new LdapSyncStatus(\Yii::$app->db);
        $this->assertSame(['enabled' => true, 'last_success_at' => null, 'last_run_at' => null, 'last_exit_code' => null], $this->collect());

        $status->record(0, 1797600000);
        $status->record(1, 1797650000);

        $this->assertSame(['enabled' => true, 'last_success_at' => 1797600000, 'last_run_at' => 1797650000, 'last_exit_code' => 1], $this->collect());
        $this->assertStringContainsString("\nansilume_ldap_sync_last_success_timestamp 1797600000\n", MetricsController::renderPrometheus((new MetricsController('metrics', \Yii::$app))->collect()));
    }

    public function testNothingIsReadWhileLdapIsDisabled(): void
    {
        (new LdapSyncStatus(\Yii::$app->db))->record(0, 1797600000);
        $this->enableLdap(false);

        $this->assertSame(['enabled' => false, 'last_success_at' => null, 'last_run_at' => null, 'last_exit_code' => null], $this->collect());
    }

    private function enableLdap(bool $enabled): void
    {
        $ldap = is_array(\Yii::$app->params['ldap'] ?? null) ? \Yii::$app->params['ldap'] : [];
        $ldap['enabled'] = $enabled;
        \Yii::$app->params['ldap'] = $ldap;
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        $ldapSync = (new MetricsController('metrics', \Yii::$app))->collect()['ldap_sync'];
        $this->assertIsArray($ldapSync);

        return $ldapSync;
    }
}
