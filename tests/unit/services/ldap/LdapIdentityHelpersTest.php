<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\AdBindRefusal;
use app\services\ldap\LdapAccountMatch;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapEntry;
use app\services\ldap\LdapException;
use app\services\ldap\LdapFilterTemplate;
use app\services\ldap\LdapGuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The small rules behind the identity fixes of the AD campaign: how a
 * filter takes the username (ID-05), which reason an AD sub-code names
 * (ID-15..19), how a GUID in its string form is stored (ID-25), which
 * entry is a computer (ID-28) and which usernames are one (ID-12).
 */
final class LdapIdentityHelpersTest extends TestCase
{
    public function testAFilterTakesTheValueForEveryPlaceholder(): void
    {
        $this->assertSame(
            '(|(sAMAccountName=jdoe)(userPrincipalName=jdoe)(cn=jdoe))',
            LdapFilterTemplate::fill('F', '(|(sAMAccountName=%s)(userPrincipalName=%1$s)(cn=%s))', 'jdoe'),
        );
        $this->assertSame('(&(uid=a\\2a)(note=100%))', LdapFilterTemplate::fill('F', '(&(uid=%s)(note=100%%))', 'a\\2a'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidFilters(): array
    {
        return [
            'no placeholder' => ['(uid=jdoe)', LdapFilterTemplate::NO_PLACEHOLDER],
            'an unquoted %1$s after Compose' => ['(uid=%1)', sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, '%1')],
            'a %d' => ['(uid=%d)', sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, '%d')],
            'a % at the end' => ['(uid=%s)%', sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, '%')],
            'a %2$s' => ['(uid=%2$s)', sprintf(LdapFilterTemplate::UNKNOWN_SEQUENCE, '%2')],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function testAnInvalidFilterIsRefusedWithWhy(string $filter, string $why): void
    {
        $this->assertSame(sprintf(LdapFilterTemplate::INVALID, 'LDAP_USER_FILTER', $why), LdapFilterTemplate::problemOf('LDAP_USER_FILTER', $filter));
        $this->expectException(LdapException::class);
        LdapFilterTemplate::fill('LDAP_USER_FILTER', $filter, 'jdoe');
    }

    public function testTheConfigNamesTheFilterThatIsInvalid(): void
    {
        $this->assertNull(LdapConfig::fromArray([])->filterProblem());
        $this->assertSame(
            sprintf(LdapFilterTemplate::INVALID, 'LDAP_GROUP_FILTER', LdapFilterTemplate::NO_PLACEHOLDER),
            LdapConfig::fromArray(['groupFilter' => '(objectClass=group)'])->filterProblem(),
        );
    }

    public function testRegressionTheDefaultUserFilterFindsPeopleOnly(): void
    {
        $this->assertSame('(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))', LdapConfig::fromArray([])->userFilter);
    }

    public function testTheReasonOfAnAdSubCode(): void
    {
        $this->assertSame(AdBindRefusal::MUST_CHANGE_PASSWORD, AdBindRefusal::fromDiagnostic('80090308: LdapErr: DSID-0C09041C, comment: AcceptSecurityContext error, data 773, v4f7c'));
        $this->assertSame(AdBindRefusal::INVALID_CREDENTIALS, AdBindRefusal::fromDiagnostic('comment: AcceptSecurityContext error, data 52E, v4563'));
        // Regression (AD critic N5): 52f and every sub-code this class does
        // not know read as invalid credentials.
        $this->assertSame(AdBindRefusal::ACCOUNT_RESTRICTION, AdBindRefusal::fromDiagnostic('comment: AcceptSecurityContext error, data 52f, v4563'));
        $this->assertSame('refused by Active Directory (AD data 999)', AdBindRefusal::fromDiagnostic('comment: AcceptSecurityContext error, data 999, v1'), 'A sub-code nobody knows is kept.');
        $this->assertSame(sprintf(AdBindRefusal::UNKNOWN, '52a'), AdBindRefusal::fromDiagnostic('comment: AcceptSecurityContext error, data 52A, v1'), 'in lower case');
        $this->assertTrue(AdBindRefusal::isReason(sprintf(AdBindRefusal::UNKNOWN, '999')));
        $this->assertFalse(AdBindRefusal::isReason(sprintf(AdBindRefusal::UNKNOWN, '999') . ' and more'));
        $this->assertFalse(AdBindRefusal::isReason(sprintf(AdBindRefusal::UNKNOWN, 'xyz')));
        $this->assertNull(AdBindRefusal::fromDiagnostic('Invalid credentials'), 'Another directory.');
        $this->assertNull(AdBindRefusal::fromDiagnostic(null));
        $this->assertTrue(AdBindRefusal::isReason(AdBindRefusal::ACCOUNT_LOCKED));
        $this->assertFalse(AdBindRefusal::isReason('User bind failed: Invalid credentials'));
        $this->assertFalse(AdBindRefusal::isReason(null));
    }

    public function testAGuidInItsStringFormIsStoredAsTheDirectorySendsIt(): void
    {
        $this->assertSame('5b74be845633eb43925df7968b9ec0f6', LdapGuid::toStoredForm('84be745b-3356-43eb-925d-f7968b9ec0f6'));
        $this->assertSame('5b74be845633eb43925df7968b9ec0f6', LdapGuid::toStoredForm('{84BE745B-3356-43EB-925D-F7968B9EC0F6}'));
        $this->assertSame('5b74be845633eb43925df7968b9ec0f6', LdapGuid::toStoredForm('5b74be845633eb43925df7968b9ec0f6'), 'The stored form stays.');
        $this->assertSame('uid=jdoe,dc=test', LdapGuid::toStoredForm('uid=jdoe,dc=test'));
    }

    public function testAnEnteredGuidIsConvertedOnlyWhileTheUidAttributeIsBinary(): void
    {
        $guid = '84be745b-3356-43eb-925d-f7968b9ec0f6';
        $this->assertSame('5b74be845633eb43925df7968b9ec0f6', LdapGuid::asEntered($guid, LdapConfig::fromArray([])));
        $this->assertSame($guid, LdapGuid::asEntered($guid, LdapConfig::fromArray(['attrUid' => 'entryUUID'])), 'entryUUID is text.');
    }

    public function testAComputerEntryIsToldFromAPerson(): void
    {
        $this->assertTrue((new LdapEntry('cn=pc', ['objectclass' => ['top', 'person', 'user', 'Computer']]))->isComputer());
        $this->assertTrue((new LdapEntry('cn=pc', ['samaccounttype' => ['805306369']]))->isComputer());
        $this->assertFalse((new LdapEntry('cn=jdoe', ['objectclass' => ['top', 'person', 'user'], 'samaccounttype' => ['805306368']]))->isComputer());
        $this->assertFalse((new LdapEntry('uid=jdoe', []))->isComputer());
    }

    public function testUsernamesAreTheSameButForTheirCaseOnly(): void
    {
        $this->assertTrue(LdapAccountMatch::sameName('JDoe', 'jdoe'));
        $this->assertTrue(LdapAccountMatch::sameName('JÜRGEN', 'jürgen'));
        $this->assertFalse(LdapAccountMatch::sameName('jurgen', 'jürgen'));
        $this->assertFalse(LdapAccountMatch::sameName('strauss', 'strauß'));
        $this->assertFalse(LdapAccountMatch::sameName('admin ', 'admin'));
    }
}
