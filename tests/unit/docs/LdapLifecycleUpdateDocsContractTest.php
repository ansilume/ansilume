<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\commands\LdapController;
use app\models\AuditLog;
use app\models\UserForm;
use app\services\ldap\AdAccountState;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapManagedNames;
use app\services\ldap\LdapSyncPlan;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/**
 * The update notes, docs/ldap.md and the .env examples of the lifecycle
 * fixes of the AD campaign say what the code does: the messages they quote
 * are the code's, the setting they show loads as written, and its default
 * is the code's.
 *
 * Regression (LC-01..17): ldap.md said that ldap/sync disables the users
 * the directory no longer has and that Ansilume recognises a user across
 * renames, while it disabled renamed users, kept accounts Active Directory
 * disabled, and disabled every account when the base DN was wrong; it
 * said that the Edit User form keeps the email, which it changed.
 */
final class LdapLifecycleUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    private const UPDATING = 'docs/updating.md';

    private const LDAP = 'docs/ldap.md';

    private function guardLine(): string
    {
        $line = trim(sprintf(LdapSyncPlan::GUARD_REFUSED, 0, 0, LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT));
        return str_replace('0 of 0 ', '<n> of <n> ', strstr($line, ' Check', true) ?: $line);
    }

    public function testTheUpdateSectionSaysWhatChangedAndHowToGoBack(): void
    {
        $section = $this->flat(self::UPDATING, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        foreach (
            [
                '**Accounts Active Directory disabled or let expire are disabled.**',
                '`' . AdAccountState::DISABLED . '`',
                '`' . AdAccountState::EXPIRED . '`',
                '`' . trim(sprintf(LdapController::SYNC_DISABLE_DIRECTORY, '<username>', '…')) . '`',
                '**Renamed directory users keep their account.**',
                '`' . sprintf(LdapManagedNames::REFUSED, 'username') . '`',
                '**ldap/sync stops before it disables many accounts.**',
                '`' . $this->guardLine() . ' …`',
                '`LDAP_SYNC_MAX_MISSING_PERCENT` (`' . LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT . '`)',
                '`' . AuditLog::ACTION_LDAP_SYNC_REFUSED . '`',
                '`php yii ldap/sync --force`',
                '`[ldap] No active superadmin is left after this sync: …`',
                'now exits with `78` while active LDAP accounts exist',
                '**Deactivating a user ends their sessions and API tokens.**',
                '(`tokens_revoked` in the audit entry)',
                '2.18.0 ignores `LDAP_SYNC_MAX_MISSING_PERCENT` and `--force`',
                'before going back, add `(!(userAccountControl:1.2.840.113556.1.4.803:=2))` to `LDAP_USER_FILTER`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        }
        $this->assertStringStartsWith('[ldap] No active superadmin is left after this sync: ', LdapController::SYNC_NO_SUPERADMIN_LEFT);
    }

    public function testLdapMdSaysWhatTheCodeDoes(): void
    {
        $ldap = $this->flat(self::LDAP);
        foreach (
            [
                '### Renamed directory users',
                '`' . sprintf(LdapManagedNames::REFUSED, 'username') . '`',
                '| `' . AdAccountState::DISABLED . '`, `' . AdAccountState::EXPIRED . '` |',
                '`' . trim(sprintf(LdapController::SYNC_DISABLE_MISSING, '<username>', 'User not found in directory.')) . '`',
                '`' . trim(sprintf(LdapController::SYNC_DISABLE_DIRECTORY, '<username>', AdAccountState::DISABLED)) . '`',
                '`' . $this->guardLine() . ' …`',
                '`LDAP_SYNC_MAX_MISSING_PERCENT` (default `' . LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT . '`)',
                '`' . trim(LdapController::SYNC_NO_SUPERADMIN_LEFT) . '`',
                '`' . str_replace('%d', '<n>', trim(LdapController::SYNC_DISABLED_WITH_ACCOUNTS)) . '`',
                '### Turning LDAP off',
                '- `' . AuditLog::ACTION_LDAP_SYNC_REFUSED . '`',
                '| Account disabled or expired in Active Directory |',
                '| User renamed in directory |',
                'Ansilume stores no display name',
            ] as $needle
        ) {
            $this->assertMentions($needle, $ldap, self::LDAP);
        }
        $this->assertStringNotContainsString('Updates DN/email/display name', $ldap);
        $this->assertSame('ldap.sync.refused', AuditLog::ACTION_LDAP_SYNC_REFUSED);
        $this->assertStringNotContainsString('display name', UserForm::DIRECTORY_NOTICE);
    }

    public function testTheEnvExamplesShowTheLimitAsTheCodeReadsIt(): void
    {
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $text = $this->read($file);
            $line = '#LDAP_SYNC_MAX_MISSING_PERCENT=' . LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT;
            $this->assertStringContainsString("\n" . $line . "\n", $text, $file);
            $parsed = Dotenv::parse(ltrim($line, '#'));
            $this->assertSame(
                LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT,
                LdapConfig::fromArray(['syncMaxMissingPercent' => $parsed['LDAP_SYNC_MAX_MISSING_PERCENT']])->syncMaxMissingPercent
            );
        }
        $this->assertStringContainsString("\$_ENV['LDAP_SYNC_MAX_MISSING_PERCENT']", $this->read('config/params.php'));
    }
}
