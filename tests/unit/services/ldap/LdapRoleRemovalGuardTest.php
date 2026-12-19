<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

use app\services\ldap\LdapConfig;
use app\services\ldap\LdapConsoleLines;
use app\services\ldap\LdapRoleRemovalGuard;
use PHPUnit\Framework\TestCase;

/**
 * The limit of ldap/sync's guard against mass role removal and its
 * setting, LDAP_SYNC_MAX_ROLE_REMOVAL_PERCENT (critic N2 of the AD
 * campaign); LdapSyncRoleGuardTest runs the guard through ldap/sync.
 */
final class LdapRoleRemovalGuardTest extends TestCase
{
    public function testARoleIsRefusedWhenMoreThanTheLimitOfItsHoldersLoseIt(): void
    {
        $counts = [
            'admin' => ['holders' => 3, 'revoked' => 2],
            'operator' => ['holders' => 4, 'revoked' => 2],
            'viewer' => ['holders' => 40, 'revoked' => 1],
            'auditor' => ['holders' => 1, 'revoked' => 1],
        ];

        $this->assertSame(['admin' => ['holders' => 3, 'revoked' => 2]], LdapRoleRemovalGuard::refused($counts, 50), '2 of 4 is 50 %, no more; 1 is below GUARD_MIN');
        $this->assertSame([], LdapRoleRemovalGuard::refused($counts, 100));
        $this->assertSame(['admin', 'operator'], array_keys(LdapRoleRemovalGuard::refused($counts, 0)));
    }

    public function testTheRefusalNamesEveryRoleAndTheLimit(): void
    {
        $refusal = LdapRoleRemovalGuard::refusalOf([
            'admin' => ['holders' => 3, 'revoked' => 3],
            'operator' => ['holders' => 5, 'revoked' => 4],
        ], 50);

        $this->assertSame(sprintf(
            LdapRoleRemovalGuard::REFUSED,
            'the role "admin" from 3 of 3 LDAP account(s), the role "operator" from 4 of 5 LDAP account(s)',
            50
        ), $refusal);
        $this->assertNull(LdapRoleRemovalGuard::refusalOf([], 50));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function settings(): array
    {
        return [
            'unset' => [null, LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT],
            'empty' => ['', LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT],
            'zero' => ['0', 0],
            'a whole number' => [' 30 ', 30],
            'one hundred' => ['100', 100],
            'more than 100' => ['101', LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT],
            'a fraction' => ['12.5', LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT],
            'a word' => ['half', LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT],
            'an integer' => [70, 70],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('settings')]
    public function testTheSettingIsAWholeNumberFromZeroToOneHundred(mixed $value, int $expected): void
    {
        $this->assertSame($expected, LdapConfig::fromArray(['syncMaxRoleRemovalPercent' => $value])->syncMaxRoleRemovalPercent);
    }

    public function testTheMissingLimitKeepsItsOwnDefault(): void
    {
        $config = LdapConfig::fromArray(['syncMaxMissingPercent' => 'x', 'syncMaxRoleRemovalPercent' => 'x']);

        $this->assertSame(LdapConfig::DEFAULT_SYNC_MAX_MISSING_PERCENT, $config->syncMaxMissingPercent);
        $this->assertSame(LdapConfig::DEFAULT_SYNC_MAX_ROLE_REMOVAL_PERCENT, $config->syncMaxRoleRemovalPercent);
    }

    public function testTheRoleMappingLineOfTestConnection(): void
    {
        $this->assertSame('INVALID', LdapConsoleLines::roleMapping(0, 'LDAP_ROLE_MAPPING is invalid: x', null));
        $this->assertSame('3 group(s)', LdapConsoleLines::roleMapping(3, null, null));
        $this->assertSame('3 group(s)', LdapConsoleLines::roleMapping(3, null, []));
        $missing = [['key' => 'A', 'role' => 'admin', 'reason' => 'r']];
        $this->assertSame(sprintf(LdapConsoleLines::ROLE_MAPPING_NOT_FOUND, 3, 1), LdapConsoleLines::roleMapping(3, null, $missing));
    }
}
