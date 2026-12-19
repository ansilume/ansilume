<?php

declare(strict_types=1);

namespace app\tests\integration\services\ldap;

use app\models\AuditLog;
use app\models\User;
use app\services\ldap\LdapAuthResult;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapEmailChoice;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;

/**
 * regression (AD campaign ID-21, ID-22, ID-23): a directory user signs in
 * whatever their email address.
 *
 * Up to 2.18.0 the save of the account failed when the directory's mail was
 * that of another Ansilume account (the local admin's, as the admin who
 * installed Ansilume often gave it their own), not an address the email
 * rule takes (non-ASCII), or missing while the username had a space or an
 * umlaut (the fallback `<username>@ldap.local` was no address then). The
 * sign-in was refused, an existing account was locked out as soon as its
 * directory mail changed so, and the audit reason said auto-provisioning
 * was disabled.
 */
final class LdapDirectoryEmailTest extends DbTestCase
{
    private LdapUserProvisioner $provisioner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provisioner = new LdapUserProvisioner();
    }

    private function provision(string $username, string $email, string $uid): ?User
    {
        return $this->provisioner->provisionOrUpdate(
            new LdapAuthResult('CN=' . $username . ',DC=test', $uid, $username, $email, $username, [], []),
            LdapConfig::fromArray(['enabled' => true, 'host' => 'fake', 'baseDn' => 'dc=test', 'autoProvision' => true]),
        );
    }

    public function testRegressionANewUserWhoseMailIsThatOfALocalAccountGetsAnAddressOfTheirOwn(): void
    {
        $local = $this->createUser('mail-owner');

        $user = $this->provision('mail-u4', (string)$local->email, 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1');

        $this->assertNotNull($user, (string)$this->provisioner->getLastRefusal());
        $this->assertSame('mail-u4@' . LdapEmailChoice::FALLBACK_DOMAIN, $user->email);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function unusableAddresses(): array
    {
        return [
            'no mail, a space in the name' => ['mail u5', '', 'mail-u5@ldap.local'],
            'no mail, an umlaut in the name' => ['mail-jörg', '', 'mail-j-rg@ldap.local'],
            'a non-ASCII mail' => ['mail-u6', 'mail-möller@ad.example.test', 'mail-u6@ldap.local'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableAddresses')]
    public function testRegressionANewUserWithoutAUsableMailSignsInWithAnAddressOfTheLocalDomain(string $username, string $mail, string $address): void
    {
        $user = $this->provision($username, $mail, 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2');

        $this->assertNotNull($user, (string)$this->provisioner->getLastRefusal());
        $this->assertSame($address, $user->email);
        $this->assertSame($username, $user->username);
    }

    public function testTwoNewUsersOfOneFallbackAddressGetOneEachAddress(): void
    {
        $first = $this->provision('mail dup', '', 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3');
        $second = $this->provision('mail-dup', '', 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4');

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame('mail-dup@ldap.local', $first->email);
        $this->assertSame('mail-dup-' . substr(hash('sha256', 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4'), 0, 12) . '@ldap.local', $second->email);
    }

    public function testRegressionAnExistingUserWhoseDirectoryMailBecomesATakenAddressStillSignsInAndKeepsTheirs(): void
    {
        $local = $this->createUser('mail-admin');
        $user = $this->provision('mail-u1', 'mail-u1@ad.example.test', 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5');
        $this->assertNotNull($user);
        $since = (int)AuditLog::find()->max('id');

        $again = $this->provision('mail-u1', (string)$local->email, 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5');

        $this->assertNotNull($again, (string)$this->provisioner->getLastRefusal());
        $this->assertSame('mail-u1@ad.example.test', $again->email);
        $synced = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_USER_SYNCED, 'object_id' => $user->id])->andWhere(['>', 'id', $since])->one();
        $this->assertInstanceOf(AuditLog::class, $synced);
        $this->assertSame(LdapEmailChoice::TAKEN, json_decode((string)$synced->metadata, true)['email_refused'] ?? null);
    }

    public function testAnExistingUserWhoseDirectoryMailIsNoAddressKeepsTheirs(): void
    {
        $user = $this->provision('mail-u7', 'mail-u7@ad.example.test', 'f6f6f6f6f6f6f6f6f6f6f6f6f6f6f6f6');
        $this->assertNotNull($user);

        $again = $this->provision('mail-u7', 'mail-möller@ad.example.test', 'f6f6f6f6f6f6f6f6f6f6f6f6f6f6f6f6');

        $this->assertNotNull($again);
        $this->assertSame('mail-u7@ad.example.test', $again->email);
    }

    public function testAnExistingUserTakesTheirNewDirectoryMail(): void
    {
        $user = $this->provision('mail-u8', 'mail-u8@ad.example.test', '0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a');
        $this->assertNotNull($user);

        $again = $this->provision('mail-u8', 'mail-u8.new@ad.example.test', '0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a');

        $this->assertNotNull($again);
        $this->assertSame('mail-u8.new@ad.example.test', $again->email);
    }

    public function testASaveTheRulesRefuseNamesTheAttributesNotTheValues(): void
    {
        $long = 'mail-' . str_repeat('x', 70);

        $this->assertNull($this->provision($long, '', '1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b'));

        $this->assertSame(sprintf(LdapUserProvisioner::SAVE_REFUSED, 'username'), $this->provisioner->getLastRefusal());
    }

    public function testRefusalOfAnAddressSaysWhy(): void
    {
        $local = $this->createUser('mail-refusal');

        $this->assertSame(LdapEmailChoice::TAKEN, LdapEmailChoice::refusalOf((string)$local->email, null));
        $this->assertNull(LdapEmailChoice::refusalOf((string)$local->email, (int)$local->id), 'Its own address is no refusal.');
        $this->assertSame(LdapEmailChoice::INVALID, LdapEmailChoice::refusalOf('not an address', null));
        $this->assertSame(LdapEmailChoice::INVALID, LdapEmailChoice::refusalOf(str_repeat('a', 250) . '@example.test', null));
        $this->assertNull(LdapEmailChoice::refusalOf('free@example.test', null));
    }

    public function testAUsernameOfNoLetterOrDigitGetsTheAddressOfUser(): void
    {
        $user = $this->provision('---', '', '2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c');

        $this->assertNotNull($user);
        $this->assertSame('user@ldap.local', $user->email);
    }
}
