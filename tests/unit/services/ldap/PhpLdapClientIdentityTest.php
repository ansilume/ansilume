<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\AdBindRefusal;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapFilterTemplate;
use app\services\ldap\LdapLookupResult;
use app\services\ldap\LdapService;
use app\services\ldap\PhpLdapClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The production client (PHP's ldap extension, libldap) against a fake
 * directory server ({@see FakeLdapServer}): what the sign-ins of the AD
 * campaign's identity findings ran into.
 *
 * - ID-05: two `%s` in LDAP_USER_FILTER (sAMAccountName or
 *   userPrincipalName) threw an ArgumentCountError, `%1` (what Compose left
 *   of an unquoted `%1$s`) a ValueError: every directory sign-in answered
 *   HTTP 500 and ldap/sync stopped at the first user.
 * - ID-09: a NUL byte in the password made ldap_bind() throw a ValueError:
 *   HTTP 500, no ldap.login.failed.
 * - ID-15..19: a disabled, locked, expired or must-change-password account
 *   was recorded as invalid credentials; AD's sub-code was never read.
 * - ID-28: a computer account found by the user filter signed in.
 */
final class PhpLdapClientIdentityTest extends TestCase
{
    private const USER_DN = 'uid=jdoe,dc=test';

    private ?FakeLdapServer $server = null;

    /** @var array<string, mixed> */
    private array $originalLdapParams = [];

    protected function setUp(): void
    {
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : [];
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        \Yii::$app->params['ldap'] = $this->originalLdapParams;
    }

    /**
     * @param array{binds?: list<int|array{code: int, message: string}>, searches?: list<array{code?: int, message?: string, entries?: list<array{dn: string, attrs: array<string, list<string>>}>}>} $script
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function directory(array $script, array $overrides = []): array
    {
        $this->server = FakeLdapServer::start($script);
        return $overrides + [
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => $this->server->port,
            'timeout' => 3,
            'baseDn' => 'dc=test',
            'userFilter' => '(uid=%s)',
            'groupFilter' => '(member=%s)',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
        ];
    }

    /**
     * @param array{binds?: list<int|array{code: int, message: string}>, searches?: list<array{code?: int, message?: string, entries?: list<array{dn: string, attrs: array<string, list<string>>}>}>} $script
     * @param array<string, mixed> $overrides
     */
    private function service(array $script, array $overrides = []): LdapService
    {
        \Yii::$app->params['ldap'] = $this->directory($script, $overrides);
        $service = new LdapService();
        $service->client = ['class' => PhpLdapClient::class];
        return $service;
    }

    /**
     * @param array<string, list<string>> $extra
     * @return array{dn: string, attrs: array<string, list<string>>}
     */
    private function jdoe(array $extra = []): array
    {
        return ['dn' => self::USER_DN, 'attrs' => $extra + ['uid' => ['jdoe'], 'mail' => ['jdoe@example.com'], 'entryUUID' => ['guid-jdoe']]];
    }

    // ── ID-05 ─────────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string}>
     */
    public static function filtersOfSeveralPlaceholders(): array
    {
        return [
            'two %s' => ['(&(objectClass=user)(|(sAMAccountName=%s)(userPrincipalName=%s)))'],
            'two %1$s' => ['(&(objectClass=user)(|(sAMAccountName=%1$s)(userPrincipalName=%1$s)))'],
        ];
    }

    #[DataProvider('filtersOfSeveralPlaceholders')]
    public function testRegressionAUserFilterThatNamesTheUsernameTwiceSignsIn(string $filter): void
    {
        $service = $this->service(['searches' => [['entries' => [$this->jdoe()]], ['entries' => []]]], ['userFilter' => $filter]);

        $result = $service->authenticate('jdoe', 'right');

        $this->assertNotNull($result, (string)$service->getLastError());
        $this->assertSame(self::USER_DN, $result->dn);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidFilters(): array
    {
        return [
            'what Compose leaves of an unquoted %1$s' => ['(&(objectClass=user)(|(sAMAccountName=%1)(userPrincipalName=%1)))', '%1'],
            '%d' => ['(uid=%d)', '%d'],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function testRegressionAnInvalidUserFilterRefusesTheSignInWithItsReason(string $filter, string $sequence): void
    {
        $service = $this->service(['searches' => []], ['userFilter' => $filter]);
        $reason = sprintf(LdapFilterTemplate::INVALID, LdapConfig::USER_FILTER_SETTING, sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, $sequence));

        $this->assertNull($service->authenticate('jdoe', 'right'));
        $this->assertSame($reason, $service->getLastError());

        $lookup = $service->lookup('jdoe');
        $this->assertSame(LdapLookupResult::SEARCH_FAILED, $lookup->outcome, 'ldap/sync changes nothing then.');
        $this->assertSame($reason, $lookup->error);
    }

    public function testRegressionTheConnectionTestReportsAnInvalidFilter(): void
    {
        $service = $this->service([], ['groupFilter' => '(member=%)']);

        $diagnostic = $service->diagnose();

        $this->assertTrue($diagnostic['service_bind']);
        $this->assertSame(
            sprintf(LdapFilterTemplate::INVALID, LdapConfig::GROUP_FILTER_SETTING, sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, '%)')),
            $diagnostic['error'],
        );
    }

    public function testAnInvalidGroupFilterIsAFailedGroupSearch(): void
    {
        $client = new PhpLdapClient(LdapConfig::fromArray($this->directory([], ['groupFilter' => '(member=%1)'])));

        $this->assertSame([], $client->findUserGroups(self::USER_DN));
        $this->assertSame(
            sprintf(LdapFilterTemplate::INVALID, LdapConfig::GROUP_FILTER_SETTING, sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, '%1')),
            $client->getLastError(),
        );
    }

    // ── ID-09 ─────────────────────────────────────────────────────────────────

    public function testRegressionANulByteInThePasswordIsARefusedBindNotAnError(): void
    {
        $service = $this->service(['searches' => [['entries' => [$this->jdoe()]]]]);

        $this->assertNull($service->authenticate('jdoe', "right\0junk"));
        $this->assertSame(PhpLdapClient::NUL_BYTE_REFUSED, $service->getLastError());
    }

    public function testANulByteInTheConfiguredServiceAccountIsARefusedBind(): void
    {
        $client = new PhpLdapClient(LdapConfig::fromArray($this->directory([], ['bindDn' => "cn=svc\0,dc=test", 'bindPassword' => 'pw'])));

        $this->assertFalse($client->bindServiceAccount());
        $this->assertSame(PhpLdapClient::SERVICE_NUL_BYTE_REFUSED, $client->getLastError());
    }

    // ── ID-15..19 ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function adSubCodes(): array
    {
        $rows = [];
        foreach (AdBindRefusal::REASONS as $code => $reason) {
            $rows["data {$code}"] = [(string)$code, $reason];
        }
        return $rows;
    }

    #[DataProvider('adSubCodes')]
    public function testRegressionTheReasonOfActiveDirectorysSubCodeIsKept(string $code, string $reason): void
    {
        $message = '80090308: LdapErr: DSID-0C09044E, comment: AcceptSecurityContext error, data ' . $code . ', v4563';
        $service = $this->service([
            'binds' => [0, ['code' => 49, 'message' => $message]],
            'searches' => [['entries' => [$this->jdoe()]]],
        ]);

        $this->assertNull($service->authenticate('jdoe', 'right'));

        $this->assertSame(sprintf(LdapService::USER_BIND_FAILED, $reason), $service->getLastError());
        $this->assertStringNotContainsString('DSID', (string)$service->getLastError(), 'The diagnostic text is never kept.');
    }

    /**
     * Regression (AD critic N5): a sub-code Ansilume does not know was
     * recorded as invalid credentials; it is kept.
     */
    public function testRegressionAnUnknownSubCodeIsKept(): void
    {
        $service = $this->service([
            'binds' => [0, ['code' => 49, 'message' => '80090308: LdapErr: DSID-0C09044E, comment: AcceptSecurityContext error, data 5a1, v4563']],
            'searches' => [['entries' => [$this->jdoe()]]],
        ]);

        $this->assertNull($service->authenticate('jdoe', 'right'));

        $this->assertSame(sprintf(LdapService::USER_BIND_FAILED, sprintf(AdBindRefusal::UNKNOWN, '5a1')), $service->getLastError());
    }

    public function testARefusalWithoutASubCodeIsInvalidCredentials(): void
    {
        $service = $this->service([
            'binds' => [0, ['code' => 49, 'message' => 'invalid password for uid=jdoe']],
            'searches' => [['entries' => [$this->jdoe()]]],
        ]);

        $this->assertNull($service->authenticate('jdoe', 'wrong'));

        $this->assertSame('User bind failed (invalid credentials).', $service->getLastError());
    }

    // ── ID-28 ─────────────────────────────────────────────────────────────────

    public function testRegressionAComputerAccountIsRefusedBeforeItsBind(): void
    {
        $service = $this->service([
            // A second bind would be the computer's: none is scripted to pass.
            'binds' => [0, 49],
            'searches' => [['entries' => [$this->jdoe(['objectClass' => ['top', 'person', 'organizationalPerson', 'user', 'computer']])]]],
        ]);

        $this->assertNull($service->authenticate('jdoe$', 'right'));
        $this->assertSame(LdapService::COMPUTER_ACCOUNT, $service->getLastError());
    }

    public function testALookupOfAComputerAccountAnswersItAsNoUser(): void
    {
        $service = $this->service(['searches' => [['entries' => [$this->jdoe(['sAMAccountType' => ['805306369']])]]]]);

        $lookup = $service->lookup('jdoe$');

        $this->assertSame(LdapLookupResult::MISSING, $lookup->outcome, 'ldap/sync disables its account.');
        $this->assertSame(LdapService::COMPUTER_ACCOUNT, $service->getLastError(), 'ldap/test-user says why.');
    }
}
