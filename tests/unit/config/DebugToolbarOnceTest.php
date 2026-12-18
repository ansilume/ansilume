<?php

declare(strict_types=1);

namespace app\tests\unit\config;

use app\components\DebugToolbarOnce;
use PHPUnit\Framework\TestCase;
use yii\base\Application;
use yii\base\Module;
use yii\web\View;

/**
 * Regression: every error page of a dev stack (YII_ENV dev) carried the
 * toolbar of the yii2-debug module twice, as an error page runs two actions
 * (the refused one and site/error) and the module attaches its toolbar on
 * each. The second copy of its script requested "null" next to the page
 * (GET /inventory/null, a 404 and a console error of the browser), which
 * failed the viewer's page crawl of the E2E suite
 * (tests/e2e/tests/navigation/crawl-rbac.spec.ts) now and then.
 *
 * The debug module hooks every event of its process, and only the YII_ENV
 * dev branch of config/web.php loads it, so a child PHP process builds a web
 * application with the debug module and the bootstrap list of that branch,
 * runs two actions and renders the end of a page body.
 */
class DebugToolbarOnceTest extends TestCase
{
    /**
     * Arguments: the repository root, and "all" (the bootstrap list of
     * config/web.php with YII_ENV dev: the debug module and every class
     * there) or "module" (the debug module alone, as up to the fix). Prints
     * how many toolbars and toolbar scripts the end of the body holds after
     * each number of actions, as JSON.
     */
    private const PROBE = <<<'PHP'
        <?php

        declare(strict_types=1);

        define('YII_ENV', 'dev');
        define('YII_DEBUG', false);
        $root = $argv[1];
        require $root . '/vendor/autoload.php';
        require $root . '/vendor/yiisoft/yii2/Yii.php';
        $web = require $root . '/config/web.php';
        $bootstrap = array_values(array_filter(
            $web['bootstrap'],
            static fn ($entry): bool => $entry === 'debug' || ($argv[2] === 'all' && is_string($entry) && str_contains($entry, '\\'))
        ));
        $_SERVER = array_merge($_SERVER, [
            'SCRIPT_FILENAME' => $root . '/web/index.php',
            'SCRIPT_NAME' => '/index.php',
            'REQUEST_URI' => '/inventory/create',
            'HTTP_HOST' => 'localhost',
            'REQUEST_METHOD' => 'GET',
        ]);
        $runtime = sys_get_temp_dir() . '/ansilume-debug-toolbar-' . getmypid();
        $app = new \yii\web\Application([
            'id' => 'debug-toolbar-probe',
            'basePath' => $root,
            'vendorPath' => $root . '/vendor',
            'runtimePath' => $runtime,
            'bootstrap' => $bootstrap,
            'modules' => ['debug' => $web['modules']['debug']],
            'components' => [
                'request' => ['cookieValidationKey' => 'debug-toolbar-probe'],
                'urlManager' => ['enablePrettyUrl' => true, 'showScriptName' => false],
            ],
        ]);
        // No debug data written: the probe renders, it serves no request.
        $app->getLog()->targets = [];
        $controller = new \yii\web\Controller('site', $app);
        $counts = [];
        foreach (['refused', 'error'] as $number => $id) {
            $app->trigger(\yii\base\Application::EVENT_BEFORE_ACTION, new \yii\base\ActionEvent(new \yii\base\Action($id, $controller)));
            ob_start();
            $app->getView()->trigger(\yii\web\View::EVENT_END_BODY);
            $html = (string)ob_get_clean();
            $counts[$number + 1] = [
                'toolbars' => substr_count($html, 'id="yii-debug-toolbar"'),
                'scripts' => substr_count($html, "getAttribute('data-url')"),
            ];
        }
        echo json_encode(['bootstrap' => $bootstrap, 'counts' => $counts]);

        PHP;

    /**
     * An error page runs the refused action and site/error: with the
     * bootstrap list of config/web.php its body ends with one toolbar and
     * one copy of its script.
     */
    public function testAnErrorPageOfTheDevStackHasOneToolbar(): void
    {
        $result = $this->probe('all');

        $this->assertContains(DebugToolbarOnce::class, $result['bootstrap'], 'config/web.php bootstraps DebugToolbarOnce with YII_ENV dev');
        $this->assertSame(['toolbars' => 1, 'scripts' => 1], $result['counts'][1], 'a page of one action');
        $this->assertSame(['toolbars' => 1, 'scripts' => 1], $result['counts'][2], 'an error page, which runs two actions');
    }

    /**
     * The probe sees the fault it guards against: the debug module alone
     * renders the toolbar once per action. Should yii2-debug stop doing so,
     * this fails, and DebugToolbarOnce can go.
     */
    public function testTheDebugModuleAloneRendersTheToolbarOncePerAction(): void
    {
        $result = $this->probe('module');

        $this->assertSame(['debug'], $result['bootstrap']);
        $this->assertSame(['toolbars' => 1, 'scripts' => 1], $result['counts'][1]);
        $this->assertSame(['toolbars' => 2, 'scripts' => 2], $result['counts'][2]);
    }

    /**
     * The handler, attached before every other handler of the event (the
     * debug module's included, whatever the bootstrap order), takes off the
     * toolbar an earlier action of the request attached and leaves every
     * other handler of the end of the body.
     */
    public function testEachActionTakesOffTheToolbarOfTheActionBefore(): void
    {
        $view = new View();
        $module = $this->debugModule();
        $kept = static function (): void {
        };
        $toolbar = [$module, DebugToolbarOnce::RENDER_METHOD];
        $this->assertIsCallable($toolbar);
        $view->on(View::EVENT_END_BODY, $kept);
        $view->on(View::EVENT_END_BODY, $toolbar);
        $attached = $this->bootstrap($view, $module);

        $this->assertSame(Application::EVENT_BEFORE_ACTION, $attached['name']);
        $this->assertFalse($attached['append'], 'prepended, so that it runs before the module attaches the toolbar again');
        ($attached['handler'])();

        $this->assertFalse($view->off(View::EVENT_END_BODY, $toolbar), 'the toolbar is off');
        $this->assertTrue($view->off(View::EVENT_END_BODY, $kept), 'another handler stays');
    }

    /** Without the debug module (no YII_ENV dev) the handler changes nothing. */
    public function testWithoutTheDebugModuleNothingChanges(): void
    {
        $view = new View();
        $kept = static function (): void {
        };
        $view->on(View::EVENT_END_BODY, $kept);
        $attached = $this->bootstrap($view, null);

        ($attached['handler'])();

        $this->assertTrue($view->off(View::EVENT_END_BODY, $kept));
    }

    /**
     * Bootstraps DebugToolbarOnce on an application double whose view is
     * `$view` and whose loaded debug module is `$module`; what it attached.
     *
     * @return array{name: string, handler: callable, append: bool}
     */
    private function bootstrap(View $view, ?Module $module): array
    {
        $attached = [];
        $app = $this->createMock(Application::class);
        $app->method('getView')->willReturn($view);
        $app->method('getModule')->willReturnCallback(
            static fn (string $id, bool $load = true): ?Module => $id === DebugToolbarOnce::MODULE && !$load ? $module : null
        );
        $app->expects($this->once())->method('on')->willReturnCallback(
            static function (string $name, callable $handler, mixed $data = null, bool $append = true) use (&$attached): void {
                $attached = ['name' => $name, 'handler' => $handler, 'append' => $append];
            }
        );

        (new DebugToolbarOnce())->bootstrap($app);

        $this->assertArrayHasKey('handler', $attached, 'DebugToolbarOnce attached a handler');
        /** @var array{name: string, handler: callable, append: bool} $attached */
        return $attached;
    }

    /** A module with the debug module's ID and its renderToolbar(). */
    private function debugModule(): Module
    {
        return new class (DebugToolbarOnce::MODULE) extends Module {
            public function renderToolbar(): void
            {
            }
        };
    }

    /**
     * Runs the probe as a child PHP process.
     *
     * @return array{bootstrap: list<mixed>, counts: array<int, array<string, int>>}
     */
    private function probe(string $bootstrap): array
    {
        $root = dirname(__DIR__, 3);
        $probe = tempnam(sys_get_temp_dir(), 'ansilume-debug-toolbar-');
        $this->assertIsString($probe);
        try {
            file_put_contents($probe, self::PROBE);
            $process = proc_open(
                [PHP_BINARY, $probe, $root, $bootstrap],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $root,
                getenv()
            );
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $stdout = (string)stream_get_contents($pipes[1]);
            $stderr = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "the probe failed: {$stderr}");
        } finally {
            unlink($probe);
        }
        $result = json_decode($stdout, true);
        $this->assertIsArray($result, "the probe printed JSON: {$stdout}");
        $this->assertIsArray($result['bootstrap'] ?? null);
        $this->assertIsArray($result['counts'] ?? null);

        /** @var array{bootstrap: list<mixed>, counts: array<int, array<string, int>>} $result */
        return $result;
    }
}
