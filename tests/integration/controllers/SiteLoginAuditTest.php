<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\controllers\ProfileController;
use app\controllers\SiteController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\User;
use app\services\audit\AuditEntryBounds;

/**
 * regression (AD campaign AUDIT-UA-LEN, AUDIT-USERNAME-LEN, ID-AUDIT-REF):
 * every sign-in, failed or not, and every other audited action leaves its
 * audit entry, whatever the length of the User-Agent and of the username a
 * request sends.
 *
 * Up to 2.18.0 a User-Agent longer than 512 characters, or a username padded
 * past 65535 characters, made AuditLog refuse the entry and the database
 * target drop it: sign-ins of the local superadmin, password guesses against
 * directory accounts and the creation of API tokens left no trace but a line
 * in app.log. A padded username also signed in: MariaDB compares it without
 * its trailing spaces. user.login.failed named no account.
 */
final class SiteLoginAuditTest extends WebControllerTestCase
{
    /** A test value, not a secret. */
    private const PASSWORD = 'site-login-pass-4711';

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    private function localUser(string $username): User
    {
        $user = new User();
        $user->username = $username;
        $user->email = $username . '@example.test';
        $user->setPassword(self::PASSWORD);
        $user->generateAuthKey();
        $user->status = User::STATUS_ACTIVE;
        $user->save(false);
        return $user;
    }

    private function userAgent(string $value): void
    {
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->getHeaders()->set('User-Agent', $value);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.44';
    }

    private function signIn(string $username, string $password): void
    {
        $this->setPost(['LoginForm' => ['username' => $username, 'password' => $password]]);
        $this->makeController()->actionLogin();
    }

    private function since(): int
    {
        return (int)AuditLog::find()->max('id');
    }

    private function entry(string $action, int $since): AuditLog
    {
        $entry = AuditLog::find()->where(['action' => $action])->andWhere(['>', 'id', $since])->orderBy(['id' => SORT_DESC])->one();
        $this->assertInstanceOf(AuditLog::class, $entry, "No {$action} entry was written.");
        return $entry;
    }

    public function testRegressionALongUserAgentKeepsTheEntriesOfAFailedAndASuccessfulSignIn(): void
    {
        $user = $this->localUser('site-ua-' . uniqid());
        $this->userAgent(str_repeat('B', 600));
        $since = $this->since();

        $this->signIn((string)$user->username, 'wrong-password');
        $failed = $this->entry(AuditLog::ACTION_USER_LOGIN_FAILED, $since);
        $this->assertSame(str_repeat('B', AuditEntryBounds::MAX_USER_AGENT), $failed->user_agent);
        $this->assertSame('192.0.2.44', $failed->ip_address);

        $this->signIn((string)$user->username, self::PASSWORD);
        $login = $this->entry(AuditLog::ACTION_USER_LOGIN, $since);
        $this->assertSame((int)$user->id, (int)$login->user_id);
    }

    public function testRegressionALongUserAgentKeepsTheEntryOfANewApiToken(): void
    {
        $user = $this->localUser('site-token-' . uniqid());
        $this->loginAs($user);
        $this->userAgent(str_repeat('B', 600));
        $since = $this->since();
        $this->setPost(['name' => 'ua-token']);

        $controller = new class ('profile', \Yii::$app) extends ProfileController {
            public function render($view, $params = []): string
            {
                return 'rendered:' . $view;
            }

            /** @param string|array<int|string, mixed> $url */
            public function redirect($url, $statusCode = 302): \yii\web\Response
            {
                return new \yii\web\Response();
            }
        };
        $controller->actionCreateToken();

        $this->assertTrue(ApiToken::find()->where(['user_id' => $user->id])->exists());
        $this->entry(AuditLog::ACTION_API_TOKEN_CREATED, $since);
    }

    public function testRegressionAPaddedUsernameIsTrimmedAndAudited(): void
    {
        $user = $this->localUser('site-pad-' . uniqid());
        $padded = (string)$user->username . str_repeat(' ', 66000);
        $since = $this->since();

        $this->signIn($padded, 'wrong-password');
        $failed = $this->entry(AuditLog::ACTION_USER_LOGIN_FAILED, $since);
        $this->assertSame(['username' => (string)$user->username], json_decode((string)$failed->metadata, true));
        $this->assertSame('user', $failed->object_type);
        $this->assertSame((int)$user->id, (int)$failed->object_id, 'The entry names the account.');
        $this->assertNull($failed->user_id);

        $this->signIn($padded, self::PASSWORD);
        $login = $this->entry(AuditLog::ACTION_USER_LOGIN, $since);
        $this->assertSame(['username' => (string)$user->username], json_decode((string)$login->metadata, true));
    }

    public function testRegressionAnOverlongUsernameIsRefusedAndAuditedCut(): void
    {
        $since = $this->since();

        $this->signIn(str_repeat('x', 70000), 'any-password');

        $failed = $this->entry(AuditLog::ACTION_USER_LOGIN_FAILED, $since);
        $metadata = json_decode((string)$failed->metadata, true);
        $this->assertSame(str_repeat('x', AuditEntryBounds::MAX_CONTEXT_STRING), $metadata['username']);
        $this->assertTrue($metadata[AuditEntryBounds::TRUNCATED]);
        $this->assertNull($failed->object_id);
        // Regression: the entry had the object type user without a user, so
        // the audit log's filter object_type=user listed an entry of no user.
        $this->assertNull($failed->object_type, 'a name of no account has no object');
    }

    public function testAUsernameOfNoUtf8IsRefusedAndAudited(): void
    {
        $since = $this->since();

        $this->signIn("ad\xFFmin", 'any-password');

        $this->assertSame(['username' => "ad\u{FFFD}min"], json_decode((string)$this->entry(AuditLog::ACTION_USER_LOGIN_FAILED, $since)->metadata, true));
    }

    /**
     * AD campaign N1c: a username with a control character is refused before
     * the directory is asked (the regression is in LoginFormDirectoryTest)
     * and audited as a failed sign-in, without an error page.
     */
    public function testAUsernameWithAControlCharacterIsRefusedAndAudited(): void
    {
        $user = $this->localUser('site-nul-' . uniqid());
        $since = $this->since();

        $this->signIn((string)$user->username . "\0a", self::PASSWORD);

        $failed = $this->entry(AuditLog::ACTION_USER_LOGIN_FAILED, $since);
        $this->assertSame(['username' => (string)$user->username . "\0a"], json_decode((string)$failed->metadata, true));
        $this->assertNull($failed->object_id, 'The name with the NUL names no account.');
        $this->assertNull($failed->object_type, 'The name with the NUL names no account.');
        $this->assertTrue(\Yii::$app->user->isGuest);
    }

    public function testALookalikeOfALocalUsernameDoesNotSignIn(): void
    {
        $this->localUser('site-jurgen');
        $since = $this->since();

        $this->signIn('site-jürgen', self::PASSWORD);

        $failed = $this->entry(AuditLog::ACTION_USER_LOGIN_FAILED, $since);
        $this->assertNull($failed->object_id, 'site-jürgen names no account.');
        $this->assertNull($failed->object_type, 'site-jürgen names no account.');
        $this->assertTrue(\Yii::$app->user->isGuest);
    }

    private function makeController(): SiteController
    {
        return new class ('site', \Yii::$app) extends SiteController {
            public function render($view, $params = []): string
            {
                return 'rendered:' . $view;
            }

            public function goBack($defaultUrl = null): \yii\web\Response
            {
                return new \yii\web\Response();
            }

            public function goHome(): \yii\web\Response
            {
                return new \yii\web\Response();
            }
        };
    }
}
