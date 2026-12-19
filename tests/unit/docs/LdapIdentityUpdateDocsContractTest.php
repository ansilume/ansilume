<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\models\AuditLog;
use app\models\LoginForm;
use app\services\LoginRateLimiter;
use app\services\audit\AuditEntryBounds;
use app\services\ldap\AdBindRefusal;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapEmailChoice;
use app\services\ldap\LdapFilterTemplate;
use app\services\ldap\LdapService;
use app\services\ldap\LdapUserProvisioner;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\TestCase;

/**
 * The update notes and docs/ldap.md of the identity fixes of the AD campaign
 * say what the code does: the section of updating.md after the framework's
 * of the same update, the settings
 * of the throttle with their defaults (config/services.php, .env.example,
 * .env.prod.example), the default user filter, the reasons that
 * ldap.login.failed records and the audit actions.
 */
final class LdapIdentityUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    public const UPDATE_SECTION = '## After updating from 2.18.0 or older: sign-ins, LDAP and Active Directory';

    private const UPDATING = 'docs/updating.md';

    private const LDAP = 'docs/ldap.md';

    /** The settings of the throttle and their defaults. */
    private const SETTINGS = ['LOGIN_MAX_FAILURES' => 5, 'LOGIN_MAX_FAILURES_PER_IP' => 100, 'LOGIN_FAILURE_WINDOW' => 900];

    public function testTheSectionFollowsTheFrameworkAndPrecedesTheQueueOfTheSameUpdate(): void
    {
        $this->assertUpdateSectionBetween(Yii2056UpdateDocsContractTest::UPDATE_SECTION, self::UPDATE_SECTION, YiiQueue3UpdateDocsContractTest::UPDATE_SECTION);
    }

    public function testTheSectionSaysWhatChanged(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        foreach (
            [
                '`' . AuditLog::ACTION_USER_LOGIN_THROTTLED . '`',
                '`' . AuditLog::ACTION_LDAP_UID_MISMATCH . '`',
                '`LOGIN_MAX_FAILURES` (5)',
                '`LOGIN_MAX_FAILURES_PER_IP` (100)',
                '`LOGIN_FAILURE_WINDOW` (900 seconds)',
                '`' . LdapConfig::DEFAULT_USER_FILTER . '`',
                '`' . sprintf(LdapFilterTemplate::INVALID, LdapConfig::USER_FILTER_SETTING, '…') . '`',
                '`' . sprintf(LdapService::USER_BIND_FAILED, AdBindRefusal::ACCOUNT_DISABLED) . '`',
                '`{"ldap_uid": ""}`',
                '`<username>@' . LdapEmailChoice::FALLBACK_DOMAIN . '`',
                '`email_refused`',
                'at most ' . LoginForm::USERNAME_MAX_LENGTH . ' characters long',
                'longer than ' . AuditEntryBounds::MAX_USER_AGENT . ' characters',
                '`' . LoginForm::INCORRECT_CREDENTIALS . '`',
                '**Going back.**',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
    }

    /**
     * regression (review of the AD campaign): the section said that only
     * installations with LDAP_ENABLED=true must act and that local sign-ins
     * changed only by the throttle, while the shared address behind a proxy
     * throttles every sign-in, the local superadmin's too, and deactivation
     * deletes the API tokens of local accounts as well: an operator without
     * LDAP skipped it.
     */
    public function testRegressionWhoMustActNamesEveryInstallationAndTheProxy(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $whoMustAct = (string)strstr($section, '**Sign-ins are throttled.**', true);
        $this->assertStringStartsWith('## After updating from 2.18.0 or older: sign-ins,', self::UPDATE_SECTION, 'The heading names what changes for everyone.');
        foreach (
            [
                '**Who must act:** every installation, with LDAP or without',
                '`TRUSTED_PROXIES`',
                '`LOGIN_MAX_FAILURES_PER_IP`',
                'the local superadmin\'s included',
                'deletes their API tokens',
                'Installations with `LDAP_ENABLED=true` read the whole list',
            ] as $needle
        ) {
            $this->assertMentions($needle, $whoMustAct, 'Who must act of ' . self::UPDATE_SECTION);
        }
        $this->assertStringNotContainsString('Local sign-ins change only', $section);
    }

    public function testTheThrottleSettingsAreWiredAndDocumentedWithTheirDefaults(): void
    {
        $services = $this->read('config/services.php');
        $ldap = $this->read(self::LDAP);
        foreach (self::SETTINGS as $name => $default) {
            $this->assertStringContainsString("LoginRateLimiter::setting('{$name}', {$default})", $services, $name);
            $this->assertMentions("| `{$name}` | `{$default}` |", $ldap, self::LDAP);
            foreach (['.env.example', '.env.prod.example'] as $file) {
                $this->assertMentions("#{$name}={$default}", $this->read($file), $file);
            }
        }
        $limiter = new LoginRateLimiter();
        $this->assertSame([5, 100, 900], [$limiter->maxFailuresPerUsername, $limiter->maxFailuresPerIp, $limiter->windowSeconds]);
    }

    /**
     * AD campaign N1 and N3: the account counter, the sliding window, the
     * rule for sizing the limit, control characters, TRUSTED_PROXIES and
     * login/unthrottle are in the update notes, docs/ldap.md, the .env
     * examples and the deploy role, and TRUSTED_PROXIES is wired.
     */
    public function testTheThrottleFixesAreDocumentedAndTrustedProxiesIsWired(): void
    {
        $section = $this->flat(self::UPDATING, self::UPDATE_SECTION);
        $throttling = $this->flat(self::LDAP, '### Throttling');
        foreach (
            [
                '`TRUSTED_PROXIES`',
                'php yii login/unthrottle <username>',
                '`' . AuditLog::ACTION_USER_LOGIN_UNTHROTTLED . '`',
                '`' . LoginForm::USERNAME_CONTROL_CHARACTER . '`',
                'at most half the lowest lockout threshold',
                'fine-grained password policy',
                'the window slides',
            ] as $needle
        ) {
            $this->assertMentions($needle, $section, self::UPDATE_SECTION);
        }
        foreach (
            [
                '| `TRUSTED_PROXIES` | (empty) |',
                '`"throttled": "' . LoginForm::THROTTLED_ACCOUNT . '"`',
                'at most half of the **lowest** account lockout threshold',
                'fine-grained password policy (PSO)',
                '`' . LoginForm::USERNAME_CONTROL_CHARACTER . '`',
                '`' . AuditLog::ACTION_USER_LOGIN_UNTHROTTLED . '`',
                'php yii login/unthrottle --ip=198.51.100.7',
                'php yii login/unthrottle --all',
                '$proxy_add_x_forwarded_for',
                'the local break-glass superadmin\'s included',
            ] as $needle
        ) {
            $this->assertMentions($needle, $throttling, self::LDAP);
        }
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $this->assertMentions('#TRUSTED_PROXIES=', $this->read($file), $file);
        }
        $this->assertStringContainsString("TrustedProxies::trustedHosts((string)(\$_ENV['TRUSTED_PROXIES'] ?? ''))", $this->read('config/web.php'));
        $this->assertStringContainsString('TRUSTED_PROXIES={{ quoted(ansilume_trusted_proxies) }}', $this->read('deploy/roles/ansilume/templates/env'));
        $this->assertStringContainsString('ansilume_trusted_proxies: ""', $this->read('deploy/roles/ansilume/defaults/main.yaml'));
        $this->assertMentions('| `TRUSTED_PROXIES` |', $this->read('docs/installation.md'), 'docs/installation.md');
        $this->assertMentions('| `ansilume_trusted_proxies` |', $this->read('docs/deployment.md'), 'docs/deployment.md');
    }

    public function testTheDefaultUserFilterIsTheOneTheDocsName(): void
    {
        $this->assertSame(LdapConfig::DEFAULT_USER_FILTER, LdapConfig::fromArray([])->userFilter);
        $this->assertStringContainsString('(objectCategory=person)', LdapConfig::DEFAULT_USER_FILTER);
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $this->assertMentions('#LDAP_USER_FILTER=' . LdapConfig::DEFAULT_USER_FILTER, $this->read($file), $file);
            $this->assertMentions('# Default: ' . LdapConfig::DEFAULT_USER_FILTER, $this->read($file), $file);
        }
        $this->assertMentions('LDAP_USER_FILTER=' . LdapConfig::DEFAULT_USER_FILTER, $this->read(self::LDAP), self::LDAP);
    }

    public function testLdapMdListsTheReasonsOfARefusedSignIn(): void
    {
        $ldap = $this->read(self::LDAP);
        foreach (
            [
                LdapService::USER_NOT_FOUND,
                sprintf(LdapService::USER_BIND_FAILED, LdapService::INVALID_CREDENTIALS),
                sprintf(LdapService::USER_BIND_FAILED, AdBindRefusal::ACCOUNT_DISABLED),
                LdapService::COMPUTER_ACCOUNT,
                PhpLdapClient::NUL_BYTE_REFUSED,
                LdapUserProvisioner::UID_CONFLICT,
                LdapUserProvisioner::USERNAME_TAKEN,
                LdapUserProvisioner::AUTO_PROVISION_DISABLED,
                LoginForm::DEACTIVATED_IN_ANSILUME,
            ] as $reason
        ) {
            $this->assertMentions('| `' . $reason . '` |', $ldap, self::LDAP);
        }
        $this->assertMentions('| `' . PhpLdapClient::USER_SEARCH_FAILED . ': …`, `' . PhpLdapClient::USER_SEARCH_NOT_ONE . '` |', $ldap, self::LDAP);
        foreach (array_keys(AdBindRefusal::REASONS) as $code) {
            $this->assertMentions('`' . $code . '`', $ldap, self::LDAP);
        }
        $this->assertMentions('`' . sprintf(AdBindRefusal::UNKNOWN, '<code>') . '`', $ldap, self::LDAP);
        $this->assertMentions('**Protected Users**', $ldap, self::LDAP);
        $this->assertMentions('`' . sprintf(LdapUserProvisioner::SAVE_REFUSED, '<attributes>') . '`', $ldap, self::LDAP);
        $this->assertMentions(LdapUserProvisioner::ENTRY_REPLACED, $this->flat(self::LDAP, '### Recreated directory users'), self::LDAP);
        $this->assertMentions('`' . AuditLog::ACTION_LDAP_UID_MISMATCH . '`', $ldap, self::LDAP);
        $this->assertMentions('`' . AuditLog::ACTION_USER_LOGIN_THROTTLED . '`', $ldap, self::LDAP);
    }
}
