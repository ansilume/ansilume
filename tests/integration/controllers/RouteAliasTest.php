<?php

declare(strict_types=1);

namespace app\tests\integration\controllers;

use PHPUnit\Framework\TestCase;
use yii\base\Module;
use yii\helpers\Inflector;

/**
 * A route reaches a controller only by its own ID.
 *
 * Regression (GHSA-g7vq-gg3g-5pf9, yiisoft/yii2 2.0.55 and older): Yii
 * turned every `-x` of a controller ID into `X`, so a hyphen before a digit
 * made a second ID of the same controller: `e-2e/fire-schedule` reached
 * E2eController as `e2e/fire-schedule` does, past every filter that names
 * the controller by its ID. 2.0.56 answers such a route with no controller
 * (404); composer.json requires it (`~2.0.56`).
 */
final class RouteAliasTest extends TestCase
{
    public function testTheE2eControllerAnswersOnlyByItsOwnId(): void
    {
        $module = $this->module();

        $parts = $module->createController('e2e/fire-schedule');
        $this->assertIsArray($parts, 'e2e/fire-schedule resolves');
        $this->assertInstanceOf(\app\controllers\E2eController::class, $parts[0]);

        $this->assertFalse($module->createController('e-2e/fire-schedule'), 'e-2e is no ID of E2eController');
    }

    /**
     * Every controller whose ID holds a digit: the ID with a hyphen before
     * each digit names no controller.
     */
    public function testNoControllerAnswersToAHyphenBeforeADigit(): void
    {
        $module = $this->module();
        $checked = 0;
        foreach ($this->controllerIds() as $id) {
            $alias = (string)preg_replace('/(?<=[a-z])(\d)/', '-$1', $id);
            if ($alias === $id) {
                continue;
            }
            $this->assertNotNull($module->createControllerByID($id), "{$id} resolves");
            $this->assertNull($module->createControllerByID($alias), "{$alias} is no ID of the controller {$id}");
            $checked++;
        }
        $this->assertGreaterThan(0, $checked, 'a controller with a digit in its ID was checked');
    }

    /**
     * The IDs of the controllers directly in app\controllers.
     *
     * @return list<string>
     */
    private function controllerIds(): array
    {
        $ids = [];
        foreach ((array)glob(dirname(__DIR__, 3) . '/controllers/*Controller.php') as $file) {
            $ids[] = Inflector::camel2id(substr(basename((string)$file), 0, -strlen('Controller.php')));
        }

        return $ids;
    }

    private function module(): Module
    {
        return new Module('route-alias', \Yii::$app, ['controllerNamespace' => 'app\\controllers']);
    }
}
