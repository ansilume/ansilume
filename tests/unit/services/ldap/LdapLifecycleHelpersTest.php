<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\AdAccountState;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapEntry;
use app\services\ldap\LdapUidFilter;
use PHPUnit\Framework\TestCase;

/**
 * The helpers of the lifecycle fixes of the AD campaign.
 *
 * Regression (LC-01, LC-02): an account Active Directory disabled
 * (userAccountControl 514) or let expire (accountExpires in the past) stayed
 * active in Ansilume: nothing read either attribute. AdAccountState reads
 * them.
 *
 * Regression (LC-04): ldap/sync looked every account up by its Ansilume
 * username, so a user renamed in the directory was disabled. LdapUidFilter
 * builds the filter that finds the entry by the stored LDAP UID.
 *
 * Regression (LC-05): a wrong base DN disabled every LDAP account; the
 * limit LDAP_SYNC_MAX_MISSING_PERCENT stops such a run, read by LdapConfig.
 */
final class LdapLifecycleHelpersTest extends TestCase
{
    /** 2026-12-19 00:00:00 UTC. */
    private const NOW = 1797638400;

    /**
     * @param array<string, string> $attributes
     */
    private function entry(array $attributes): LdapEntry
    {
        $normalised = [];
        foreach ($attributes as $name => $value) {
            $normalised[strtolower($name)] = [$value];
        }
        return new LdapEntry('cn=x,dc=test', $normalised);
    }

    private function fileTimeOf(int $unix): string
    {
        return (string)(($unix + AdAccountState::FILETIME_UNIX_OFFSET) * AdAccountState::FILETIME_PER_SECOND);
    }

    public function testAnAccountWithTheDisableBitIsDisabled(): void
    {
        foreach (['514', '2', '66050', '-2147483134'] as $uac) {
            $this->assertSame(AdAccountState::DISABLED, AdAccountState::refusalOf($this->entry(['userAccountControl' => $uac]), self::NOW), $uac);
        }
    }

    public function testAnEnabledAccountIsNeitherDisabledNorExpired(): void
    {
        foreach (['512', '66048', '0', '544', 'abc', '', '1e3', '99999999999999'] as $uac) {
            $this->assertNull(AdAccountState::refusalOf($this->entry(['userAccountControl' => $uac]), self::NOW), $uac);
        }
        $this->assertNull(AdAccountState::refusalOf($this->entry([]), self::NOW), 'OpenLDAP has neither attribute');
    }

    public function testAnAccountWhoseExpiryHasPassedIsExpired(): void
    {
        foreach ([self::NOW, self::NOW - 1, self::NOW - 86400 * 365] as $when) {
            $entry = $this->entry(['userAccountControl' => '512', 'accountExpires' => $this->fileTimeOf($when)]);
            $this->assertSame(AdAccountState::EXPIRED, AdAccountState::refusalOf($entry, self::NOW), (string)$when);
        }
    }

    public function testAnAccountThatNeverExpiresOrExpiresLaterIsNotExpired(): void
    {
        foreach (['0', AdAccountState::NEVER_EXPIRES, $this->fileTimeOf(self::NOW + 1), '99999999999999999999', 'never', '-5'] as $value) {
            $entry = $this->entry(['userAccountControl' => '512', 'accountExpires' => $value]);
            $this->assertNull(AdAccountState::refusalOf($entry, self::NOW), $value);
        }
    }

    public function testDisabledComesBeforeExpired(): void
    {
        $entry = $this->entry(['userAccountControl' => '514', 'accountExpires' => $this->fileTimeOf(self::NOW - 10)]);
        $this->assertSame(AdAccountState::DISABLED, AdAccountState::refusalOf($entry, self::NOW));
    }

    public function testTheFilterOfABinaryUidEscapesEveryByte(): void
    {
        $config = LdapConfig::fromArray(['attrUid' => 'objectGUID']);
        $guid = '26B796DD94F1B84CA7F6C8E2B3A1D4E5';
        $this->assertTrue(LdapUidFilter::isSearchable($config, $guid));
        $this->assertSame(
            '(objectGUID=\26\b7\96\dd\94\f1\b8\4c\a7\f6\c8\e2\b3\a1\d4\e5)',
            LdapUidFilter::of($config, $guid)
        );
    }

    public function testABinaryUidThatIsNoHexadecimalIsNotSearched(): void
    {
        $config = LdapConfig::fromArray(['attrUid' => 'objectGUID']);
        foreach (['', 'abc', 'dd94f1b8-4ca7', 'zz', '*)(uid=*'] as $uid) {
            $this->assertFalse(LdapUidFilter::isSearchable($config, $uid), $uid);
        }
    }

    public function testTheFilterOfATextUidEscapesTheFilterCharacters(): void
    {
        $config = LdapConfig::fromArray(['attrUid' => 'entryUUID']);
        $this->assertTrue(LdapUidFilter::isSearchable($config, 'x'));
        $this->assertFalse(LdapUidFilter::isSearchable($config, ''));
        $this->assertSame('(entryUUID=4a7b-11)', LdapUidFilter::of($config, '4a7b-11'));
        $this->assertSame('(entryUUID=\2a\29\28uid=\2a\5c\00)', LdapUidFilter::of($config, "*)(uid=*\\\0"));
    }

    public function testTheLimitOfMissingAccountsDefaultsTo20Percent(): void
    {
        $this->assertSame(20, LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT);
        $this->assertSame(20, LdapConfig::fromArray([])->syncMaxMissingPercent);
        foreach (['', 'abc', '101', '-1', '12.5', '1e1', 1000, null, true] as $value) {
            $this->assertSame(20, LdapConfig::fromArray(['syncMaxMissingPercent' => $value])->syncMaxMissingPercent, var_export($value, true));
        }
        foreach (['0' => 0, '5' => 5, ' 35 ' => 35, '100' => 100] as $value => $expected) {
            $this->assertSame($expected, LdapConfig::fromArray(['syncMaxMissingPercent' => (string)$value])->syncMaxMissingPercent);
        }
        $this->assertSame(50, LdapConfig::fromArray(['syncMaxMissingPercent' => 50])->syncMaxMissingPercent);
    }
}
