<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\AuditLog;
use app\models\LoginForm;
use app\models\User;
use app\services\LoginRateLimiter;
use app\services\ldap\AdBindRefusal;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\services\ldap\LdapUserProvisioner;
use app\tests\integration\DbTestCase;
use app\tests\integration\RestoresComponents;

/**
 * Directory sign-ins through the login form, against a fake directory:
 * what the audit entries of a refused sign-in say and name, how often the
 * directory is asked, and the throttle of failed sign-ins (AD campaign,
 * area identity). Each test is a regression of a finding of the campaign;
 * the user always sees the one generic error.
 */
final class LoginFormDirectoryTest extends DbTestCase
{
    use RestoresComponents;

    /** The password the directory holds for its users; a test value. */
    private const PASSWORD = 'directory-pass-4711';

    /** The password of the local users; a test value. */
    private const LOCAL_PASSWORD = 'local-pass-4711';

    private FakeLdapClient $directory;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
        $config = [
            'enabled' => true,
            'host' => 'fake',
            'baseDn' => 'dc=test',
            'attrUsername' => 'uid',
            'attrEmail' => 'mail',
            'attrUid' => 'entryUUID',
            'autoProvision' => true,
        ];
        \Yii::$app->params['ldap'] = $config;
        $this->directory = new FakeLdapClient(LdapConfig::fromArray($config));
        $service = new LdapService();
        $service->client = $this->directory;
        $this->swapComponent('ldapService', $service);
        $this->swapComponent('ldapUserProvisioner', new LdapUserProvisioner());
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 0, 'maxFailuresPerIp' => 0]));
        \Yii::$app->cache->flush();
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        if ($this->originalLdapParams !== null) {
            \Yii::$app->params['ldap'] = $this->originalLdapParams;
        } else {
            unset(\Yii::$app->params['ldap']);
        }
        parent::tearDown();
    }

    private function addPerson(string $username, array $extra = []): string
    {
        $dn = 'uid=' . $username . ',dc=test';
        $this->directory->addUser($username, $dn, self::PASSWORD, ['uid' => $username, 'entryUUID' => 'uuid-' . $username] + $extra);
        return $dn;
    }

    private function form(string $username, string $password): LoginForm
    {
        $form = new LoginForm();
        $form->username = $username;
        $form->password = $password;
        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    private function lastEntry(string $action, int $since): array
    {
        $entry = AuditLog::find()->where(['action' => $action])->andWhere(['>', 'id', $since])->orderBy(['id' => SORT_DESC])->one();
        $this->assertInstanceOf(AuditLog::class, $entry, "No {$action} entry.");
        return [
            'object_type' => $entry->object_type,
            'object_id' => $entry->object_id !== null ? (int)$entry->object_id : null,
            'user_id' => $entry->user_id,
            'metadata' => json_decode((string)$entry->metadata, true),
        ];
    }

    /**
     * The web components a sign-in needs, without a session.
     */
    private function signInWithoutSession(): void
    {
        $this->swapComponent('request', new \yii\web\Request(['enableCsrfValidation' => false, 'cookieValidationKey' => 'test-key']));
        $this->swapComponent('response', new \yii\web\Response());
        $this->swapComponent('user', ['class' => \yii\web\User::class, 'identityClass' => User::class, 'enableSession' => false, 'enableAutoLogin' => false]);
    }

    private function since(): int
    {
        return (int)AuditLog::find()->max('id');
    }

    // ── ID-AMBIG: why a user search answered no user ───────────────────────

    public function testRegressionAFailedUserSearchIsAuditedAsSuchNotAsAMissingUser(): void
    {
        $this->addPerson('dir-search');
        $this->directory->failSearch();
        $since = $this->since();

        $form = $this->form('dir-search', self::PASSWORD);

        $this->assertFalse($form->validate());
        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'));
        $this->assertSame(FakeLdapClient::SEARCH_FAILURE, $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since)['metadata']['reason'] ?? null);
    }

    public function testAUserTheDirectoryDoesNotHaveIsAuditedAsNotFound(): void
    {
        $since = $this->since();

        $this->assertFalse($this->form('dir-nobody', self::PASSWORD)->validate());

        $this->assertSame(LdapService::USER_NOT_FOUND, $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since)['metadata']['reason'] ?? null);
    }

    // ── ID-15..19: the account state Active Directory names ────────────────

    /**
     * @return array<string, array{0: string}>
     */
    public static function adRefusals(): array
    {
        return [
            'disabled' => [AdBindRefusal::ACCOUNT_DISABLED],
            'must change password' => [AdBindRefusal::MUST_CHANGE_PASSWORD],
            'locked' => [AdBindRefusal::ACCOUNT_LOCKED],
            'expired' => [AdBindRefusal::ACCOUNT_EXPIRED],
            // Regression (AD critic N5): recorded as invalid credentials.
            'Protected Users' => [AdBindRefusal::ACCOUNT_RESTRICTION],
            'a sub-code Ansilume does not know' => [sprintf(AdBindRefusal::UNKNOWN, '5a1')],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adRefusals')]
    public function testRegressionTheAuditEntryNamesTheAccountStateTheUserSeesTheGenericError(string $reason): void
    {
        $this->addPerson('dir-state');
        $this->directory->refuseBind('dir-state', $reason);
        $since = $this->since();

        $form = $this->form('dir-state', self::PASSWORD);

        $this->assertFalse($form->validate());
        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'), 'The user sees the generic error.');
        $this->assertSame(sprintf(LdapService::USER_BIND_FAILED, $reason), $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since)['metadata']['reason'] ?? null);
    }

    public function testAWrongPasswordIsAuditedAsInvalidCredentials(): void
    {
        $this->addPerson('dir-wrong');
        $since = $this->since();

        $this->assertFalse($this->form('dir-wrong', 'not-the-password')->validate());

        $this->assertSame('User bind failed (invalid credentials).', $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since)['metadata']['reason'] ?? null);
    }

    // ── ID-28: computer accounts ────────────────────────────────────────────

    public function testRegressionAComputerAccountNeverSignsIn(): void
    {
        $this->addPerson('dir-pc1$', ['objectClass' => ['top', 'person', 'organizationalPerson', 'user', 'computer']]);
        $this->addPerson('dir-pc2$', ['sAMAccountType' => '805306369']);

        foreach (['dir-pc1$', 'dir-pc2$'] as $computer) {
            $since = $this->since();
            $this->assertFalse($this->form($computer, self::PASSWORD)->validate(), $computer);
            $this->assertSame(LdapService::COMPUTER_ACCOUNT, $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since)['metadata']['reason'] ?? null);
            $this->assertNull(User::findOne(['username' => $computer]), 'No account is made for it.');
        }
        $this->assertSame(0, $this->directory->userBinds, 'Its password is never tried.');
    }

    // ── ID-26: one bind per sign-in ─────────────────────────────────────────

    public function testRegressionASuccessfulSignInBindsAsTheUserOnce(): void
    {
        $this->addPerson('dir-once');
        $this->signInWithoutSession();
        $form = $this->form('dir-once', self::PASSWORD);

        $this->assertTrue($form->validateCredentials());
        $this->assertTrue($form->login());

        $this->assertSame(1, $this->directory->userBinds);
        $this->assertFalse(\Yii::$app->user->isGuest);
    }

    public function testLoginChecksCredentialsThatChangedSinceTheirValidation(): void
    {
        $this->addPerson('dir-changed');
        $this->signInWithoutSession();
        $form = $this->form('dir-changed', self::PASSWORD);
        $this->assertTrue($form->validateCredentials());

        $form->password = 'not-the-password';

        $this->assertFalse($form->login());
        $this->assertSame(2, $this->directory->userBinds);
    }

    // ── ID-AUDIT-REF: the account a refused sign-in concerns ───────────────

    public function testRegressionARefusedSignInOfAnExistingAccountNamesItAsTheObject(): void
    {
        $this->addPerson('dir-ref');
        $this->assertTrue($this->form('dir-ref', self::PASSWORD)->validate());
        $account = User::findOne(['username' => 'dir-ref']);
        $this->assertNotNull($account);
        $since = $this->since();

        $this->assertFalse($this->form('DIR-REF', 'not-the-password')->validate());

        $entry = $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since);
        $this->assertSame('user', $entry['object_type']);
        $this->assertSame((int)$account->id, $entry['object_id']);
        $this->assertNull($entry['user_id'], 'Nobody is signed in.');
    }

    /**
     * Regression (E2E audit-log/filters-more.spec.ts): a refused sign-in of
     * a name that no account has was recorded with the object type user and
     * no user, so the audit log's filter object_type=user listed it.
     */
    public function testRegressionARefusedSignInOfNoAccountHasNoObject(): void
    {
        $this->addPerson('dir-noacct');
        $since = $this->since();

        $this->assertFalse($this->form('dir-noacct', 'not-the-password')->validate());

        $entry = $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since);
        $this->assertNull($entry['object_id']);
        $this->assertNull($entry['object_type'], 'no account, no object');
        $this->assertSame('dir-noacct', $entry['metadata']['username'] ?? null);
    }

    // ── ID-12: a lookalike name signs in to no other account ───────────────

    public function testRegressionALookalikeDirectoryNameNeverSignsInToTheOtherAccount(): void
    {
        $this->addPerson('dir-jurgen');
        $this->assertTrue($this->form('dir-jurgen', self::PASSWORD)->validate());
        $jurgen = User::findOne(['username' => 'dir-jurgen']);
        $this->assertNotNull($jurgen);
        $this->addPerson('dir-jürgen');
        $since = $this->since();

        $form = $this->form('dir-jürgen', self::PASSWORD);

        $this->assertFalse($form->validate());
        $this->assertNull($form->getUserModel(), 'The lookalike name names no account.');
        $this->assertSame(LdapUserProvisioner::USERNAME_TAKEN, $this->lastEntry(AuditLog::ACTION_LDAP_LOGIN_FAILED, $since)['metadata']['reason'] ?? null);
        $jurgen->refresh();
        $this->assertSame('uuid-dir-jurgen', $jurgen->ldap_uid);
    }

    public function testRegressionTheAuditReasonOfAnAccountThatCannotBeSavedIsNotAutoProvisioning(): void
    {
        $local = new User();
        $local->username = 'dir-local';
        $local->email = 'dir-local@example.test';
        $local->setPassword(self::LOCAL_PASSWORD);
        $local->status = User::STATUS_ACTIVE;
        $local->save(false);
        $this->addPerson('dir-local');
        $since = $this->since();

        // A leading space reached the directory past the local account up to 2.18.0.
        $this->assertFalse($this->form(' dir-local', self::PASSWORD)->validate());

        $this->assertNull(AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_LOGIN_FAILED])->andWhere(['>', 'id', $since])->one(), 'The local account answers it.');
    }

    /**
     * regression (review of the AD campaign): with LDAP enabled, a wrong
     * password of a local account checked bcrypt only, while that of any
     * other name searched the directory too, so it answered about 20 ms
     * faster and told the names of the local accounts apart. A refused
     * local sign-in searches the directory as well, without a bind; the
     * right password signs in without asking the directory.
     */
    public function testRegressionARefusedLocalSignInSearchesTheDirectoryAsADirectorySignInDoes(): void
    {
        $local = new User();
        $local->username = 'dir-breakglass';
        $local->email = 'dir-breakglass@example.test';
        $local->setPassword(self::LOCAL_PASSWORD);
        $local->status = User::STATUS_ACTIVE;
        $local->save(false);

        $this->assertFalse($this->form('dir-breakglass', 'wrong')->validate());
        $this->assertSame([1, 0], [$this->directory->userSearches, $this->directory->userBinds], 'one search, no bind');
        $this->assertFalse($this->form('dir-nobody', 'wrong')->validate());
        $this->assertSame([2, 0], [$this->directory->userSearches, $this->directory->userBinds], 'as a name the directory does not have');

        $this->assertTrue($this->form('dir-breakglass', self::LOCAL_PASSWORD)->validate());
        $this->assertSame(2, $this->directory->userSearches, 'the right password asks no directory');
    }

    public function testARefusedLocalSignInAsksNoDirectoryThatCannotBeUsed(): void
    {
        $local = new User();
        $local->username = 'dir-breakglass-2';
        $local->email = 'dir-breakglass-2@example.test';
        $local->setPassword(self::LOCAL_PASSWORD);
        $local->status = User::STATUS_ACTIVE;
        $local->save(false);
        $this->directory->failServiceBind();

        $this->assertFalse($this->form('dir-breakglass-2', 'wrong')->validate());
        $this->assertSame(0, $this->directory->userSearches);

        \Yii::$app->params['ldap'] = ['enabled' => false] + (array)\Yii::$app->params['ldap'];
        $service = new LdapService();
        $service->client = $this->directory;
        $this->swapComponent('ldapService', $service);
        $this->directory->failServiceBind(false);
        $this->assertFalse($this->form('dir-breakglass-2', 'wrong')->validate());
        $this->assertSame(0, $this->directory->userSearches, 'LDAP is off');
    }

    // ── ID-18: throttling ───────────────────────────────────────────────────

    public function testRegressionFailedSignInsAreThrottledBeforeTheDirectoryLocksTheAccount(): void
    {
        $this->addPerson('dir-spray');
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 3, 'maxFailuresPerIp' => 0]));
        for ($i = 1; $i <= 3; $i++) {
            $this->assertFalse($this->form('dir-spray', 'wrong-' . $i)->validate());
        }
        $since = $this->since();

        $form = $this->form('DIR-SPRAY ', self::PASSWORD);

        $this->assertFalse($form->validate(), 'The right password is refused while the username is throttled.');
        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'), 'With the error of a wrong password.');
        $this->assertSame(3, $this->directory->userBinds, 'The directory is not asked.');
        $this->assertSame(['username' => 'DIR-SPRAY'], $this->lastEntry(AuditLog::ACTION_USER_LOGIN_THROTTLED, $since)['metadata']);
    }

    public function testASuccessfulSignInStartsTheWindowOfItsUsernameAgain(): void
    {
        $this->addPerson('dir-typo');
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 3, 'maxFailuresPerIp' => 0]));
        $this->assertFalse($this->form('dir-typo', 'wrong-1')->validate());
        $this->assertFalse($this->form('dir-typo', 'wrong-2')->validate());
        $this->assertTrue($this->form('dir-typo', self::PASSWORD)->validate());

        $this->assertFalse($this->form('dir-typo', 'wrong-3')->validate());
        $this->assertFalse($this->form('dir-typo', 'wrong-4')->validate());

        $this->assertTrue($this->form('dir-typo', self::PASSWORD)->validate());
    }

    /**
     * regression (AD campaign N1a): with the filter docs/ldap.md documents
     * for the user principal name, `(|(sAMAccountName=%s)(userPrincipalName=%s))`,
     * each typed name had a throttle of its own: 5 wrong passwords as `jdoe`
     * and 5 as `jdoe@domain` reached the directory and locked the account
     * (threshold 10). The directory account counts every name together,
     * after the user search and before the bind.
     */
    public function testRegressionTheNamesOfOneDirectoryAccountShareItsThrottle(): void
    {
        $dn = $this->addPerson('dir-upn');
        $this->directory->addUser('dir-upn@corp.test', $dn, self::PASSWORD, ['uid' => 'dir-upn', 'entryUUID' => 'uuid-dir-upn']);
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 3, 'maxFailuresPerIp' => 0]));
        for ($i = 1; $i <= 3; $i++) {
            $this->assertFalse($this->form('dir-upn', 'wrong-' . $i)->validate());
        }
        $since = $this->since();

        $form = $this->form('dir-upn@corp.test', self::PASSWORD);

        $this->assertFalse($form->validate(), 'The right password is refused under the other name too.');
        $this->assertSame([LoginForm::INCORRECT_CREDENTIALS], $form->getErrors('password'));
        $this->assertSame(3, $this->directory->userBinds, 'The directory is not asked to bind.');
        $this->assertSame(
            ['username' => 'dir-upn@corp.test', 'throttled' => LoginForm::THROTTLED_ACCOUNT],
            $this->lastEntry(AuditLog::ACTION_USER_LOGIN_THROTTLED, $since)['metadata'],
        );
        $this->assertNull(AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_LOGIN_FAILED])->andWhere(['>', 'id', $since])->one(), 'No directory failure is recorded.');
    }

    public function testASuccessUnderOneNameStartsTheWindowOfTheDirectoryAccountAgain(): void
    {
        $dn = $this->addPerson('dir-upn2');
        $this->directory->addUser('dir-upn2@corp.test', $dn, self::PASSWORD, ['uid' => 'dir-upn2', 'entryUUID' => 'uuid-dir-upn2']);
        $this->swapComponent('loginRateLimiter', new LoginRateLimiter(['maxFailuresPerUsername' => 3, 'maxFailuresPerIp' => 0]));
        $this->assertFalse($this->form('dir-upn2', 'wrong-1')->validate());
        $this->assertFalse($this->form('dir-upn2', 'wrong-2')->validate());
        $this->assertTrue($this->form('dir-upn2@corp.test', self::PASSWORD)->validate());

        for ($i = 3; $i <= 5; $i++) {
            $this->assertFalse($this->form('dir-upn2@corp.test', 'wrong-' . $i)->validate());
        }
        $this->assertSame(6, $this->directory->userBinds, 'Each of the three reached the directory.');
    }

    public function testWithoutTheThrottleADirectorySignInStillWorks(): void
    {
        $this->addPerson('dir-nothrottle');
        $this->swapComponent('loginRateLimiter', null);

        $this->assertTrue($this->form('dir-nothrottle', self::PASSWORD)->validate());
        $this->assertFalse($this->form('dir-nothrottle', 'wrong')->validate());
        $this->assertSame(2, $this->directory->userBinds);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function controlCharacters(): array
    {
        return [
            'NUL' => ["\0"],
            'SOH' => ["\x01"],
            'tab' => ["\t"],
            'line feed' => ["\n"],
            'US' => ["\x1F"],
            'DEL' => ["\x7F"],
            'C1 PAD' => ["\u{0080}"],
            'C1 APC' => ["\u{009F}"],
        ];
    }

    /**
     * regression (AD campaign N1c): `dir-nul<NUL>a`, `<NUL>b` … each took a
     * throttle of its own, and Samba cut the name at the escaped NUL and
     * bound as `dir-nul`: an unlimited number of names for one account. A
     * username with a control character is refused before any lookup.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('controlCharacters')]
    public function testRegressionAUsernameWithAControlCharacterIsRefusedBeforeTheDirectory(string $character): void
    {
        $this->addPerson('dir-nul');
        $since = $this->since();

        $form = $this->form('dir-nul' . $character . 'a', self::PASSWORD);

        $this->assertFalse($form->validate());
        $this->assertSame([LoginForm::USERNAME_CONTROL_CHARACTER], $form->getErrors('username'));
        $this->assertSame([], $form->getErrors('password'), 'The password is not checked.');
        $this->assertSame(0, $this->directory->userBinds);
        $this->assertNull(AuditLog::find()->where(['action' => [AuditLog::ACTION_LDAP_LOGIN_FAILED, AuditLog::ACTION_USER_LOGIN_THROTTLED]])->andWhere(['>', 'id', $since])->one());
    }

    public function testAUsernameWithoutControlCharactersIsNotRefusedAsOne(): void
    {
        foreach (["dir-j\u{00FC}rgen", "dir-nbsp\u{00A0}x", "dir-\u{0100}"] as $username) {
            $form = $this->form($username, 'not-the-password');
            $form->validate();
            $this->assertSame([], $form->getErrors('username'), $username);
        }
    }

    // ── ID-14: the time of a wrong password ─────────────────────────────────

    public function testRegressionEveryUsernameTakesOneBcryptCheck(): void
    {
        $this->addPerson('dir-timing');
        $local = new User();
        $local->username = 'dir-timing-local';
        $local->email = 'dir-timing-local@example.test';
        $local->setPassword(self::LOCAL_PASSWORD);
        $local->status = User::STATUS_ACTIVE;
        $local->save(false);
        $counting = new class () extends \yii\base\Security {
            public int $checks = 0;

            public function validatePassword($password, $hash): bool
            {
                $this->checks++;
                return parent::validatePassword($password, $hash);
            }
        };
        $counting->passwordHashCost = 4;
        $this->swapComponent('security', $counting);

        foreach (['dir-timing-local', 'dir-timing', 'dir-nobody-at-all'] as $username) {
            $counting->checks = 0;
            $this->assertFalse($this->form($username, 'not-the-password')->validate(), $username);
            $this->assertSame(1, $counting->checks, "One bcrypt check for {$username}.");
        }
    }
}
