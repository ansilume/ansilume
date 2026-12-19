<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapConfig;
use app\services\ldap\LdapErrorText;
use app\services\ldap\LdapHosts;
use app\services\ldap\LdapSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The transport settings of LDAP are read strictly, from config/params.php
 * on: a value Ansilume does not know is refused, never read as another.
 *
 * Regressions of the AD campaign (transport): TR-F03 (`LDAP_ENCRYPTION=ssl`
 * connected without TLS), TR-F04 (an empty or misspelled LDAP_VERIFY_PEER
 * turned certificate verification off), TR-F12 (an empty, zero or
 * non-numeric LDAP_TIMEOUT broke every connection, -1 waited 130 s), TR-F13
 * (a list of domain controllers, or an URI, in LDAP_HOST failed), TR-F14 (a
 * bind DN with an empty password was sent), TR-F09 (no way to give the
 * service account's password without a .env parser), TR-F06 (the reason of
 * a TLS failure was dropped), TR-F15 (no warning of plain LDAP).
 */
final class LdapTransportSettingsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        $this->savedEnv = [];
        parent::tearDown();
    }

    /**
     * LdapConfig as config/params.php builds it from these environment values.
     *
     * @param array<string, string> $env
     */
    private function configFromEnv(array $env): LdapConfig
    {
        foreach ($env as $key => $value) {
            if (!array_key_exists($key, $this->savedEnv)) {
                $this->savedEnv[$key] = $_ENV[$key] ?? null;
            }
            $_ENV[$key] = $value;
        }
        $params = require dirname(__DIR__, 4) . '/config/params.php';
        $this->assertIsArray($params['ldap'] ?? null);
        return LdapConfig::fromArray($params['ldap']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function encryptionTypos(): array
    {
        return ['ssl' => ['ssl'], 'tls' => ['tls'], 'start_tls' => ['start_tls'], 'start tls' => ['start tls'], 'ldap' => ['ldap']];
    }

    #[DataProvider('encryptionTypos')]
    public function testRegressionATypoOfLdapEncryptionIsRefused(string $typo): void
    {
        $config = $this->configFromEnv(['LDAP_ENCRYPTION' => $typo, 'LDAP_HOST' => 'dc1.example.com']);
        $this->assertSame(sprintf(LdapSettings::ENCRYPTION_INVALID, $typo), $config->settingsError);
        $this->assertSame($config->settingsError, $config->blockingProblem());
        $this->assertSame($config->settingsError, $config->configProblem());
    }

    public function testTheKnownEncryptionsAreReadWithoutCaseOrBlanks(): void
    {
        $this->assertSame('starttls', $this->configFromEnv(['LDAP_ENCRYPTION' => ' StartTLS '])->encryption);
        $this->assertSame('ldaps', $this->configFromEnv(['LDAP_ENCRYPTION' => 'LDAPS'])->encryption);
        $none = $this->configFromEnv(['LDAP_ENCRYPTION' => '']);
        $this->assertSame(LdapConfig::ENCRYPTION_NONE, $none->encryption);
        $this->assertNull($none->settingsError);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function verifyPeerOn(): array
    {
        return ['empty' => [''], 'blank' => [' '], 'true' => ['true'], '1' => ['1'], 'yes' => ['yes'], 'on' => ['ON']];
    }

    #[DataProvider('verifyPeerOn')]
    public function testRegressionAnEmptyOrTrueVerifyPeerChecksTheCertificate(string $value): void
    {
        $config = $this->configFromEnv(['LDAP_VERIFY_PEER' => $value]);
        $this->assertTrue($config->verifyPeer);
        $this->assertNull($config->settingsError);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function verifyPeerOff(): array
    {
        return ['false' => ['false'], '0' => ['0'], 'no' => ['no'], 'off' => ['Off']];
    }

    #[DataProvider('verifyPeerOff')]
    public function testOnlyAnExplicitFalseTurnsVerificationOff(string $value): void
    {
        $config = $this->configFromEnv(['LDAP_VERIFY_PEER' => $value]);
        $this->assertFalse($config->verifyPeer);
        $this->assertNull($config->settingsError);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function verifyPeerTypos(): array
    {
        return ['ture' => ['ture'], 'enabled' => ['enabled'], 'disabled' => ['disabled'], 'flase' => ['flase']];
    }

    #[DataProvider('verifyPeerTypos')]
    public function testRegressionAMisspelledVerifyPeerKeepsVerificationOnAndIsRefused(string $value): void
    {
        $config = $this->configFromEnv(['LDAP_VERIFY_PEER' => $value]);
        $this->assertTrue($config->verifyPeer);
        $this->assertSame(sprintf(LdapSettings::VERIFY_PEER_INVALID, $value), $config->settingsError);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badTimeouts(): array
    {
        return ['0' => ['0'], 'abc' => ['abc'], '-1' => ['-1'], '5s' => ['5s'], '121' => ['121'], '2.5' => ['2.5']];
    }

    #[DataProvider('badTimeouts')]
    public function testRegressionATimeoutThatIsNoWholeNumberOfSecondsIsRefused(string $value): void
    {
        $config = $this->configFromEnv(['LDAP_TIMEOUT' => $value]);
        $this->assertSame(LdapSettings::DEFAULT_TIMEOUT, $config->timeout, 'never 0 or less');
        $this->assertSame(
            sprintf(LdapSettings::TIMEOUT_INVALID, $value, LdapSettings::TIMEOUT_MIN, LdapSettings::TIMEOUT_MAX),
            $config->settingsError,
        );
    }

    public function testATimeoutIsAWholeNumberOfSecondsOrTheDefault(): void
    {
        $this->assertSame(5, $this->configFromEnv(['LDAP_TIMEOUT' => ''])->timeout);
        $this->assertNull($this->configFromEnv(['LDAP_TIMEOUT' => ''])->settingsError);
        $this->assertSame(1, $this->configFromEnv(['LDAP_TIMEOUT' => '1'])->timeout);
        $this->assertSame(120, $this->configFromEnv(['LDAP_TIMEOUT' => ' 120 '])->timeout);
        $this->assertSame(10, LdapConfig::fromArray(['timeout' => 10])->timeout);
        $this->assertNotNull(LdapConfig::fromArray(['timeout' => 0])->settingsError);
    }

    public function testRegressionABindDnWithoutPasswordIsRefused(): void
    {
        $config = $this->configFromEnv(['LDAP_BIND_DN' => 'CN=svc,DC=example,DC=com', 'LDAP_BIND_PASSWORD' => '', 'LDAP_BIND_PASSWORD_FILE' => '']);
        $this->assertSame(LdapSettings::BIND_PASSWORD_MISSING, $config->settingsError);
        $this->assertNull(LdapConfig::fromArray(['bindDn' => '', 'bindPassword' => ''])->settingsError, 'an anonymous bind is a setting of its own');
    }

    public function testThePasswordFileGivesThePasswordWithoutItsLastLineBreak(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ldap-pw');
        $this->assertIsString($file);
        try {
            file_put_contents($file, "Ab1\$HOME #x \r\n");
            $config = $this->configFromEnv(['LDAP_BIND_DN' => 'CN=svc,DC=example,DC=com', 'LDAP_BIND_PASSWORD' => '', 'LDAP_BIND_PASSWORD_FILE' => $file]);
            $this->assertSame('Ab1$HOME #x ', $config->bindPassword, 'no $ expanded, no # cut, the blank kept');
            $this->assertNull($config->settingsError);

            $twice = $this->configFromEnv(['LDAP_BIND_PASSWORD' => 'other', 'LDAP_BIND_PASSWORD_FILE' => $file]);
            $this->assertSame(LdapSettings::BIND_PASSWORD_TWICE, $twice->settingsError);
            $this->assertSame('', $twice->bindPassword);
        } finally {
            unlink($file);
        }
        $gone = $this->configFromEnv(['LDAP_BIND_PASSWORD' => '', 'LDAP_BIND_PASSWORD_FILE' => $file]);
        $this->assertSame(sprintf(LdapSettings::BIND_PASSWORD_FILE_UNREADABLE, $file), $gone->settingsError);
        $directory = $this->configFromEnv(['LDAP_BIND_PASSWORD' => '', 'LDAP_BIND_PASSWORD_FILE' => sys_get_temp_dir()]);
        $this->assertSame(sprintf(LdapSettings::BIND_PASSWORD_FILE_UNREADABLE, sys_get_temp_dir()), $directory->settingsError);
    }

    public function testARefusedValueIsShownCutAndEscaped(): void
    {
        $this->assertSame('a\\nb', LdapSettings::shown("a\nb"));
        $this->assertSame(60, mb_strlen(LdapSettings::shown(str_repeat('x', 100))));
        $this->assertSame('array', LdapSettings::shown([]));
    }

    public function testRegressionSeveralDomainControllersBecomeAListOfUris(): void
    {
        $config = $this->configFromEnv([
            'LDAP_HOST' => 'dc1.example.com dc2.example.com,dc3.example.com',
            'LDAP_ENCRYPTION' => 'ldaps',
            'LDAP_PORT' => '636',
        ]);
        $this->assertNull($config->settingsError);
        $this->assertSame('ldaps://dc1.example.com:636 ldaps://dc2.example.com:636 ldaps://dc3.example.com:636', $config->uri());
    }

    public function testAnUriKeepsItsPortAndMustFitTheEncryption(): void
    {
        $this->assertSame(
            ['uri' => 'ldaps://dc1.example.com:3269 ldaps://[2001:db8::1]:636', 'error' => null],
            LdapHosts::of('ldaps://dc1.example.com:3269 [2001:db8::1]', 'ldaps', 636),
        );
        $this->assertSame(['uri' => 'ldap://dc1.example.com:389', 'error' => null], LdapHosts::of('LDAP://dc1.example.com/', 'starttls', 389));
        $this->assertSame(
            ['uri' => '', 'error' => sprintf(LdapHosts::SCHEME_MISMATCH, 'ldap://dc1.example.com', 'ldaps')],
            LdapHosts::of('dc2.example.com ldap://dc1.example.com', 'ldaps', 636),
            'no entry goes without the TLS LDAP_ENCRYPTION asks for',
        );
        $this->assertSame(
            ['uri' => '', 'error' => sprintf(LdapHosts::SCHEME_MISMATCH, 'ldaps://dc1.example.com', 'starttls')],
            LdapHosts::of('ldaps://dc1.example.com', 'starttls', 389),
        );
        $this->assertSame(['uri' => '', 'error' => null], LdapHosts::of('  ', 'none', 389));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badHosts(): array
    {
        return [
            'port in host' => ['dc1.example.com:636'],
            'path' => ['ldaps://dc1.example.com/dc=x'],
            'other scheme' => ['https://dc1.example.com'],
            'control character' => ["dc1\x01.example.com"],
            'leading dot' => ['.example.com'],
        ];
    }

    #[DataProvider('badHosts')]
    public function testAnEntryThatIsNoHostIsRefused(string $host): void
    {
        $config = LdapConfig::fromArray(['host' => $host, 'encryption' => 'ldaps']);
        $this->assertSame(sprintf(LdapHosts::ENTRY_INVALID, LdapSettings::shown($host)), $config->settingsError);
        $this->assertSame('', $config->uri());
    }

    public function testWarningsNamePlainLdapUncheckedCertificatesAndAnonymousBinds(): void
    {
        $plain = LdapConfig::fromArray(['enabled' => true, 'encryption' => 'none']);
        $this->assertSame([LdapSettings::WARNING_PLAINTEXT, LdapSettings::WARNING_ANONYMOUS], LdapSettings::warningsOf($plain));
        $unchecked = LdapConfig::fromArray(['enabled' => true, 'encryption' => 'ldaps', 'verifyPeer' => 'false', 'bindDn' => 'cn=svc', 'bindPassword' => 'x']);
        $this->assertSame([LdapSettings::WARNING_NO_VERIFY], LdapSettings::warningsOf($unchecked));
        $good = LdapConfig::fromArray(['enabled' => true, 'encryption' => 'starttls', 'bindDn' => 'cn=svc', 'bindPassword' => 'x']);
        $this->assertSame([], LdapSettings::warningsOf($good));
        $this->assertSame([], LdapSettings::warningsOf(LdapConfig::fromArray(['encryption' => 'none'])), 'LDAP off: nothing to warn of');
    }

    public function testTheCaFileIsTaken(): void
    {
        $this->assertSame('/etc/ssl/ad/ca.pem', $this->configFromEnv(['LDAP_CA_CERT' => ' /etc/ssl/ad/ca.pem '])->caCert);
        $this->assertSame('', $this->configFromEnv(['LDAP_CA_CERT' => ''])->caCert);
    }

    /**
     * The texts libldap gave on the test bed (Samba 4.22 behind OpenSSL 3).
     */
    public function testRegressionTheReasonOfAFailureOnTheClientsSideIsKept(): void
    {
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server (error:0A000086:SSL routines::certificate verify failed"
            . ' (unable to get local issuer certificate)); hint: ' . LdapErrorText::HINT_CERTIFICATE,
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", 'error:0A000086:SSL routines::certificate verify failed (unable to get local issuer certificate)', 5),
        );
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server (TLS: hostname does not match name in peer certificate); hint: "
            . LdapErrorText::HINT_HOST_NAME,
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", 'TLS: hostname does not match name in peer certificate', 5),
        );
        $this->assertSame(
            'STARTTLS failed: Connect error (error:0A000086:SSL routines::certificate verify failed); hint: ' . LdapErrorText::HINT_CERTIFICATE,
            LdapErrorText::of('STARTTLS failed', -11, 'Connect error', "error:0A000086:SSL routines::certificate verify failed\n", 5),
        );
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server; hint: " . LdapErrorText::HINT_UNREACHABLE,
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", null, 5),
        );
        $this->assertSame(
            'Service account bind failed: Timed out; hint: ' . sprintf(LdapErrorText::HINT_TIMED_OUT, 7),
            LdapErrorText::of('Service account bind failed', -5, 'Timed out', '', 7),
        );
        $this->assertSame('X: Y (other reason)', LdapErrorText::of('X', -2, 'Y', 'other reason', 5));
    }

    /**
     * Regression (AD re-test F1): a connect or a TLS handshake that got no
     * answer within LDAP_TIMEOUT is `Can't contact LDAP server` without a
     * diagnostic message, as a closed port is; its hint said `no connection`.
     */
    public function testRegressionAConnectionThatWaitedLdapTimeoutTimedOut(): void
    {
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server; hint: " . sprintf(LdapErrorText::HINT_CONNECT_TIMED_OUT, 5),
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", null, 5, 5.02),
        );
        $this->assertStringStartsWith('timed out: ', LdapErrorText::HINT_CONNECT_TIMED_OUT);
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server; hint: " . sprintf(LdapErrorText::HINT_CONNECT_TIMED_OUT, 5),
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", null, 5, 4.95),
            'libldap ends its wait a little early',
        );
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server; hint: " . LdapErrorText::HINT_UNREACHABLE,
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", null, 5, 0.3),
            'a refused connection fails at once',
        );
        $this->assertSame(
            "Service account bind failed: Can't contact LDAP server (TLS: hostname does not match name in peer certificate); hint: "
            . LdapErrorText::HINT_HOST_NAME,
            LdapErrorText::of('Service account bind failed', -1, "Can't contact LDAP server", 'TLS: hostname does not match name in peer certificate', 5, 6.0),
            'the reason libldap names comes first',
        );
    }

    public function testADirectoryAnswerKeepsItsTextAndAnAdSubCodeItsReason(): void
    {
        $this->assertSame(
            'Service account bind failed: Invalid credentials (account locked out (AD data 775))',
            LdapErrorText::of('Service account bind failed', 49, 'Invalid credentials', '80090308: LdapErr: DSID-0C09044E, comment: AcceptSecurityContext error, data 775, v4f7c', 5),
        );
        $this->assertSame('User search failed: No such object', LdapErrorText::of('User search failed', 32, 'No such object', '0000208D: NameErr', 5));
        $this->assertSame('Service account bind failed: Invalid credentials', LdapErrorText::of('Service account bind failed', 49, 'Invalid credentials', null, 5));
    }
}
