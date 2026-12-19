<?php

declare(strict_types=1);

namespace app\tests\integration\models;

use app\models\LoginForm;
use app\models\User;
use app\models\UserForm;
use app\services\RoleGrantPolicy;
use app\tests\integration\DbTestCase;

/**
 * regression (review of the AD campaign): the sign-in trims the typed
 * username since the campaign, and an account named only equal but for its
 * case signs in, so a local account that the user form or the API saved
 * with blanks around its name up to 2.18.0 (`bob ` pasted) signed in no
 * more: the column's collation found `bob ` for `bob`, and the name did not
 * compare equal. Such an account signs in again, by its name with or
 * without the blanks, and the form no longer stores them.
 */
final class LoginFormStoredBlanksTest extends DbTestCase
{
    /** A test value, not a secret. */
    private const PASSWORD = 'stored-blanks-pass-4711';

    private function localAccount(string $username): User
    {
        $user = new User();
        $user->username = $username;
        $user->email = 'sb-' . uniqid() . '@example.test';
        $user->setPassword(self::PASSWORD);
        $user->status = User::STATUS_ACTIVE;
        $user->save(false);
        $this->assertSame($username, User::find()->select('username')->where(['id' => $user->id])->scalar(), 'stored as 2.18.0 stored it');
        return $user;
    }

    private function signIn(string $username, string $password = self::PASSWORD): LoginForm
    {
        $form = new LoginForm();
        $form->username = $username;
        $form->password = $password;
        $form->validate();
        return $form;
    }

    public function testRegressionAnAccountStoredWithATrailingBlankSignsInWithAndWithoutIt(): void
    {
        $name = 'sb-trail-' . uniqid();
        $user = $this->localAccount($name . ' ');

        foreach ([$name, $name . ' ', ' ' . strtoupper($name) . '  '] as $typed) {
            $form = $this->signIn($typed);
            $this->assertFalse($form->hasErrors(), "'{$typed}' signs in");
            $this->assertSame((int)$user->id, (int)$form->getUserModel()?->id);
        }
        $this->assertTrue($this->signIn($name, 'wrong-password')->hasErrors(), 'A wrong password is still refused.');
    }

    public function testRegressionAnAccountStoredWithALeadingBlankSignsInAsTyped(): void
    {
        $name = 'sb-lead-' . uniqid();
        $user = $this->localAccount(' ' . $name);

        $form = $this->signIn(' ' . $name);
        $this->assertFalse($form->hasErrors());
        $this->assertSame((int)$user->id, (int)$form->getUserModel()?->id);
    }

    public function testTheNameAsTypedNamesItsOwnAccountBeforeTheTrimmedOne(): void
    {
        $name = 'sb-both-' . uniqid();
        $plain = $this->localAccount($name);
        $padded = $this->localAccount(' ' . $name);

        $this->assertSame((int)$padded->id, (int)$this->signIn(' ' . $name)->getUserModel()?->id);
        $this->assertSame((int)$plain->id, (int)$this->signIn($name)->getUserModel()?->id);
    }

    public function testANameOfBlanksOnlyNamesNoAccount(): void
    {
        $form = new LoginForm();
        $form->username = '   ';
        $form->password = self::PASSWORD;
        $this->assertFalse($form->validate());
        $this->assertNull($form->getNamedAccount());
    }

    public function testRegressionTheNewUserFormStoresTheUsernameWithoutBlanks(): void
    {
        /** @var \yii\rbac\ManagerInterface $auth */
        $auth = \Yii::$app->authManager;
        if ($auth->getRole('viewer') === null) {
            $auth->add($auth->createRole('viewer'));
        }
        $name = 'sb-form-' . uniqid();
        $form = new UserForm(new RoleGrantPolicy($auth, new User(['is_superadmin' => true])));
        $this->assertTrue($form->load(['UserForm' => [
            'username' => ' ' . $name . ' ',
            'email' => $name . '@example.test',
            'password' => self::PASSWORD,
            'role' => 'viewer',
            'status' => (string)User::STATUS_ACTIVE,
        ]]));
        $this->assertTrue($form->save(), json_encode($form->getErrors(), JSON_THROW_ON_ERROR));

        $this->assertSame($name, User::find()->select('username')->where(['email' => $name . '@example.test'])->scalar());
    }
}
