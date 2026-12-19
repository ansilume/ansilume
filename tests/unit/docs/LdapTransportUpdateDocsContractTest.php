<?php

declare(strict_types=1);

namespace app\tests\unit\docs;

use app\services\ldap\LdapConfig;
use app\services\ldap\LdapConnector;
use app\services\ldap\LdapErrorText;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSettings;
use app\services\ldap\PhpLdapClient;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/**
 * The update notes, docs/ldap.md, the troubleshooting guide and the .env
 * examples of the transport fixes of the AD campaign say what the code
 * does: the messages they quote are the code's, and the settings they show
 * load as written.
 *
 * Regression (TR-F01..F15): ldap.md said that LDAP_TIMEOUT bounds the
 * initial bind (it bounded the connect only), named no way to give the CA
 * of the directory, and listed an API endpoint that answered 404; the
 * .env examples showed an unquoted bind DN with blanks, which stops the
 * .env of a source installation from loading.
 */
final class LdapTransportUpdateDocsContractTest extends TestCase
{
    use ReadsOperatorDocs;

    private const UPDATING = 'docs/updating.md';

    private const LDAP = 'docs/ldap.md';

    private const TROUBLESHOOTING = 'docs/troubleshooting.md';

    /** The heading the hints and messages of the code name. */
    private const TLS_HEADING = 'TLS and the CA of your directory';

    private function prefix(string $pattern): string
    {
        return rtrim((string)strstr($pattern, '%s', true)) . ' …';
    }

    public function testTheUpdateSectionSaysWhatChangedAndHowToGoBack(): void
    {
        $section = $this->flat(self::UPDATING, LdapIdentityUpdateDocsContractTest::UPDATE_SECTION);
        foreach (
            [
                '**LDAP settings that cannot be used stop LDAP.**',
                '`' . sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl') . '`',
                '`ldap/sync` exits with `78`',
                '**A domain controller that does not answer no longer holds the web UI.**',
                'Now `LDAP_TIMEOUT` (' . LdapSettings::TIMEOUT_MIN . ' to ' . LdapSettings::TIMEOUT_MAX . ' seconds) bounds the TLS handshake, every bind and every search too',
                '**TLS: LDAP_CA_CERT and the reason of a failure.**',
                '`' . $this->prefix(PhpLdapClient::USER_BIND_NO_VERDICT) . '`',
                '**Checking the directory: test-connection and the API.**',
                '`Base DN search: FAILED`, `' . PhpLdapClient::BASE_DN_READ_FAILED . ': …`',
                '`GET` and `POST /api/v1/admin/ldap/test` answered `404` to every request in every release up to 2.18.0',
                '2.18.0 ignores `LDAP_CA_CERT` and `LDAP_BIND_PASSWORD_FILE`',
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
                '### ' . self::TLS_HEADING,
                '`' . sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl') . '`',
                'a whole number from ' . LdapSettings::TIMEOUT_MIN . ' to ' . LdapSettings::TIMEOUT_MAX . '.',
                '**`LDAP_TIMEOUT`** (default `' . LdapSettings::DEFAULT_TIMEOUT . '`)',
                '`' . str_replace('%s', '…', (string)strstr(LdapConnector::CA_CERT_UNREADABLE, ' mount', true)) . ' …`',
                '(`' . strstr(LdapSettings::BIND_PASSWORD_MISSING, ' Active Directory', true) . ' …`)',
                '`' . $this->prefix(PhpLdapClient::USER_BIND_NO_VERDICT) . '` |',
                '`' . $this->prefix(LdapService::SIGN_IN_SERVICE_BIND_FAILED) . '`',
                'hint: ' . strstr(LdapErrorText::HINT_CERTIFICATE, ' (docs/', true) . ' …',
                'its `Service bind:` and `Base DN search:` lines read `OK`',
                'Up to 2.18.0 the endpoint answered `404` to every request',
                '**Known limit:** over TLS 1.3',
            ] as $needle
        ) {
            $this->assertMentions($needle, $ldap, self::LDAP);
        }
        foreach ([LdapErrorText::HINT_CERTIFICATE, LdapConnector::CA_CERT_UNREADABLE] as $message) {
            $this->assertStringContainsString('docs/ldap.md, "' . self::TLS_HEADING . '"', $message);
        }
    }

    public function testTheTroubleshootingEntryNamesTheReasons(): void
    {
        $entry = $this->flat(self::TROUBLESHOOTING, '## Every LDAP sign-in fails with "Incorrect username or password"');
        foreach (
            [
                '`' . strstr(sprintf(LdapSettings::ENCRYPTION_INVALID, 'ssl'), ' No connection', true) . ' …`',
                '`' . $this->prefix(LdapService::SIGN_IN_SERVICE_BIND_FAILED) . '`',
                '[ldap.md](ldap.md#tls-and-the-ca-of-your-directory)',
                '`LDAP_BIND_PASSWORD_FILE`',
            ] as $needle
        ) {
            $this->assertMentions($needle, $entry, self::TROUBLESHOOTING);
        }
    }

    /**
     * Every transport setting the examples show loads as written, through
     * Dotenv as a source installation reads it, and means what the comment
     * says.
     */
    public function testTheEnvExamplesLoadAsTheCodeReadsThem(): void
    {
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $text = $this->read($file);
            $values = [];
            foreach (['LDAP_HOST', 'LDAP_ENCRYPTION', 'LDAP_VERIFY_PEER', 'LDAP_CA_CERT', 'LDAP_TIMEOUT', 'LDAP_BIND_DN', 'LDAP_BIND_PASSWORD_FILE'] as $name) {
                $this->assertSame(1, preg_match('/^#(' . $name . '=.*)$/m', $text, $match), "{$file} shows {$name}");
                $values += Dotenv::parse($match[1]);
            }
            $config = LdapConfig::fromArray([
                'enabled' => true,
                'host' => $values['LDAP_HOST'],
                'encryption' => $values['LDAP_ENCRYPTION'],
                'port' => 389,
                'verifyPeer' => $values['LDAP_VERIFY_PEER'],
                'timeout' => $values['LDAP_TIMEOUT'],
                'baseDn' => 'DC=example,DC=com',
                'bindDn' => $values['LDAP_BIND_DN'],
                'bindPassword' => 'example',
            ]);
            $this->assertNull($config->settingsError, $file);
            $this->assertSame('ldap://dc01.example.com:389 ldap://dc02.example.com:389', $config->uri(), $file);
            $this->assertSame('CN=ansilume-svc,OU=Service Accounts,DC=example,DC=com', $config->bindDn, $file);
            $this->assertTrue($config->verifyPeer, $file);
            $this->assertSame(LdapSettings::DEFAULT_TIMEOUT, $config->timeout, $file);
            $this->assertStringContainsString('OUTBOUND_CA_BUNDLE does not apply to LDAP.', $text, $file);
        }
        $params = $this->read('config/params.php');
        foreach (['LDAP_CA_CERT', 'LDAP_BIND_PASSWORD_FILE'] as $name) {
            $this->assertStringContainsString("\$_ENV['{$name}']", $params);
        }
    }
}
