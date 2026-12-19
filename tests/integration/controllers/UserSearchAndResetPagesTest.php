<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use app\controllers\UserController;
use app\models\PasswordResetRequestForm;
use app\models\User;
use app\services\UserSearch;
use app\tests\integration\RestoresComponents;
use yii\data\ActiveDataProvider;
use yii\web\AssetManager;
use yii\web\View;

/**
 * Two pages of the AD campaign's surface area:
 *
 * - regression SURF-14: the users list paged by 25 and its "Filter users…"
 *   box hid rows of the page shown only, so a user past the first page (a
 *   directory adds one per sign-in) was never found. The list searches on
 *   the server: ?q= on username and email, ?auth_source=;
 * - regression SURF-15 (11): Forgot Password answered a directory user
 *   as anyone else and sent nothing, without a word of where to reset the
 *   password. While LDAP is enabled the page says so to everyone (it names
 *   no account, so it tells nobody which addresses are LDAP accounts).
 */
final class UserSearchAndResetPagesTest extends WebControllerTestCase
{
    use RestoresComponents;
    use \app\tests\integration\TeamScopeFixtures;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    protected function setUp(): void
    {
        parent::setUp();
        // The console application of the tests has no web root: asset
        // bundles are dummies (as UserControllerActionTest renders pages).
        $this->swapComponent('assetManager', new AssetManager(['bundles' => false, 'basePath' => sys_get_temp_dir(), 'baseUrl' => '/assets']));
        $this->swapComponent('view', new View());
        $params = \Yii::$app->params['ldap'] ?? null;
        $this->originalLdapParams = is_array($params) ? $params : null;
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

    /**
     * @param array<string, mixed> $query
     * @return array{0: string, 1: ActiveDataProvider}
     */
    private function usersList(array $query): array
    {
        $this->loginAs($this->createUserWithRole('surf14_web_admin', 'admin'));
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        $request->setQueryParams($query);
        $ctrl = new class ('user', \Yii::$app) extends UserController {
            /** @var array<string, mixed> */
            public array $capturedParams = [];

            public function render($view, $params = []): string
            {
                $this->capturedParams = $params;
                return '';
            }
        };
        $ctrl->actionIndex();
        $previous = \Yii::$app->controller;
        \Yii::$app->controller = $ctrl;
        try {
            $html = \Yii::$app->view->renderFile('@app/views/user/index.php', $ctrl->capturedParams);
        } finally {
            \Yii::$app->controller = $previous;
        }
        $provider = $ctrl->capturedParams['dataProvider'] ?? null;
        $this->assertInstanceOf(ActiveDataProvider::class, $provider);
        return [$html, $provider];
    }

    /**
     * @return list<string>
     */
    private function usernames(ActiveDataProvider $provider): array
    {
        return array_values(array_map(static fn ($user): string => $user instanceof User ? (string)$user->username : '', $provider->getModels()));
    }

    public function testRegressionTheUsersListFindsAUserPastTheFirstPage(): void
    {
        // The list shows the oldest first, 30 a page: the 30 fillers come
        // before the needle, so it is past the first page however many users
        // the database holds. Created the other way round, it was on the
        // first page of the CI's fresh database (2.19.0).
        for ($i = 0; $i < 30; $i++) {
            $this->createUser('surf14-web-filler-' . $i);
        }
        $needle = $this->createUser('surf14-web-needle');
        [, $all] = $this->usersList([]);
        $this->assertNotContains($needle->username, $this->usernames($all), 'precondition: not on the first page');

        [$html, $found] = $this->usersList(['q' => 'web-NEEDLE']);

        $this->assertSame([$needle->username], $this->usernames($found));
        $this->assertStringContainsString((string)$needle->username, $html);
        $this->assertMatchesRegularExpression('/<form[^>]*id="user-search"[^>]*method="get"|<form[^>]*method="get"[^>]*id="user-search"/', $html);
        $this->assertStringContainsString('value="web-NEEDLE"', $html, 'the box keeps the search');
        $this->assertStringContainsString('>Clear<', $html);
    }

    public function testASearchThatFindsNobodySaysSo(): void
    {
        [$html, $provider] = $this->usersList(['q' => 'surf14-nobody-%_']);

        $this->assertSame([], $this->usernames($provider));
        $this->assertStringContainsString('No users match this search.', $html);
    }

    public function testTheListFiltersBySource(): void
    {
        $ldap = $this->createUser('surf14-web-ldap');
        $ldap->markAsLdapManaged();
        $ldap->save(false);
        $local = $this->createUser('surf14-web-local');

        [$html, $provider] = $this->usersList(['q' => 'surf14-web-', 'auth_source' => 'ldap']);

        $this->assertSame([$ldap->username], $this->usernames($provider));
        $this->assertStringNotContainsString((string)$local->username, $html);
        $this->assertMatchesRegularExpression('/<option value="ldap" selected/', $html);
    }

    public function testASearchLongerThanTheLimitIsCut(): void
    {
        $search = UserSearch::fromQueryParams(['q' => str_repeat('a', UserSearch::MAX_QUERY + 50)]);
        $this->assertSame(UserSearch::MAX_QUERY, mb_strlen($search->q));
    }

    private function forgotPasswordPage(): string
    {
        $previous = \Yii::$app->controller;
        \Yii::$app->controller = new \app\controllers\SiteController('site', \Yii::$app);
        /** @var \yii\web\Request $request */
        $request = \Yii::$app->request;
        // ActiveForm posts back to the current URL.
        $request->setUrl('/site/forgot-password');
        try {
            return \Yii::$app->view->renderFile('@app/views/site/forgot-password.php', ['model' => new PasswordResetRequestForm()]);
        } finally {
            \Yii::$app->controller = $previous;
        }
    }

    public function testRegressionForgotPasswordSaysWhereDirectoryUsersResetTheirPassword(): void
    {
        \Yii::$app->params['ldap'] = ['enabled' => true];

        $html = $this->forgotPasswordPage();

        $this->assertStringContainsString('id="forgot-password-directory-note"', $html);
        $this->assertStringContainsString(htmlspecialchars(PasswordResetRequestForm::DIRECTORY_NOTE, ENT_QUOTES), $html);
    }

    public function testWithoutLdapForgotPasswordSaysNothingOfADirectory(): void
    {
        \Yii::$app->params['ldap'] = ['enabled' => false];
        $this->assertStringNotContainsString('forgot-password-directory-note', $this->forgotPasswordPage());
        unset(\Yii::$app->params['ldap']);
        $this->assertStringNotContainsString('forgot-password-directory-note', $this->forgotPasswordPage());
    }
}
