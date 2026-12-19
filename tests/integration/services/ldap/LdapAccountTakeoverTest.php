<?php

declare(strict_types=1);

namespace app\tests\integration\services\ldap;

use app\models\AuditLog;
use app\models\User;
use app\services\ldap\LdapAuthResult;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;

/**
 * regression (AD campaign ID-12, ID-25, LC-06): a directory entry never
 * takes over the Ansilume account of another directory entry.
 *
 * Up to 2.18.0 LdapUserProvisioner::resolveUser() fell back from the UID to
 * the username for any LDAP account, whatever UID it named, and compared the
 * username under the column's collation (utf8mb4_unicode_ci), where `jurgen`
 * and `jürgen`, `strauss` and `strauß` are one value. Two Active Directory
 * people, or a deleted user and a new one created under the same name,
 * shared one account: its teams, API tokens, schedules and notification
 * templates, each sign-in writing its own UID, DN and email into it, and the
 * change of the UID was not audited. A pre-created UID in AD's GUID string
 * form never matched, so the sign-in replaced it.
 */
final class LdapAccountTakeoverTest extends DbTestCase
{
    private LdapUserProvisioner $provisioner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provisioner = new LdapUserProvisioner();
    }

    private function config(): LdapConfig
    {
        return LdapConfig::fromArray(['enabled' => true, 'host' => 'fake', 'baseDn' => 'dc=test', 'autoProvision' => true]);
    }

    private function entry(string $username, string $uid, string $email = ''): LdapAuthResult
    {
        return new LdapAuthResult(
            dn: 'CN=' . $username . ',OU=Ansilume,DC=test',
            uid: $uid,
            username: $username,
            email: $email,
            displayName: $username,
            groups: [],
            roles: [],
        );
    }

    /**
     * The first person signs in: an account of their own.
     */
    private function signIn(LdapAuthResult $entry): ?User
    {
        return $this->provisioner->provisionOrUpdate($entry, $this->config());
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function lookalikeNames(): array
    {
        return [
            'an accent' => ['takeover-jurgen', 'takeover-jürgen'],
            'ß and ss' => ['takeover-strauss', 'takeover-strauß'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lookalikeNames')]
    public function testRegressionANameTheCollationHoldsForTheSameIsNotTheSameAccount(string $first, string $second): void
    {
        $owner = $this->signIn($this->entry($first, 'aa11aa11aa11aa11aa11aa11aa11aa11', $first . '@example.test'));
        $this->assertNotNull($owner);

        $this->assertNull($this->provisioner->resolveUser($this->entry($second, 'bb22bb22bb22bb22bb22bb22bb22bb22')));
        $other = $this->signIn($this->entry($second, 'bb22bb22bb22bb22bb22bb22bb22bb22', 'second@example.test'));

        // MariaDB's unique index holds the two names for one, so the second
        // person gets no account of their own; they never get the first's.
        $this->assertNull($other);
        $this->assertSame(LdapUserProvisioner::USERNAME_TAKEN, $this->provisioner->getLastRefusal());
        $owner->refresh();
        $this->assertSame('aa11aa11aa11aa11aa11aa11aa11aa11', $owner->ldap_uid, 'The account keeps its UID.');
        $this->assertSame($first . '@example.test', $owner->email, 'The account keeps its email.');
        $this->assertSame('CN=' . $first . ',OU=Ansilume,DC=test', $owner->ldap_dn, 'The account keeps its DN.');
    }

    public function testRegressionARecreatedDirectoryUserDoesNotTakeOverTheAccountOfTheDeletedOne(): void
    {
        $owner = $this->signIn($this->entry('takeover-jsmith', 'cc33cc33cc33cc33cc33cc33cc33cc33', 'old@example.test'));
        $this->assertNotNull($owner);
        $since = $this->lastAuditId();

        $recreated = $this->entry('takeover-jsmith', 'dd44dd44dd44dd44dd44dd44dd44dd44', 'new@example.test');
        $this->assertNull($this->provisioner->resolveUser($recreated));
        $this->assertNull($this->signIn($recreated));
        $this->assertSame(LdapUserProvisioner::UID_CONFLICT, $this->provisioner->getLastRefusal());

        $owner->refresh();
        $this->assertSame('cc33cc33cc33cc33cc33cc33cc33cc33', $owner->ldap_uid);
        $this->assertSame('old@example.test', $owner->email);
        $mismatch = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_UID_MISMATCH])->andWhere(['>', 'id', $since])->one();
        $this->assertInstanceOf(AuditLog::class, $mismatch, 'The refused takeover is audited.');
        $this->assertSame((int)$owner->id, (int)$mismatch->object_id);
        $this->assertSame(
            ['username' => 'takeover-jsmith', 'stored_uid' => 'cc33cc33cc33cc33cc33cc33cc33cc33', 'directory_uid' => 'dd44dd44dd44dd44dd44dd44dd44dd44', 'dn' => 'CN=takeover-jsmith,OU=Ansilume,DC=test', 'via' => 'sign-in'],
            json_decode((string)$mismatch->metadata, true),
        );
        $this->assertSame(0, (int)AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_USER_SYNCED])->andWhere(['>', 'id', $since])->count(), 'Nothing of the account changed.');
    }

    public function testAnAdministratorRebindsTheAccountByClearingItsUid(): void
    {
        $owner = $this->signIn($this->entry('takeover-rebind', 'ee55ee55ee55ee55ee55ee55ee55ee55'));
        $this->assertNotNull($owner);
        $owner->ldap_uid = null;
        $owner->save(false);
        $since = $this->lastAuditId();

        $rebound = $this->signIn($this->entry('takeover-rebind', 'ff66ff66ff66ff66ff66ff66ff66ff66'));

        $this->assertNotNull($rebound);
        $this->assertSame((int)$owner->id, (int)$rebound->id);
        $this->assertSame('ff66ff66ff66ff66ff66ff66ff66ff66', $rebound->ldap_uid);
        $synced = AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_USER_SYNCED, 'object_id' => $owner->id])->andWhere(['>', 'id', $since])->one();
        $this->assertInstanceOf(AuditLog::class, $synced);
        $this->assertSame(['from' => '', 'to' => 'ff66ff66ff66ff66ff66ff66ff66ff66'], json_decode((string)$synced->metadata, true)['uid'] ?? null, 'ldap.user.synced records the UID as {from, to}.');
    }

    public function testRegressionAPreCreatedGuidInItsStringFormIsTheEntrysUid(): void
    {
        $account = new User();
        $account->username = 'takeover-precreated';
        $account->email = 'takeover-precreated@example.test';
        $account->markAsLdapManaged();
        $account->ldap_uid = '84be745b-3356-43eb-925d-f7968b9ec0f6';
        $account->generateAuthKey();
        $account->status = User::STATUS_ACTIVE;
        $account->save(false);

        $signedIn = $this->signIn($this->entry('takeover-precreated', '5b74be845633eb43925df7968b9ec0f6'));

        $this->assertNotNull($signedIn);
        $this->assertSame((int)$account->id, (int)$signedIn->id);
        $this->assertSame('5b74be845633eb43925df7968b9ec0f6', $signedIn->ldap_uid);
    }

    public function testTheUsernameMatchesWhateverItsCase(): void
    {
        $owner = $this->signIn($this->entry('takeover-Case', '1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a'));
        $this->assertNotNull($owner);
        $owner->ldap_uid = null;
        $owner->save(false);

        $again = $this->signIn($this->entry('TAKEOVER-case', '1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a'));

        $this->assertNotNull($again);
        $this->assertSame((int)$owner->id, (int)$again->id);
    }

    public function testALocalAccountOfTheNameIsNeverTakenOver(): void
    {
        $local = $this->createUser('takeover-local');

        $this->assertNull($this->signIn($this->entry((string)$local->username, '2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b')));

        $this->assertSame(LdapUserProvisioner::USERNAME_TAKEN, $this->provisioner->getLastRefusal());
        $local->refresh();
        $this->assertSame(User::AUTH_SOURCE_LOCAL, $local->auth_source);
    }

    private function lastAuditId(): int
    {
        return (int)AuditLog::find()->max('id');
    }
}
