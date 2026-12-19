<?php

declare(strict_types=1);

namespace app\tests\integration\bin;

use app\services\ldap\LdapSyncStatus;
use app\tests\integration\DbTestCase;

/**
 * Runs the LDAP sync probe of bin/diagnose (LDAP_SYNC_PROBE_PHP), the PHP
 * that diagnose runs in the app container after its boot prelude, on the
 * test database: one line, "ldap_sync|off|" while LDAP is disabled, else
 * what LdapSyncStatus::assess() makes of the recorded runs.
 * tests/unit/bin/DiagnoseLdapSyncTest runs what diagnose makes of it.
 *
 * Regression (AD campaign, critic: offboarding): diagnose said nothing of
 * when ldap/sync last succeeded.
 */
final class DiagnoseLdapSyncProbeTest extends DbTestCase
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

    public function testDisabledLdapIsOff(): void
    {
        $this->enableLdap(false);
        (new LdapSyncStatus(\Yii::$app->db))->record(1, time());

        $this->assertSame(['ldap_sync|off|'], $this->probe());
    }

    public function testEnabledLdapWithoutARunWarns(): void
    {
        $this->enableLdap(true);

        $this->assertSame(['ldap_sync|warn|' . LdapSyncStatus::NEVER_SUCCEEDED], $this->probe());
    }

    public function testEnabledLdapReportsTheRecordedRuns(): void
    {
        $this->enableLdap(true);
        $success = time() - 2 * 3600 - 30;
        (new LdapSyncStatus(\Yii::$app->db))->record(0, $success);

        $this->assertSame(['ldap_sync|ok|' . sprintf(LdapSyncStatus::SUCCEEDED, gmdate('Y-m-d H:i', $success), 2)], $this->probe());

        $old = time() - LdapSyncStatus::STALE_AFTER_SECONDS - 3600;
        (new LdapSyncStatus(\Yii::$app->db))->record(0, $old);
        $this->assertStringStartsWith('ldap_sync|warn|' . strstr(LdapSyncStatus::STALE, '%d', true), $this->probe()[0]);
    }

    private function enableLdap(bool $enabled): void
    {
        $ldap = is_array(\Yii::$app->params['ldap'] ?? null) ? \Yii::$app->params['ldap'] : [];
        $ldap['enabled'] = $enabled;
        \Yii::$app->params['ldap'] = $ldap;
    }

    /**
     * The lines the probe prints, as diagnose's prelude would leave it: the
     * console application in $app.
     *
     * @return list<string>
     */
    private function probe(): array
    {
        $diagnose = (string)file_get_contents(dirname(__DIR__, 3) . '/bin/diagnose');
        if (preg_match("/^LDAP_SYNC_PROBE_PHP='(.*?)'$/ms", $diagnose, $match) !== 1) {
            self::fail('bin/diagnose has no LDAP_SYNC_PROBE_PHP.');
        }
        $this->assertStringNotContainsString("'", $match[1], 'The probe holds no single quote, which would end the shell string.');
        $file = (string)tempnam(sys_get_temp_dir(), 'ansilume-diagnose-probe');
        file_put_contents($file, "<?php\n" . $match[1]);
        $app = \Yii::$app;
        ob_start();
        try {
            (static function (string $file, \yii\base\Application $app): void {
                require $file;
            })($file, $app);
        } finally {
            $output = (string)ob_get_clean();
            unlink($file);
        }

        return explode("\n", rtrim($output, "\n"));
    }
}
