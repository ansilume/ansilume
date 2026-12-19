<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\controllers\api\v1\UsersController;
use app\controllers\UserController;
use app\models\ApiToken;
use app\models\AuditLog;
use app\models\User;
use app\models\UserForm;
use app\services\ldap\LdapManagedNames;
use app\tests\integration\RestoresComponents;
use app\tests\integration\TeamScopeFixtures;
use yii\web\AssetManager;
use yii\web\Response;
use yii\web\View;

/**
 * Deactivating an account ends its access for good, and the username and
 * email of an LDAP account bound to its directory entry are the
 * directory's.
 *
 * Regression (LC-DEACT-REVIVE): the status toggle, the Edit User form and
 * PUT /api/v1/users/{id} only changed the status; activated again, the
 * account's old sessions, remember-me cookies and API tokens worked again.
 *
 * Regression (LC-15): the Edit User form and the API renamed an LDAP
 * account; the next ldap/sync, which looked accounts up by name, disabled
 * it and deleted its API tokens. The form said that the email could not be
 * edited, and took a new one.
 */
final class UserDeactivationAndDirectoryNamesTest extends WebControllerTestCase
{
    use TeamScopeFixtures;
    use RestoresComponents;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepComponent('view');
        $this->keepComponent('assetManager');
        $this->admin = $this->createUserWithRole('lc_admin', 'admin');
        $this->admin->is_superadmin = true;
        $this->admin->save(false);
    }

    protected function tearDown(): void
    {
        $this->restoreComponents();
        parent::tearDown();
    }

    private function signInToTheApi(): UsersController
    {
        ['raw' => $raw] = ApiToken::generate((int)$this->admin->id, 'lc-api');
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $raw);
        /** @var \yii\web\User<\yii\web\IdentityInterface> $userComponent */
        $userComponent = \Yii::$app->user;
        $userComponent->loginByAccessToken($raw);
        return new UsersController('api/v1/users', \Yii::$app);
    }

    private function withToken(User $user): User
    {
        ApiToken::generate((int)$user->id, 'lc-target');
        return $user;
    }

    private function ldapUser(string $suffix, bool $bound = true): User
    {
        $user = $this->createUser('lc_ldap_' . $suffix);
        $user->markAsLdapManaged();
        $user->ldap_dn = 'uid=' . $user->username . ',dc=test';
        $user->ldap_uid = $bound ? 'guid-' . $user->username : null;
        $user->save(false);
        return $user;
    }

    private function fresh(User $user): User
    {
        $fresh = User::findOne($user->id);
        $this->assertNotNull($fresh);
        return $fresh;
    }

    private function tokensOf(User $user): int
    {
        return (int)ApiToken::find()->where(['user_id' => $user->id])->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAudit(string $action, User $user): array
    {
        $row = AuditLog::find()->where(['action' => $action, 'object_id' => $user->id])->orderBy(['id' => SORT_DESC])->one();
        $this->assertNotNull($row, "no {$action}");
        return (array)json_decode((string)$row->metadata, true);
    }

    /**
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private function formOf(User $user, array $changes): array
    {
        return array_merge([
            'username' => (string)$user->username,
            'email' => (string)$user->email,
            'password' => '',
            'role' => 'viewer',
            'status' => (string)$user->status,
            'is_superadmin' => '0',
        ], $changes);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function setBody(array $body): void
    {
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->setBodyParams($body);
    }

    /**
     * @return UserController&object{capturedRedirect: mixed, capturedParams: array<string, mixed>, rendersViews: bool}
     */
    private function webController(): UserController
    {
        $this->loginAs($this->admin);
        return new class ('user', \Yii::$app) extends UserController {
            public mixed $capturedRedirect = null;

            /** @var array<string, mixed> */
            public array $capturedParams = [];

            public bool $rendersViews = false;

            public function render($view, $params = []): string
            {
                $this->capturedParams = $params;
                return $this->rendersViews ? $this->renderPartial($view, $params) : 'rendered:' . $view;
            }

            public function redirect($url, $statusCode = 302): Response
            {
                $this->capturedRedirect = $url;
                return new Response();
            }
        };
    }

    // ── LC-DEACT-REVIVE ───────────────────────────────────────────────────────

    public function testRegressionTheStatusToggleEndsSessionsAndTokensForGood(): void
    {
        $user = $this->withToken($this->createUser('lc_toggle'));
        $key = (string)$user->auth_key;

        $this->webController()->actionToggleStatus((int)$user->id);

        $fresh = $this->fresh($user);
        $this->assertSame(User::STATUS_INACTIVE, (int)$fresh->status);
        $this->assertNotSame($key, (string)$fresh->auth_key, 'its sessions and remember-me cookies end');
        $this->assertSame(0, $this->tokensOf($user));
        $this->assertSame(1, $this->lastAudit(AuditLog::ACTION_USER_STATUS_CHANGED, $user)['tokens_revoked']);

        $this->webController()->actionToggleStatus((int)$user->id);

        $back = $this->fresh($user);
        $this->assertSame(User::STATUS_ACTIVE, (int)$back->status);
        $this->assertSame((string)$fresh->auth_key, (string)$back->auth_key, 'activating keeps the new key');
        $this->assertSame(0, $this->tokensOf($user), 'and brings no token back');
        $this->assertArrayNotHasKey('tokens_revoked', $this->lastAudit(AuditLog::ACTION_USER_STATUS_CHANGED, $user));
    }

    public function testRegressionTheEditFormEndsSessionsAndTokensWhenItDeactivates(): void
    {
        $user = $this->withToken($this->createUser('lc_form'));
        $key = (string)$user->auth_key;
        $this->setPost(['UserForm' => $this->formOf($user, ['status' => (string)User::STATUS_INACTIVE])]);

        $ctrl = $this->webController();
        $ctrl->actionUpdate((int)$user->id);

        $this->assertSame(['view', 'id' => $user->id], $ctrl->capturedRedirect);
        $this->assertNotSame($key, (string)$this->fresh($user)->auth_key);
        $this->assertSame(0, $this->tokensOf($user));
        $this->assertSame(1, $this->lastAudit(AuditLog::ACTION_USER_UPDATED, $user)['tokens_revoked']);
    }

    public function testASaveThatKeepsTheStatusKeepsSessionsAndTokens(): void
    {
        $user = $this->withToken($this->createUser('lc_keep'));
        $key = (string)$user->auth_key;
        $this->setPost(['UserForm' => $this->formOf($user, ['role' => 'operator'])]);

        $this->webController()->actionUpdate((int)$user->id);

        $this->assertSame($key, (string)$this->fresh($user)->auth_key);
        $this->assertSame(1, $this->tokensOf($user));
        $this->assertArrayNotHasKey('tokens_revoked', $this->lastAudit(AuditLog::ACTION_USER_UPDATED, $user));
    }

    public function testRegressionThePutThatDeactivatesEndsSessionsAndTokens(): void
    {
        $user = $this->withToken($this->createUser('lc_put'));
        $key = (string)$user->auth_key;
        $ctrl = $this->signInToTheApi();
        $this->setBody(['status' => User::STATUS_INACTIVE]);

        $result = $ctrl->actionUpdate((int)$user->id);

        $this->assertArrayHasKey('data', $result, (string)json_encode($result));
        $this->assertNotSame($key, (string)$this->fresh($user)->auth_key);
        $this->assertSame(0, $this->tokensOf($user));
        $this->assertSame(1, $this->lastAudit(AuditLog::ACTION_USER_UPDATED, $user)['tokens_revoked']);
    }

    /**
     * regression (review of the AD campaign): the API tokens were deleted
     * after the status was saved, without a transaction, so a failure there
     * left an inactive account with its tokens and old key, which activating
     * it again brought back. They go before the status is written now: when
     * the update writes the status, the key is new and the tokens are gone,
     * and an update that fails leaves an active account without them.
     */
    public function testRegressionTheKeyAndTokensAreRevokedBeforeTheStatusIsWritten(): void
    {
        $user = $this->withToken($this->createUser('lc_order'));
        $key = (string)$user->auth_key;
        $seen = null;
        $user->on(User::EVENT_BEFORE_UPDATE, function () use ($user, $key, &$seen): void {
            $stored = User::find()->select(['status', 'auth_key'])->where(['id' => $user->id])->asArray()->one();
            $seen = [(int)$stored['status'], $stored['auth_key'] !== $key, $this->tokensOf($user)];
        });
        $user->status = User::STATUS_INACTIVE;
        $this->assertTrue($user->save(false));

        $this->assertSame([User::STATUS_ACTIVE, true, 0], $seen, 'before the status is written: a new key stored, no token left');
    }

    public function testADeactivationWhoseStatusUpdateFailsLeavesAnActiveAccountWithoutItsTokens(): void
    {
        $user = $this->withToken($this->createUser('lc_failed'));
        $key = (string)$user->auth_key;
        $user->on(User::EVENT_BEFORE_UPDATE, static function (\yii\base\ModelEvent $event): void {
            $event->isValid = false;
        });
        $user->status = User::STATUS_INACTIVE;

        $this->assertFalse($user->save(false));

        $stored = User::find()->select(['status', 'auth_key'])->where(['id' => $user->id])->asArray()->one();
        $this->assertSame(User::STATUS_ACTIVE, (int)$stored['status']);
        $this->assertNotSame($key, (string)$stored['auth_key'], 'its sessions ended');
        $this->assertSame(0, $this->tokensOf($user));
    }

    public function testASaveOfTheStatusAloneSavesTheNewKeyToo(): void
    {
        $user = $this->withToken($this->createUser('lc_partial'));
        $key = (string)$user->auth_key;
        $user->status = User::STATUS_INACTIVE;
        $user->save(false, ['status']);

        $this->assertNotSame($key, (string)$this->fresh($user)->auth_key);
        $this->assertSame(0, $this->tokensOf($user));
    }

    // ── LC-15 ─────────────────────────────────────────────────────────────────

    public function testRegressionTheEditFormRefusesANewUsernameOrEmailOfABoundLdapAccount(): void
    {
        foreach (['username' => 'lc-renamed-' . uniqid(), 'email' => 'lc-' . uniqid() . '@example.com'] as $attribute => $value) {
            $user = $this->ldapUser('form_' . $attribute);
            $this->setPost(['UserForm' => $this->formOf($user, [$attribute => $value])]);

            $ctrl = $this->webController();
            $ctrl->actionUpdate((int)$user->id);

            $this->assertNull($ctrl->capturedRedirect, 'not saved');
            $form = $ctrl->capturedParams['form'] ?? null;
            $this->assertInstanceOf(UserForm::class, $form);
            $this->assertSame([sprintf(LdapManagedNames::REFUSED, $attribute)], $form->getErrors($attribute));
            $this->assertSame((string)$user->$attribute, (string)$this->fresh($user)->$attribute);
        }
    }

    public function testRegressionThePutRefusesANewUsernameOrEmailOfABoundLdapAccount(): void
    {
        $ctrl = $this->signInToTheApi();
        foreach (['username' => 'lc-renamed-' . uniqid(), 'email' => 'lc-' . uniqid() . '@example.com'] as $attribute => $value) {
            $user = $this->ldapUser('put_' . $attribute);
            $this->setBody([$attribute => $value, 'status' => User::STATUS_INACTIVE]);

            $result = $ctrl->actionUpdate((int)$user->id);

            $this->assertSame(['error' => ['message' => sprintf(LdapManagedNames::REFUSED, $attribute)]], $result);
            $this->assertSame(422, \Yii::$app->response->statusCode);
            $fresh = $this->fresh($user);
            $this->assertSame((string)$user->$attribute, (string)$fresh->$attribute);
            $this->assertSame(User::STATUS_ACTIVE, (int)$fresh->status, 'nothing is written');
        }
    }

    public function testThePutTakesTheValuesTheAccountHas(): void
    {
        $user = $this->ldapUser('put_same');
        $ctrl = $this->signInToTheApi();
        $this->setBody(['username' => (string)$user->username, 'email' => (string)$user->email, 'role' => 'operator']);

        $result = $ctrl->actionUpdate((int)$user->id);

        $this->assertArrayHasKey('data', $result, (string)json_encode($result));
    }

    public function testAnLdapAccountThatHasNotSignedInAndALocalAccountMayBeRenamed(): void
    {
        $ctrl = $this->signInToTheApi();
        foreach ([$this->ldapUser('unbound', false), $this->createUser('lc_local')] as $user) {
            $name = 'lc-renamed-' . uniqid();
            $this->setBody(['username' => $name]);

            $result = $ctrl->actionUpdate((int)$user->id);

            $this->assertArrayHasKey('data', $result, (string)json_encode($result));
            $this->assertSame($name, $this->fresh($user)->username);
        }
    }

    public function testTheEditFormShowsTheDirectoryNamesReadOnly(): void
    {
        $bound = $this->renderForm($this->ldapUser('page_bound'));
        $this->assertStringContainsString(UserForm::DIRECTORY_NOTICE, $bound);
        $this->assertMatchesRegularExpression('/<input[^>]*name="UserForm\[username\]"[^>]*readonly/', $bound);
        $this->assertMatchesRegularExpression('/<input[^>]*name="UserForm\[email\]"[^>]*readonly/', $bound);
        $this->assertStringNotContainsString('display name', $bound);

        $unbound = $this->renderForm($this->ldapUser('page_unbound', false));
        $this->assertStringContainsString(UserForm::DIRECTORY_NOTICE_UNBOUND, $unbound);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="UserForm\[username\]"[^>]*readonly/', $unbound);

        $local = $this->renderForm($this->createUser('lc_page_local'));
        $this->assertStringNotContainsString(UserForm::DIRECTORY_NOTICE, $local);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="UserForm\[email\]"[^>]*readonly/', $local);
    }

    private function renderForm(User $user): string
    {
        $ctrl = $this->webController();
        $this->setPost([]);
        \Yii::$app->set('assetManager', new AssetManager(['bundles' => false, 'basePath' => sys_get_temp_dir(), 'baseUrl' => '/assets']));
        \Yii::$app->set('view', new View());
        $previous = \Yii::$app->controller;
        \Yii::$app->controller = $ctrl;
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->setUrl('/user/update?id=' . $user->id);
        $ctrl->rendersViews = true;
        try {
            $html = $ctrl->actionUpdate((int)$user->id);
        } finally {
            \Yii::$app->controller = $previous;
        }
        $this->assertIsString($html);
        return $html;
    }
}
