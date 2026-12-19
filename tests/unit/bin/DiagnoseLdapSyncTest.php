<?php

declare(strict_types=1);

namespace app\tests\unit\bin;

use app\services\ldap\LdapSyncStatus;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real report_ldap_sync() and summarize_ldap_sync() of bin/diagnose
 * in bash, with set -euo pipefail like the script, on the line its LDAP
 * sync probe (LDAP_SYNC_PROBE_PHP) prints: "ldap_sync|off|" while LDAP is
 * disabled, else "ldap_sync|<ok or warn>|<text of LdapSyncStatus::assess()>".
 *
 * Regression (AD campaign, critic: offboarding): diagnose said nothing of
 * when ldap/sync last succeeded, on which offboarding depends.
 */
final class DiagnoseLdapSyncTest extends TestCase
{
    public function testARecentSuccessIsOk(): void
    {
        $text = sprintf(LdapSyncStatus::SUCCEEDED, '2026-12-19 03:00', 1);

        $this->assertSame(['  ✓ ' . $text], $this->report("ldap_sync|ok|{$text}\n", 'report_ldap_sync'));
        $this->assertSame([], $this->report("ldap_sync|ok|{$text}\n", "report_ldap_sync > /dev/null\nsummarize_ldap_sync"));
    }

    /**
     * A warning in the section and again in the summary.
     */
    public function testAStaleOrFailingSyncWarnsTwice(): void
    {
        $text = sprintf(LdapSyncStatus::STALE, 49, '2026-12-17 03:00');

        $this->assertSame(['  ⚠ ' . $text], $this->report("ldap_sync|warn|{$text}\n", 'report_ldap_sync'));
        $this->assertSame(['  ⚠ ldap-sync: ' . $text . ' (see LDAP Sync)'], $this->report("ldap_sync|warn|{$text}\n", "report_ldap_sync > /dev/null\nsummarize_ldap_sync"));
        $this->assertSame(['  ⚠ ' . LdapSyncStatus::NEVER_SUCCEEDED], $this->report('ldap_sync|warn|' . LdapSyncStatus::NEVER_SUCCEEDED . "\n", 'report_ldap_sync'));
    }

    public function testDisabledLdapIsNoFinding(): void
    {
        $this->assertSame(['  LDAP is disabled: no ldap/sync to check'], $this->report("ldap_sync|off|\n", 'report_ldap_sync'));
        $this->assertSame([], $this->report("ldap_sync|off|\n", "report_ldap_sync > /dev/null\nsummarize_ldap_sync"));
    }

    /**
     * A probe that printed nothing (no table before the migrations ran, no
     * PHP) could not check, which the section says; the summary is no
     * place for it.
     */
    public function testAProbeWithoutItsLineCouldNotCheck(): void
    {
        $this->assertSame(['  ⚠ Could not check when ldap/sync last succeeded'], $this->report('', 'report_ldap_sync'));
        $this->assertSame([], $this->report('', 'summarize_ldap_sync'));
    }

    /**
     * The script feeds the probe's output to report_ldap_sync() after the
     * boot prelude, as www-data, and its summary calls summarize_ldap_sync().
     */
    public function testTheScriptsOwnCallsReportTheLine(): void
    {
        $diagnose = $this->diagnose();
        $this->assertStringContainsString("ldap_sync_output=\$(docker exec -u www-data \"\$app_container\" php -r \"\n        \${PHP_BOOT}\n        \${LDAP_SYNC_PROBE_PHP}\n    \" 2>/dev/null || true)\n    report_ldap_sync <<< \"\$ldap_sync_output\"", $diagnose);
        $this->assertSame(1, preg_match('/^    summarize_ldap_sync$/m', $diagnose));
        $this->assertStringContainsString('section "LDAP Sync"', $diagnose);
    }

    /**
     * @return list<string>
     */
    private function report(string $stdin, string $call): array
    {
        $script = "set -euo pipefail\nRED='' GREEN='' YELLOW='' CYAN='' BOLD='' NC=''\n";
        foreach (['ok', 'warn', 'fail', 'info'] as $helper) {
            $script .= $this->extract('/^' . $helper . '\(\)\s*\{[^\n]*\}$/m', $helper . '()') . "\n";
        }
        foreach (['report_ldap_sync', 'summarize_ldap_sync'] as $function) {
            $script .= $this->extract('/^' . $function . '\(\) \{.*?\n\}/ms', $function . '()') . "\n";
        }
        $process = proc_open(['bash', '-c', $script . $call . "\n"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), 'The functions must not end a set -e script: ' . $err);
        $this->assertSame('', $err);

        return $out === '' ? [] : explode("\n", rtrim($out, "\n"));
    }

    private function extract(string $pattern, string $what): string
    {
        $this->assertSame(1, preg_match($pattern, $this->diagnose(), $match), "could not extract {$what} from bin/diagnose");

        return $match[0];
    }

    private function diagnose(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 3) . '/bin/diagnose');
    }
}
