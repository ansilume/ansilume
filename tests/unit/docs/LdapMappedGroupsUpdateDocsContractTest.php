<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\models\AuditLog;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapMappedGroups;
use app\services\ldap\LdapProvisioningAudit;
use app\services\ldap\LdapRoleRemovalGuard;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/**
 * The update notes, docs/ldap.md and the .env examples of the fix of critic
 * N2 of the AD campaign say what the code does: ldap/test-connection fails
 * for a key of LDAP_ROLE_MAPPING that names no group, ldap/sync stops
 * before it revokes a role from most of its holders, and a sign-in of a
 * user in no mapped group is recorded as such. The messages they quote are
 * the code's, the setting they show loads as written, and its default is
 * the code's.
 */
final class LdapMappedGroupsUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    private const UPDATING = 'docs/updating.md';

    private const LDAP = 'docs/ldap.md';

    /**
     * The guard's line as the docs quote it: up to ` …`, with the role and
     * the counts of the example.
     */
    private function guardLine(string $role, string $revoked, string $holders): string
    {
        $line = trim((string)LdapRoleRemovalGuard::refusalOf(['ROLE' => ['holders' => 9, 'revoked' => 8]], LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT));
        $line = str_replace(['"ROLE"', '8 of 9'], ['"' . $role . '"', $revoked . ' of ' . $holders], $line);
        return (string)strstr($line, ' Check', true);
    }

    public function testTheUpdateSectionSaysWhatChangedAndHowToGoBack(): void
    {
        $section = $this->flat(self::UPDATING, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        $guard = $this->guardLine('<role>', '<n>', '<n>');
        foreach (
            [
                '**A key that names no group fails the test, and ldap/sync stops before it revokes a role from most of its holders.**',
                '`Role mapping: <n> group(s), <n> NOT FOUND`',
                '`role_mapping.missing_keys`',
                '`LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` (`' . LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT . '`)',
                '`' . strstr($guard, ' of the LDAP accounts that hold a role', true) . ' …`',
                '`' . AuditLog::ACTION_LDAP_SYNC_REFUSED . '`',
                '`no_mapped_group`',
                '2.18.0 ignores `LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` too',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        }
    }

    public function testLdapMdSaysWhatTheCodeDoes(): void
    {
        $ldap = $this->flat(self::LDAP);
        $notFound = sprintf(
            LdapMappedGroups::NOT_FOUND,
            0,
            sprintf(LdapMappedGroups::KEY, '<key>', '<role>', LdapMappedGroups::NO_SUCH_DN),
        );
        foreach (
            [
                '**A key that names no group.**',
                '`Role mapping: 3 group(s), 1 NOT FOUND`',
                '`' . str_replace('0 key(s)', '<n> key(s)', (string)strstr($notFound, '. No user', true)) . '. …`',
                '**before you move or rename a mapped group**',
                'Ansilume maps no `objectSid` or `objectGUID`',
                '`' . strstr(LdapProvisioningAudit::NO_MAPPED_GROUP, ' If the user', true) . ' …`',
                '`' . sprintf(LdapProvisioningAudit::NO_MAPPED_GROUP_LOG, '<username>', '<roles>') . '`',
                'the first ' . LdapProvisioningAudit::GROUPS_LISTED . ' groups',
                '`LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT` (default `' . LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT . '`)',
                'and from at least ' . LdapRoleRemovalGuard::GUARD_MIN . ' of them',
                '`' . $this->guardLine('admin', '3', '3') . ' …`',
                '| A mapped group moved or renamed, or a group filter or mapping key that matches nothing |',
            ] as $needle
        ) {
            $this->assertMentions($needle, $ldap, self::LDAP);
        }
    }

    public function testTheEnvExamplesShowTheLimitAsTheCodeReadsIt(): void
    {
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $text = $this->read($file);
            $line = '#LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT=' . LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT;
            $this->assertStringContainsString("\n" . $line . "\n", $text, $file);
            $parsed = Dotenv::parse(ltrim($line, '#'));
            $this->assertSame(
                LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT,
                LdapConfig::fromArray(['syncMaxRoleRemovalPercent' => $parsed['LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT']])->syncMaxRoleRemovalPercent
            );
        }
        $this->assertStringContainsString("\$_ENV['LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT']", $this->read('config/params.php'));
    }
}
