<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapSyncStatus;
use PHPUnit\Framework\TestCase;

/**
 * What bin/diagnose says of the runs ldap/sync recorded
 * (LdapSyncStatus::assess()): offboarding depends on that run, and up to
 * 2.18.0 nothing showed when it last succeeded (AD campaign, critic).
 */
final class LdapSyncStatusAssessTest extends TestCase
{
    private const NOW = 1797654321;

    public function testNoRunAtAllWarns(): void
    {
        $this->assertSame(['level' => 'warn', 'text' => LdapSyncStatus::NEVER_SUCCEEDED], LdapSyncStatus::assess(null, self::NOW));
    }

    public function testRunsWithoutASuccessWarn(): void
    {
        $this->assertSame(
            ['level' => 'warn', 'text' => LdapSyncStatus::NEVER_SUCCEEDED],
            LdapSyncStatus::assess(['last_run_at' => self::NOW - 60, 'last_exit_code' => 1, 'last_success_at' => null], self::NOW),
        );
    }

    public function testARecentSuccessIsOk(): void
    {
        $success = self::NOW - 3 * 3600 - 59;

        $this->assertSame(
            ['level' => 'ok', 'text' => sprintf(LdapSyncStatus::SUCCEEDED, gmdate('Y-m-d H:i', $success), 3)],
            LdapSyncStatus::assess(['last_run_at' => $success, 'last_exit_code' => 0, 'last_success_at' => $success], self::NOW),
        );
    }

    /**
     * A nightly run may be an hour late: 25 hours are no warning yet, a
     * second more is.
     */
    public function testASuccessOlderThanADayAndAnHourWarns(): void
    {
        $edge = self::NOW - LdapSyncStatus::STALE_AFTER_SECONDS;
        $this->assertSame('ok', LdapSyncStatus::assess(['last_run_at' => $edge, 'last_exit_code' => 0, 'last_success_at' => $edge], self::NOW)['level']);

        $stale = $edge - 1;
        $this->assertSame(
            ['level' => 'warn', 'text' => sprintf(LdapSyncStatus::STALE, 25, gmdate('Y-m-d H:i', $stale))],
            LdapSyncStatus::assess(['last_run_at' => self::NOW - 60, 'last_exit_code' => 1, 'last_success_at' => $stale], self::NOW),
        );
        $this->assertSame(90000, LdapSyncStatus::STALE_AFTER_SECONDS);
    }

    public function testAFailedLastRunWarnsAfterARecentSuccess(): void
    {
        $success = self::NOW - 7200;
        $failed = self::NOW - 60;

        $this->assertSame(
            ['level' => 'warn', 'text' => sprintf(LdapSyncStatus::LAST_RUN_FAILED, gmdate('Y-m-d H:i', $failed), 78, gmdate('Y-m-d H:i', $success))],
            LdapSyncStatus::assess(['last_run_at' => $failed, 'last_exit_code' => 78, 'last_success_at' => $success], self::NOW),
        );
    }

    /**
     * bin/diagnose splits the probe's line at "|": no text holds one.
     */
    public function testNoTextHoldsTheSeparatorOfTheProbe(): void
    {
        foreach ([LdapSyncStatus::NEVER_SUCCEEDED, LdapSyncStatus::STALE, LdapSyncStatus::LAST_RUN_FAILED, LdapSyncStatus::SUCCEEDED] as $text) {
            $this->assertStringNotContainsString('|', $text);
            $this->assertStringNotContainsString("'", $text, 'The probe is a single-quoted shell string.');
        }
    }
}
