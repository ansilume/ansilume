<?php

declare(strict_types=1);

namespace app\tests\integration\api;

use app\models\ApiToken;
use app\models\AuditLog;
use app\models\User;
use app\services\ldap\FakeLdapClient;
use app\services\ldap\LdapConfig;
use app\services\ldap\LdapService;
use app\services\ldap\LdapSettings;
use app\tests\integration\controllers\WebControllerTestCase;
use app\tests\integration\controllers\WebRoutes;
use app\tests\integration\TeamScopeFixtures;
use yii\base\Module;
use yii\web\Controller;
use yii\web\UnauthorizedHttpException;

/**
 * GET and POST /api/v1/admin/ldap/test as a request reaches them: the URL
 * rule, the controller Yii resolves for its route, then the controller's
 * pipeline (BaseApiController::beforeAction()): no token 401, an operator or
 * a viewer 403, an admin 200 with the diagnostics.
 *
 * Regression (TR-F02 of the AD campaign): the route only a controller map
 * key with a slash named, which Yii never matches; the endpoint answered
 * 404 to everyone in every release, and the tests that built its
 * controller by hand never noticed.
 */
final class LdapApiRoutingTest extends WebControllerTestCase
{
    use TeamScopeFixtures;

    /** @var array<string, mixed>|null */
    private ?array $originalLdapParams = null;

    private ?LdapService $originalLdapService = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalLdapParams = is_array(\Yii::$app->params['ldap'] ?? null) ? (array)\Yii::$app->params['ldap'] : null;
        $this->originalLdapService = \Yii::$app->has('ldapService') ? \Yii::$app->get('ldapService') : null;
        $params = [
            'enabled' => true,
            'host' => 'dc1.example.com',
            'encryption' => 'ldaps',
            'port' => 636,
            'baseDn' => 'dc=test',
            'bindDn' => 'cn=svc,dc=test',
            'bindPassword' => 'svc-secret',
            'attrUsername' => 'uid',
            'attrUid' => 'entryUUID',
        ];
        \Yii::$app->params['ldap'] = $params;
        $svc = new LdapService();
        $svc->client = new FakeLdapClient(LdapConfig::fromArray($params));
        \Yii::$app->set('ldapService', $svc);
    }

    protected function tearDown(): void
    {
        if ($this->originalLdapParams !== null) {
            \Yii::$app->params['ldap'] = $this->originalLdapParams;
        } else {
            unset(\Yii::$app->params['ldap']);
        }
        if ($this->originalLdapService !== null) {
            \Yii::$app->set('ldapService', $this->originalLdapService);
        }
        parent::tearDown();
    }

    /**
     * The controller and action Yii resolves for $method /api/v1/admin/ldap/test.
     *
     * @return array{0: Controller, 1: string}
     */
    private function resolve(string $method): array
    {
        $resolved = WebRoutes::resolve($method, '/api/v1/admin/ldap/test');
        $this->assertNotNull($resolved, "{$method} /api/v1/admin/ldap/test has a URL rule");
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $this->assertIsArray($config);
        $module = new Module('api-routing', \Yii::$app, [
            'controllerNamespace' => 'app\\controllers',
            'controllerMap' => (array)($config['controllerMap'] ?? []),
        ]);
        $parts = $module->createController($resolved['controller'] . '/' . $resolved['action']);
        $this->assertIsArray($parts, "{$method} /api/v1/admin/ldap/test resolves to a controller in Yii");
        [$controller, $action] = $parts;
        $this->assertInstanceOf(Controller::class, $controller);
        // The pipeline of a request: the controller of the application.
        $class = get_class($controller);
        return [new $class($controller->id, \Yii::$app), $action];
    }

    private function authenticate(User $user): void
    {
        ['raw' => $raw] = ApiToken::generate((int)$user->id, 'ldap-api-routing');
        \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $raw);
    }

    public function testRegressionWithoutATokenTheEndpointAnswers401(): void
    {
        [$controller, $action] = $this->resolve('GET');
        $this->expectException(UnauthorizedHttpException::class);
        $controller->runAction($action);
    }

    public function testRegressionAnOperatorAndAViewerGet403(): void
    {
        foreach (['operator', 'viewer'] as $role) {
            \Yii::$app->response->setStatusCode(200);
            $this->authenticate($this->createUserWithRole("ldap-routing-{$role}", $role));
            [$controller, $action] = $this->resolve('GET');
            $this->assertNull($controller->runAction($action));
            $this->assertSame(403, \Yii::$app->response->statusCode, "{$role} is refused");
        }
    }

    public function testRegressionAnAdminGetsTheDiagnosticsAndItIsAudited(): void
    {
        $this->authenticate($this->createUserWithRole('ldap-routing-admin', 'admin'));
        $before = (int)AuditLog::find()->max('id');
        foreach (['GET', 'POST'] as $method) {
            \Yii::$app->response->setStatusCode(200);
            [$controller, $action] = $this->resolve($method);
            $answer = $controller->runAction($action);
            $this->assertSame(200, \Yii::$app->response->statusCode);
            $this->assertIsArray($answer);
            $connection = $answer['data']['connection'];
            $this->assertTrue($connection['service_bind']);
            $this->assertTrue($connection['base_dn_search']);
            $this->assertSame('ldaps://dc1.example.com:636', $connection['uri']);
            $this->assertSame(636, $connection['port']);
            $this->assertTrue($connection['verify_peer']);
            $this->assertSame(5, $connection['timeout']);
            $this->assertSame([], $connection['warnings']);
            $this->assertStringNotContainsString('svc-secret', (string)json_encode($answer));
        }
        $this->assertSame(
            2,
            (int)AuditLog::find()->where(['action' => AuditLog::ACTION_LDAP_TEST_PERFORMED])->andWhere(['>', 'id', $before])->count(),
        );
    }

    public function testAnAdminSeesARefusedSetting(): void
    {
        $params = (array)\Yii::$app->params['ldap'];
        $params['verifyPeer'] = 'ture';
        \Yii::$app->params['ldap'] = $params;
        $svc = new LdapService();
        $svc->client = new FakeLdapClient(LdapConfig::fromArray($params));
        \Yii::$app->set('ldapService', $svc);
        $this->authenticate($this->createUserWithRole('ldap-routing-admin2', 'admin'));
        [$controller, $action] = $this->resolve('GET');
        $answer = $controller->runAction($action);
        $this->assertIsArray($answer);
        $this->assertFalse($answer['data']['connection']['service_bind']);
        $this->assertTrue($answer['data']['connection']['verify_peer'], 'a misspelled value keeps verification on');
        $this->assertSame(sprintf(LdapSettings::VERIFY_PEER_INVALID, 'ture'), $answer['data']['connection']['error']);
    }
}
