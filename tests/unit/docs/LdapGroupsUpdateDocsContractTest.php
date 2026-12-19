<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\commands\LdapController;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapConsoleLines;
use app\services\ldap\LdapRoleAssignments;
use app\services\ldap\LdapRoleMapping;
use app\services\ldap\PhpLdapClient;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/**
 * The update notes, docs/ldap.md and the .env examples of the groups fixes
 * of the AD campaign say what the code does: the messages they quote are
 * the code's, and the settings they show load as written.
 *
 * Regression (GR-F05, GR-F07, GR-F11): ldap.md said nothing of who may sign
 * in, nested groups, the primary group, where groups are searched or the
 * superadmin flag; it said that an invalid mapping silently became an
 * empty one, and its example mapping, written with a DN, would have stopped
 * the .env of a source installation from loading.
 */
final class LdapGroupsUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    private const UPDATING = 'docs/updating.md';

    private const LDAP = 'docs/ldap.md';

    private const IN_CHAIN_FILTER = '(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%s))';

    public function testTheUpdateSectionSaysWhatChangedAndHowToGoBack(): void
    {
        $section = $this->flat(self::UPDATING, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        foreach (
            [
                '`' . sprintf(LdapRoleMapping::INVALID, '…') . '`',
                '`' . PhpLdapClient::GROUP_SEARCH_FAILED . ': …`',
                'exit code `78`',
                '`unknown_roles`',
                '`LDAP_GROUP_BASE_DN`',
                '`' . self::IN_CHAIN_FILTER . '`',
                '`' . sprintf(str_replace('%d', '<n>', trim(LdapController::SYNC_DONE))) . '`',
                '(`roles +<added> -<removed>`)',
                '`resolver 127.0.0.11`',
                'Before going back, write the mapping with group names',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        }
    }

    public function testLdapMdSaysWhatTheCodeDoes(): void
    {
        $ldap = $this->flat(self::LDAP);
        foreach (
            [
                '| `' . sprintf(LdapRoleMapping::INVALID, '…') . '` |',
                '| `' . PhpLdapClient::GROUP_SEARCH_FAILED . ': …` |',
                '`' . sprintf(LdapRoleAssignments::UNKNOWN_ROLE_SKIPPED, '<role>') . '`',
                '`' . trim(sprintf(LdapController::SYNC_USER_FAILED, '<username>', '<reason>')) . '`',
                '`' . trim(sprintf(LdapConsoleLines::TEST_USER_UNKNOWN_ROLE, '')) . '`',
                'LDAP_GROUP_FILTER=' . self::IN_CHAIN_FILTER,
                '`MaxPageSize` (1000)',
                '(`primaryGroupID`, `Domain Users` as a rule) is never listed in `member` and is never found',
                '**The superadmin flag is not the directory\'s.**',
                'The Edit User form of an LDAP account says so.',
            ] as $needle
        ) {
            $this->assertMentions($needle, $ldap, self::LDAP);
        }
        $this->assertStringNotContainsString('silently falls back to an empty map', $ldap);
        $this->assertSame(1000, PhpLdapClient::GROUP_PAGE_SIZE * 2, 'ldap.md says 500 groups a page');
    }

    /**
     * The mapping of ldap.md's Active Directory example loads with
     * phpdotenv as the source installation reads .env, maps group DNs, and
     * would not load unquoted.
     */
    public function testTheExampleMappingLoadsAndMapsDns(): void
    {
        $this->assertSame(1, preg_match("/^LDAP_ROLE_MAPPING='[^\\n]+'$/m", $this->read(self::LDAP), $line), 'ldap.md quotes the example in single quotes');
        $value = Dotenv::parse($line[0])['LDAP_ROLE_MAPPING'] ?? null;
        $this->assertIsString($value);

        $mapping = LdapRoleMapping::of($value);
        $this->assertNull($mapping->error);
        $this->assertSame([], $mapping->nameKeys(), 'the example maps DNs only');
        $this->assertSame(['admin'], $mapping->rolesFor(['Ansilume Admins'], ['cn=ansilume admins,ou=groups,dc=corp,dc=example,dc=com'], ''));

        $unquoted = 'LDAP_ROLE_MAPPING=' . $value;
        try {
            Dotenv::parse($unquoted);
            $this->fail('An unquoted DN mapping loads: the note on quoting is wrong.');
        } catch (\Dotenv\Exception\InvalidFileException $e) {
            $this->assertStringContainsString('Encountered unexpected whitespace', $e->getMessage());
            $this->assertMentions('Encountered unexpected whitespace', $this->flat(self::LDAP), self::LDAP);
        }
    }

    /**
     * The commented examples of .env.example and .env.prod.example load
     * once uncommented, and give what their comments say.
     */
    public function testTheEnvExamplesShowSettingsThatLoad(): void
    {
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $text = $this->read($file);
            $this->assertSame(1, preg_match("/^# Example: ('\\{[^\\n]+\\}')$/m", $text, $example), "{$file}: the example mapping");
            $values = Dotenv::parse('LDAP_ROLE_MAPPING=' . $example[1] . "\nLDAP_GROUP_BASE_DN=OU=Groups,DC=example,DC=com\n");
            $mapping = LdapRoleMapping::of($values['LDAP_ROLE_MAPPING']);
            $this->assertNull($mapping->error, $file);
            $this->assertSame([], $mapping->nameKeys(), $file);
            $config = LdapConfig::fromArray(['baseDn' => 'DC=example,DC=com', 'groupBaseDn' => $values['LDAP_GROUP_BASE_DN']]);
            $this->assertSame('OU=Groups,DC=example,DC=com', $config->groupSearchBase(), $file);
            $this->assertMentions('#LDAP_GROUP_BASE_DN=OU=Groups,DC=example,DC=com', $text, $file);
            $this->assertMentions(self::IN_CHAIN_FILTER, $text, $file);
            $this->assertStringNotContainsString('#LDAP_ROLE_MAPPING={}', $text, "{$file}: {} is the same as empty, which the comment names");
        }
        $this->assertStringContainsString("'groupBaseDn' => (string)(\$_ENV['LDAP_GROUP_BASE_DN'] ?? '')", $this->read('config/params.php'));
    }
}
