<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use PHPUnit\Framework\TestCase;
use yii\base\Module;
use yii\helpers\Inflector;

/**
 * Every route a URL rule of config/web.php names resolves in Yii to a
 * controller with that action: through yii\base\Module::createController(),
 * the code the web application runs, with its controller map and
 * app\controllers.
 *
 * Regression (TR-F02 of the AD campaign): the rules sent
 * /api/v1/admin/ldap/test to the route api/v1/admin/ldap/test, which only
 * the controller map's key `api/v1/admin/ldap` named. Yii looks the map up
 * by the first segment of a route (`api`), so no such key ever matches, and
 * the documented LDAP diagnostics endpoint answered 404 in every release;
 * the tests built its controller by hand and never noticed.
 */
final class UrlRulesResolveTest extends TestCase
{
    public function testEveryRouteOfTheUrlRulesResolvesToAnAction(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $this->assertIsArray($config);
        $rules = $config['components']['urlManager']['rules'] ?? [];
        $this->assertIsArray($rules);
        $module = $this->module($config);
        $checked = 0;
        foreach ($rules as $pattern => $rule) {
            $route = is_array($rule) ? (string)($rule['route'] ?? '') : (string)$rule;
            if ($route === '' || str_contains($route, '<')) {
                continue;
            }
            $label = (is_array($rule) ? (string)($rule['pattern'] ?? $pattern) : (string)$pattern) . " → {$route}";
            $this->assertActionResolves($module, $route, $label);
            $checked++;
        }
        $this->assertGreaterThan(100, $checked, 'the rules of config/web.php were read');
    }

    /**
     * The routes of the LDAP diagnostics endpoint, by name: they failed.
     */
    public function testTheLdapDiagnosticsRouteResolves(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $this->assertIsArray($config);
        foreach (['GET', 'POST'] as $method) {
            $resolved = WebRoutes::resolve($method, '/api/v1/admin/ldap/test');
            $this->assertNotNull($resolved, "{$method} /api/v1/admin/ldap/test has a rule");
            $route = $resolved['controller'] . '/' . $resolved['action'];
            $parts = $this->module($config)->createController($route);
            $this->assertIsArray($parts, "{$method} /api/v1/admin/ldap/test: Yii resolves {$route}");
            $this->assertInstanceOf(\app\controllers\api\v1\LdapController::class, $parts[0]);
            $this->assertSame('test', $parts[1]);
        }
    }

    /**
     * regression (review of the AD campaign): the controller map's keys with
     * a slash (`api/v1/ldap`) never route, as Yii looks the map up by the
     * first segment of a route; the controllers resolve by their namespace.
     * The map is an index of them that config/web.php says is one, and each
     * key names the class Yii resolves for it: a key whose class differs
     * from its namespace path (the old `api/v1/admin/ldap`) let a reader
     * believe the map wired a route that answered 404.
     */
    public function testEveryKeyOfTheControllerMapWithASlashNamesTheClassItsNamespaceResolves(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $this->assertIsArray($config);
        $map = $config['controllerMap'] ?? [];
        $this->assertIsArray($map);
        $plain = new Module('namespace-only', \Yii::$app, ['controllerNamespace' => 'app\\controllers']);
        $checked = 0;
        foreach ($map as $id => $class) {
            if (!str_contains((string)$id, '/')) {
                continue;
            }
            $controller = $plain->createControllerByID((string)$id);
            $this->assertNotNull($controller, "controllerMap {$id}: no controller of the namespace has this ID, and the key never routes");
            $this->assertSame($class, get_class($controller), "controllerMap {$id}");
            $checked++;
        }
        $this->assertGreaterThan(20, $checked);
        $this->assertStringContainsString(
            'Yii looks the map up by the first segment of a route',
            (string)file_get_contents(dirname(__DIR__, 3) . '/config/web.php'),
            'config/web.php says that its keys with a slash route nothing',
        );
    }

    private function assertActionResolves(Module $module, string $route, string $label): void
    {
        $parts = $module->createController($route);
        $this->assertIsArray($parts, "{$label}: Yii resolves no controller");
        [$controller, $actionId] = $parts;
        $actionId = $actionId !== '' ? $actionId : $controller->defaultAction;
        $this->assertTrue(
            method_exists($controller, 'action' . Inflector::id2camel($actionId)) || isset($controller->actions()[$actionId]),
            "{$label}: " . get_class($controller) . " has no action {$actionId}",
        );
    }

    /**
     * A module that resolves routes as the web application does.
     *
     * @param array<array-key, mixed> $config
     */
    private function module(array $config): Module
    {
        $map = $config['controllerMap'] ?? [];
        return new Module('url-rules', \Yii::$app, [
            'controllerNamespace' => 'app\\controllers',
            'controllerMap' => is_array($map) ? $map : [],
        ]);
    }
}
