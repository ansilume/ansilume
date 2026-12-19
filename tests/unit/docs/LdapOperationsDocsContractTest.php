<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\services\ldap\LdapSyncStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * What docs/ldap.md, deployment.md, monitoring.md, troubleshooting.md and
 * the update notes say of running LDAP: the CA and where its mount goes,
 * the deploy role's variables, the service account, the limits, and the
 * ldap/sync that offboarding depends on.
 *
 * Regressions of the AD campaign (critic and deploy review):
 * - the TLS steps took "the root of the chain that openssl s_client
 *   -showcerts prints", which a domain controller never sends;
 * - the override they showed is not read where -f or COMPOSE_FILE names
 *   the compose files (a quickstart source installation);
 * - the crontab entry wrote ldap/sync's output to a log, so a failing
 *   sync alerted no one, and nothing showed when it last succeeded.
 */
final class LdapOperationsDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    private const LDAP = 'docs/ldap.md';

    private const TLS = '### TLS and the CA of your directory';

    public function testRegressionTheTlsStepsTakeTheWholeChainAndCheckIt(): void
    {
        $tls = $this->flat(self::LDAP, self::TLS);
        foreach (
            [
                '| openssl x509 -noout -subject -issuer -ext authorityInfoAccess',
                '`CA Issuers - URI:http://…/<CA>.crt`',
                'openssl x509 -inform DER -in issuing.crt -out issuing-ca.pem',
                'cat issuing-ca.pem root-ca.pem > ldap-ca.pem',
                '-verify_hostname dc01.corp.example.com -verify_return_error',
                '-CAfile ldap-ca.pem',
                '`Verify return code: 0 (ok)` is right.',
                '`20 (unable to get local issuer certificate)`',
                '`62 (hostname mismatch)`',
                '`-starttls ldap`',
                'certutil -encode ca.cer ldap-ca.pem',
                'the root is not in what `openssl s_client -showcerts` prints',
            ] as $needle
        ) {
            $this->assertMentions($needle, $tls, self::TLS);
        }
        $this->assertStringNotContainsString('take the root of the chain', $tls);
    }

    /**
     * Regression (AD re-test, docs/ldap.md followed on a quickstart
     * installation): the note "Applying a change of .env" gave a source
     * installation `docker compose -f docker-compose.prebuilt.yml up -d`,
     * which leaves out the override that mounts the CA, so the recreated
     * containers lost the file LDAP_CA_CERT names and every LDAP
     * connection failed; and the Configuration section sent readers to the
     * `.env` examples, which an installation in download mode does not
     * have. Every such command of the page names the override, and the
     * examples are linked.
     */
    public function testRegressionEveryPrebuiltCommandKeepsTheCaOverride(): void
    {
        $page = (string)file_get_contents(dirname(__DIR__, 3) . '/' . self::LDAP);
        $this->assertGreaterThan(0, preg_match_all('/`docker compose -f docker-compose\.prebuilt\.yml[^`]* up -d[^`]*`/', $page, $commands));
        foreach ($commands[0] as $command) {
            $this->assertStringContainsString('-f docker-compose.override.yml', $command, 'docs/ldap.md: ' . $command . ' leaves out the override with the CA mount.');
        }
        $configuration = $this->flat(self::LDAP, '## Configuration');
        $this->assertMentions('[`.env.example`](../.env.example)', $configuration, '## Configuration');
        $this->assertMentions('[`.env.prod.example`](../.env.prod.example)', $configuration, '## Configuration');
        $this->assertMentions('an installation in the quickstart\'s download mode has neither', $configuration, '## Configuration');
    }

    /**
     * Each kind of installation has its row, and the deploy role's mount
     * is where its .env template points LDAP_CA_CERT.
     */
    public function testRegressionTheMountIsGivenForEachKindOfInstallation(): void
    {
        $tls = $this->flat(self::LDAP, self::TLS);
        foreach (
            [
                'Compose reads a `docker-compose.override.yml` next to the compose file only when no `-f` and no `COMPOSE_FILE` name the files',
                '| Quickstart, download mode',
                '| Quickstart, source mode',
                '`docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml up -d`; `bin/quickstart --update` names the override itself',
                '`COMPOSE_FILE=docker-compose.prebuilt.yml:docker-compose.override.yml`',
                '| Development checkout',
                '`LDAP_CA_CERT=/var/www/ldap-ca.pem`',
                '| The deploy role | none: set `ansilume_ldap_ca_cert_file`',
                'config | grep ldap-ca.pem',
            ] as $needle
        ) {
            $this->assertMentions($needle, $tls, self::TLS);
        }
        $env = $this->read('deploy/roles/ansilume/templates/env');
        $this->assertSame(1, preg_match("#^LDAP_CA_CERT=\{\{ quoted\('([^']+)' if ansilume_ldap_ca_cert_file#m", $env, $target));
        $this->assertMentions('at `' . $target[1] . '`', $tls, self::TLS);
        $this->assertMentions('`' . $target[1] . '`', $this->flat('docs/deployment.md', '### LDAP and sign-in settings'), 'deployment.md');
    }

    /**
     * Every LDAP and sign-in variable of the role is named in ldap.md and in
     * deployment.md's table, with its default as defaults/main.yaml has it.
     */
    public function testEveryVariableOfTheRoleIsDocumented(): void
    {
        $defaults = Yaml::parseFile($this->root() . '/deploy/roles/ansilume/defaults/main.yaml');
        $this->assertIsArray($defaults);
        $names = array_values(array_filter(
            array_keys($defaults),
            static fn (string $name): bool => preg_match('/^ansilume_(ldap|login)_/', $name) === 1,
        ));
        $this->assertGreaterThan(25, count($names));
        $role = $this->flat(self::LDAP, '### The deploy role');
        $table = $this->section('docs/deployment.md', '### LDAP and sign-in settings');
        foreach ($names as $name) {
            $this->assertMentions('`' . $name . '`', $role, 'ldap.md, The deploy role');
            $default = $defaults[$name];
            $shown = match (true) {
                is_bool($default) => $default ? 'true' : 'false',
                $default === [] => '{}',
                $default === '' => '""',
                default => (string)$default,
            };
            $this->assertSame(1, preg_match('/^\| `' . $name . '` \| `' . preg_quote($shown, '/') . '` \|/m', $table), "deployment.md lists {$name} with its default {$shown}");
        }
        $this->assertMentions('`ansilume_extra_env`', $role, 'ldap.md, The deploy role');
        $this->assertMentions('| `ansilume_extra_env` | `{}` |', $this->flat('docs/deployment.md', '### Further settings of .env'), 'deployment.md');
    }

    public function testWhatItDoesNotDoNamesTheLimits(): void
    {
        $limits = $this->flat(self::LDAP, '## What it does not do');
        foreach (
            [
                '**No Kerberos, no single sign-on, no SASL.**',
                '**Simple bind over TLS only.**',
                '(`Strong(er) authentication required`)',
                '**Protected Users** (refused with `52f`)',
                'smart card',
                '**Log On To** list does not name the domain controllers (`531`)',
                '**One domain.**',
                'Global Catalog',
                '**No trusts, no foreign security principals.**',
            ] as $needle
        ) {
            $this->assertMentions($needle, $limits, 'ldap.md, What it does not do');
        }
    }

    public function testTheServiceAccountSectionSaysHowNotToLockItOut(): void
    {
        $account = $this->flat(self::LDAP, '### The service account');
        foreach (
            [
                '**A plain domain user, read-only.**',
                '**Not in Protected Users**',
                'refused with `531`',
                '**A wrong password locks it out.**',
                '`account locked out (AD data 775)`',
                '[Throttling](#throttling) counts by the name typed and the client address and does not protect the service account.',
                '**Rotating its password**',
                'Check with `php yii ldap/test-connection`: `Service bind: OK`.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $account, 'ldap.md, The service account');
        }
        $this->assertMentions('see [The service account](#the-service-account)', $this->flat(self::LDAP, '### Throttling'), 'ldap.md, Throttling');
        $gc = $this->flat(self::LDAP, '### Global Catalog and read-only domain controllers');
        foreach (['ports 3268', '**universal** groups only', '`accountExpires` is not', '**Read-only domain controllers.**', 'Password Replication Policy'] as $needle) {
            $this->assertMentions($needle, $gc, 'ldap.md, Global Catalog');
        }
        $this->assertMentions('it must end within `LDAP_TIMEOUT` (default `5`)', $this->flat(self::LDAP, '### Groups and roles'), 'ldap.md, Groups and roles');
    }

    /**
     * The script of the crontab runs as docs/ldap.md has it: it prints
     * nothing for a run that exits with 0 (cron mails nothing), prints the
     * output of any other run with its code, keeps every run in its log and
     * exits with the run's code. Regression (AD re-test, quickstart install):
     * the script appended to /var/log/ansilume/ldap-sync.log, which nothing
     * created, so every run printed `can't create …` (cron mailed it each
     * hour, a run that succeeded too) and no run was kept: the log of the
     * test lies in a directory that does not exist yet.
     */
    public function testRegressionTheCronScriptAlertsOnAFailedRun(): void
    {
        $commands = $this->section(self::LDAP, '## Console commands');
        $this->assertSame(1, preg_match('/```sh\n(#!\/bin\/sh\n.*?)```/s', $commands, $script));
        $this->assertMatchesRegularExpression('/^MAILTO=\S+\n15 \* \* \* \* \/usr\/local\/bin\/ansilume-ldap-sync$/m', $commands);
        $this->assertStringNotContainsString('ldap/sync >> /var/log', $commands, 'A crontab entry that sends the output to a log alerts no one.');

        $dir = sys_get_temp_dir() . '/ansilume-ldap-cron-' . bin2hex(random_bytes(4));
        mkdir($dir . '/bin', 0700, true);
        try {
            file_put_contents($dir . '/bin/docker', "#!/bin/sh\necho \"[ldap] Done. errors=\$FAKE_RC\"\nexit \$FAKE_RC\n");
            chmod($dir . '/bin/docker', 0700);
            $run = str_replace(['cd /opt/ansilume', 'log=/var/log/ansilume/ldap-sync.log'], ['cd ' . $dir, 'log=' . $dir . '/log/sync.log'], $script[1]);
            $this->assertStringContainsString('cd ' . $dir, $run);
            $this->assertStringContainsString('docker compose exec -T -u www-data app php yii ldap/sync', $run);

            $this->assertSame([0, ''], $this->runScript($run, $dir, 0));
            $this->assertSame([1, "ldap/sync exited with 1:\n[ldap] Done. errors=1\n"], $this->runScript($run, $dir, 1));
            $this->assertSame([78, "ldap/sync exited with 78:\n[ldap] Done. errors=78\n"], $this->runScript($run, $dir, 78));
            $log = (string)file_get_contents($dir . '/log/sync.log');
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ exit 0\n\[ldap\] Done\. errors=0\n.*exit 1\n.*exit 78\n/s', $log);
        } finally {
            array_map('unlink', array_filter([$dir . '/bin/docker', $dir . '/log/sync.log'], 'file_exists'));
            array_map('rmdir', array_filter([$dir . '/bin', $dir . '/log'], 'is_dir'));
            rmdir($dir);
        }
    }

    /**
     * The messages of the sync status as the docs quote them, and the
     * threshold of the alert as LdapSyncStatus has it.
     */
    public function testTheDocsQuoteTheSyncStatus(): void
    {
        $commands = $this->flat(self::LDAP, '## Console commands');
        $this->assertMentions('`' . strstr(LdapSyncStatus::STALE, '%d', true), $commands, 'ldap.md');
        $this->assertMentions('`' . strstr(LdapSyncStatus::RECORD_FAILED, ' (', true) . ' (…)`', $commands, 'ldap.md');
        $this->assertMentions('`time() - ansilume_ldap_sync_last_success_timestamp > ' . LdapSyncStatus::STALE_AFTER_SECONDS . '`', $commands, 'ldap.md');
        $this->assertMentions('(`0` before the first success)', $commands, 'ldap.md');

        $monitoring = $this->flat('docs/monitoring.md');
        foreach (['ansilume_ldap_sync_last_success_timestamp', 'ansilume_ldap_sync_last_run_timestamp', 'ansilume_ldap_sync_last_exit_code', '"ldap_sync": { "enabled": true,'] as $needle) {
            $this->assertMentions($needle, $monitoring, 'monitoring.md');
        }
        $this->assertMentions('time() - ansilume_ldap_sync_last_success_timestamp > ' . LdapSyncStatus::STALE_AFTER_SECONDS, $monitoring, 'monitoring.md');

        $entry = $this->flat('docs/troubleshooting.md', '## ldap/sync has not succeeded for a day');
        $this->assertMentions('`' . sprintf(LdapSyncStatus::STALE, 49, '2026-12-17 03:00') . '`', $entry, 'troubleshooting.md');
        $this->assertMentions('`' . strstr(LdapSyncStatus::NEVER_SUCCEEDED, ':', true) . ': …`', $entry, 'troubleshooting.md');
        $this->assertMentions('[ldap/sync has not succeeded for a day](#ldapsync-has-not-succeeded-for-a-day)', $this->flat('docs/troubleshooting.md'), 'troubleshooting.md');
    }

    public function testTheUpdateSectionSaysWhatChangedAndHowToGoBack(): void
    {
        $section = $this->flat('docs/updating.md', LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        foreach (
            [
                '**The deploy role sets LDAP and the sign-in throttle.**',
                'a setting added to `.env` by hand was gone after the next run, and LDAP with it',
                '`ansilume_ldap_ca_cert_file`',
                '`ansilume_extra_env`',
                '**The quickstart\'s update keeps the override.**',
                '**When ldap/sync last succeeded.**',
                '(`m000100_000000_create_ldap_sync_status`)',
                '`time() - ansilume_ldap_sync_last_success_timestamp > 90000`',
                '**Going back.** One schema change: the table `ldap_sync_status`, which 2.18.0 does not read',
                'The deploy role of 2.18.0 has none of the LDAP and sign-in variables',
                '`docker compose -f docker-compose.prebuilt.yml -f docker-compose.override.yml up -d` after its update.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, 'updating.md');
        }
        $this->assertFileExists($this->root() . '/migrations/m000100_000000_create_ldap_sync_status.php');
    }

    /**
     * @return array{0: int, 1: string} exit code and standard output
     */
    private function runScript(string $script, string $dir, int $code): array
    {
        $process = proc_open(['sh', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $dir . '/bin:' . (string)getenv('PATH'), 'FAKE_RC' => (string)$code]);
        $this->assertIsResource($process);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame('', $err);

        return [proc_close($process), $out];
    }
}
