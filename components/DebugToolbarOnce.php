<?php

declare(strict_types=1);

namespace app\components;

use yii\base\Application;
use yii\base\BootstrapInterface;
use yii\web\View;

/**
 * Renders the toolbar of the yii2-debug module (YII_ENV dev, config/web.php)
 * once per page.
 *
 * The module attaches its renderToolbar() to the view's EVENT_END_BODY on
 * every EVENT_BEFORE_ACTION of the application. A request that runs two
 * actions, the refused one and site/error for every error page (403, 404,
 * 500), attached it twice: the page carried two toolbars with the same ID
 * and two copies of its script, and the second script read the data-url of
 * the toolbar the first one had already replaced by the loaded one, found
 * none and requested "null" next to the page (GET /inventory/null, a 404
 * and a console error, depending on which answer came first).
 *
 * Before the module attaches it on each action, this handler, which runs
 * first (prepended), takes off what an earlier action of the request
 * attached, so that the page has the module's handler exactly once
 * (DebugToolbarOnceTest).
 */
final class DebugToolbarOnce implements BootstrapInterface
{
    /** The ID of the debug module in config/web.php. */
    public const MODULE = 'debug';

    /** The method of the debug module that renders the toolbar. */
    public const RENDER_METHOD = 'renderToolbar';

    /**
     * @param Application $app
     */
    public function bootstrap($app): void
    {
        $app->on(Application::EVENT_BEFORE_ACTION, static function () use ($app): void {
            $handler = [$app->getModule(self::MODULE, false), self::RENDER_METHOD];
            if (is_callable($handler)) {
                $app->getView()->off(View::EVENT_END_BODY, $handler);
            }
        }, null, false);
    }
}
