<?php

declare(strict_types=1);

$params = require __DIR__ . '/params.php';
$services = require __DIR__ . '/services.php';
// Every Redis connection (cache, session, queue) shares host, port, db and the
// optional REDIS_PASSWORD; see app\components\RedisSettings.
$redis = \app\components\RedisSettings::fromEnvironment($_ENV)->connectionConfig();
$db = require __DIR__ . '/db.php';

$config = [
    'id' => 'ansilume',
    'name' => 'Ansilume',
    'basePath' => dirname(__DIR__),
    // notificationDispatcher: the channels of notification templates are
    // checked when the application starts (config/services.php), so a wrong
    // definition answers every request with a 500 instead of only the pages
    // that use them. config/console.php as well.
    'bootstrap' => ['log', 'notificationDispatcher'],
    // Every 'integer', 'number' and 'double' rule is a WholeNumberValidator:
    // Yii's NumberValidator reads a float as its text of 14 digits and took
    // 2.9999999999999996 (text "3") for a whole number, which the column's
    // typecast then cut to 2. config/console.php and config/test.php as well.
    'container' => [
        'definitions' => [
            \yii\validators\NumberValidator::class => \app\components\WholeNumberValidator::class,
        ],
    ],
    // An index of the API controllers, not their routing:
    // Yii looks the map up by the first segment of a route (`api`), so a key
    // with a slash never matches, and app\controllers\api\v1\<Name>Controller
    // resolves by its namespace. Each key names the class its namespace resolves
    // (UrlRulesResolveTest); a controller whose class name differs from its
    // route needs a URL rule to the route of its class, not a key here.
    'controllerMap' => [
        'api/v1/jobs' => 'app\controllers\api\v1\JobsController',
        'api/v1/job-templates' => 'app\controllers\api\v1\JobTemplatesController',
        'api/v1/projects' => 'app\controllers\api\v1\ProjectsController',
        'api/v1/inventories' => 'app\controllers\api\v1\InventoriesController',
        'api/v1/credentials' => 'app\controllers\api\v1\CredentialsController',
        'api/v1/credential-assignments' => 'app\controllers\api\v1\CredentialAssignmentsController',
        'api/v1/project-vault' => 'app\controllers\api\v1\ProjectVaultController',
        'api/v1/project-files' => 'app\controllers\api\v1\ProjectFilesController',
        'api/v1/schedules' => 'app\controllers\api\v1\SchedulesController',
        'api/v1/notification-templates' => 'app\controllers\api\v1\NotificationTemplatesController',
        'api/v1/analytics' => 'app\controllers\api\v1\AnalyticsController',
        'api/v1/approval-rules' => 'app\controllers\api\v1\ApprovalRulesController',
        'api/v1/approvals' => 'app\controllers\api\v1\ApprovalsController',
        'api/v1/workflow-templates' => 'app\controllers\api\v1\WorkflowTemplatesController',
        'api/v1/workflow-steps' => 'app\controllers\api\v1\WorkflowStepsController',
        'api/v1/trigger-tokens' => 'app\controllers\api\v1\TriggerTokensController',
        'api/v1/workflow-jobs' => 'app\controllers\api\v1\WorkflowJobsController',
        'api/v1/roles' => 'app\controllers\api\v1\RolesController',
        'api/v1/profile' => 'app\controllers\api\v1\ProfileController',
        'api/v1/runner-groups' => 'app\controllers\api\v1\RunnerGroupsController',
        'api/v1/runners' => 'app\controllers\api\v1\RunnersController',
        'api/v1/teams' => 'app\controllers\api\v1\TeamsController',
        'api/v1/users' => 'app\controllers\api\v1\UsersController',
        'api/v1/webhooks' => 'app\controllers\api\v1\WebhooksController',
        'api/v1/audit-logs' => 'app\controllers\api\v1\AuditLogsController',
        'api/v1/ldap' => 'app\controllers\api\v1\LdapController',
        'api/v1/system' => 'app\controllers\api\v1\SystemController',
        'runner-api' => 'app\controllers\api\runner\JobsController',
        'runner-register' => 'app\controllers\api\runner\RegisterController',
    ],
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm' => '@vendor/npm-asset',
    ],
    'components' => [
        'request' => [
            'cookieValidationKey' => $_ENV['COOKIE_VALIDATION_KEY'] ?? '',
            'baseUrl' => '',
            // The proxies whose X-Forwarded-For names the client (TRUSTED_PROXIES,
            // TrustedProxies): none unless set, so that a header a client sent
            // itself is never believed.
            'trustedHosts' => \app\components\TrustedProxies::trustedHosts((string)($_ENV['TRUSTED_PROXIES'] ?? '')),
            'parsers' => [
                'application/json' => 'yii\web\JsonParser',
            ],
        ],
        'response' => [
            'on beforeSend' => static function (\yii\base\Event $event): void {
                /** @var \yii\web\Response $response */
                $response = $event->sender;
                $headers = $response->headers;
                // Clickjacking protection
                $headers->set('X-Frame-Options', 'SAMEORIGIN');
                // MIME sniffing protection
                $headers->set('X-Content-Type-Options', 'nosniff');
                // Limit cross-origin referrer leakage
                $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
                // Basic Permissions-Policy — block powerful features by default
                $headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=(), payment=()');
                // HSTS is set by nginx only on https; app-level header is harmless on http (browsers ignore it)
                if (\Yii::$app->request->isSecureConnection) {
                    $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
                }
            },
        ],
        'cache' => [
            'class' => 'yii\redis\Cache',
            'redis' => $redis,
            // Single Redis node. Auto-detection sends CLUSTER INFO and swallows
            // any error, including a failed AUTH, which then surfaces later as
            // a misleading NOAUTH instead of the real authentication error.
            'forceClusterMode' => false,
        ],
        'session' => [
            // Written back only when a request changed it: two requests that
            // overlap no longer lose a flash or bring back a destroyed session.
            'class' => \app\components\RedisSession::class,
            'redis' => $redis,
            'cookieParams' => [
                'httponly' => true,
                'secure' => filter_var(getenv('SESSION_COOKIE_SECURE'), FILTER_VALIDATE_BOOLEAN),
                'samesite' => 'Lax',
                'path' => '/',
            ],
            // 12h idle timeout; resets on every request
            'timeout' => (int)(getenv('SESSION_TIMEOUT') ?: 43200),
        ],
        'user' => [
            'identityClass' => 'app\models\User',
            'enableAutoLogin' => true,
            'loginUrl' => ['site/login'],
        ],
        'errorHandler' => [
            // Logs an uncaught database error without its message, which
            // carries the SQL statement with its values.
            'class' => \app\components\WebErrorHandler::class,
            'errorAction' => 'site/error',
        ],
        'mailer' => [
            'class' => 'yii\symfonymailer\Mailer',
            'viewPath' => '@app/mail',
            'htmlLayout' => '@app/mail/layouts/html',
            'textLayout' => '@app/mail/layouts/text',
            'useFileTransport' => empty($_ENV['SMTP_HOST']),
            // Without SMTP_HOST no transport at all: the mailer builds one of every
            // array it is given, and [] threw, so no mail reached a file
            // (tests/unit/config/OptionalVariablesConfigTest.php).
            ...(empty($_ENV['SMTP_HOST']) ? [] : ['transport' => array_filter([
                'scheme' => ($_ENV['SMTP_ENCRYPTION'] ?? '') === 'ssl' ? 'smtps' : 'smtp',
                'host' => $_ENV['SMTP_HOST'],
                'port' => (int)($_ENV['SMTP_PORT'] ?? 587),
                // Optional, as for a relay that takes mail without a password
                // (tests/unit/config/OptionalVariablesConfigTest.php).
                'username' => ($_ENV['SMTP_USER'] ?? '') ?: null,
                'password' => ($_ENV['SMTP_PASSWORD'] ?? '') ?: null,
            ])]),
        ],
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            'targets' => [
                [
                    // Yii's FileTarget, except that an exception logged as such
                    // (\Yii::error($e)) with a database error in its chain is
                    // written without its message, which carries the SQL
                    // statement with its values.
                    'class' => \app\components\RedactingFileTarget::class,
                    'levels' => ['error', 'warning'],
                    // Never dump request/environment context ($_SERVER contains
                    // APP_SECRET_KEY, DB_PASSWORD, ...) into the log file.
                    'logVars' => [],
                    // [IP][user ID]. Yii's default prefix adds the session ID,
                    // which would let anyone who reads app.log take over sessions.
                    'prefix' => [\app\components\LogPrefix::class, 'ipAndUser'],
                ],
            ],
        ],
        'db' => $db,
        // Every signed-in user holds the default role viewer. AuthManager
        // gives it to user IDs that name a user only, never to a visitor who
        // has not signed in (user ID null).
        'authManager' => [
            'class' => 'app\components\AuthManager',
            'defaultRoles' => ['viewer'],
        ],
        ...$services,
        'queue' => [
            'class' => 'yii\queue\redis\Queue',
            // Only Ansilume's own job classes may be unserialized from Redis.
            'serializer' => \app\components\AllowlistQueueSerializer::class,
            'redis' => $redis,
            'channel' => 'ansilume-queue',
            'ttr' => 3600,
        ],
        // The notification queue, as config/console.php defines it: the web
        // pushes the deliveries of notification templates, and the
        // notification-worker of the console runs them.
        'notificationQueue' => [
            'class' => 'yii\queue\redis\Queue',
            // Only Ansilume's own job classes may be unserialized from Redis.
            'serializer' => \app\components\AllowlistQueueSerializer::class,
            'redis' => $redis,
            'channel' => 'ansilume-notifications',
            'ttr' => 120,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'enableStrictParsing' => false,
            'rules' => [
                '' => 'site/index',
                'login' => 'site/login',
                'logout' => 'site/logout',
                'forgot-password' => 'site/forgot-password',
                'reset-password' => 'site/reset-password',
                'verify-totp' => 'site/verify-totp',
                // API v1
                ['pattern' => 'api/v1/jobs/<id:\d+>/cancel', 'route' => 'api/v1/jobs/cancel', 'verb' => 'POST'],
                ['pattern' => 'api/v1/jobs/<id:\d+>/artifacts/download-all', 'route' => 'api/v1/jobs/download-all-artifacts', 'verb' => 'GET'],
                ['pattern' => 'api/v1/jobs/<id:\d+>/artifacts/<artifact_id:\d+>/download', 'route' => 'api/v1/jobs/download-artifact', 'verb' => 'GET'],
                ['pattern' => 'api/v1/jobs/<id:\d+>/artifacts/<artifact_id:\d+>/content', 'route' => 'api/v1/jobs/artifact-content', 'verb' => 'GET'],
                ['pattern' => 'api/v1/jobs/<id:\d+>/artifacts', 'route' => 'api/v1/jobs/artifacts', 'verb' => 'GET'],
                ['pattern' => 'api/v1/jobs/<id:\d+>', 'route' => 'api/v1/jobs/view'],
                ['pattern' => 'api/v1/jobs', 'route' => 'api/v1/jobs/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/jobs', 'route' => 'api/v1/jobs/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/job-templates/<id:\d+>', 'route' => 'api/v1/job-templates/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/job-templates/<id:\d+>', 'route' => 'api/v1/job-templates/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/job-templates/<id:\d+>', 'route' => 'api/v1/job-templates/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/job-templates/<id:\d+>/trigger-token', 'route' => 'api/v1/trigger-tokens/generate-for-job-template', 'verb' => 'POST'],
                ['pattern' => 'api/v1/job-templates/<id:\d+>/trigger-token', 'route' => 'api/v1/trigger-tokens/revoke-for-job-template', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/job-templates', 'route' => 'api/v1/job-templates/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/job-templates', 'route' => 'api/v1/job-templates/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/projects/<id:\d+>/sync', 'route' => 'api/v1/projects/sync', 'verb' => 'POST'],
                ['pattern' => 'api/v1/projects/<id:\d+>/lint', 'route' => 'api/v1/projects/lint', 'verb' => 'POST'],
                ['pattern' => 'api/v1/projects/<id:\d+>/vault', 'route' => 'api/v1/project-vault/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/projects/<id:\d+>/vault/scan', 'route' => 'api/v1/project-vault/scan', 'verb' => 'POST'],
                ['pattern' => 'api/v1/projects/<id:\d+>/files', 'route' => 'api/v1/project-files/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/projects/<id:\d+>/files/content', 'route' => 'api/v1/project-files/content', 'verb' => 'GET'],
                ['pattern' => 'api/v1/projects/<id:\d+>', 'route' => 'api/v1/projects/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/projects/<id:\d+>', 'route' => 'api/v1/projects/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/projects/<id:\d+>', 'route' => 'api/v1/projects/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/projects', 'route' => 'api/v1/projects/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/projects', 'route' => 'api/v1/projects/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/inventories/<id:\d+>', 'route' => 'api/v1/inventories/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/inventories/<id:\d+>', 'route' => 'api/v1/inventories/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/inventories/<id:\d+>', 'route' => 'api/v1/inventories/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/inventories', 'route' => 'api/v1/inventories/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/inventories', 'route' => 'api/v1/inventories/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/credentials/<id:\d+>/job-templates', 'route' => 'api/v1/credential-assignments/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/credentials/<id:\d+>/job-templates', 'route' => 'api/v1/credential-assignments/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/credentials/<id:\d+>', 'route' => 'api/v1/credentials/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/credentials/<id:\d+>', 'route' => 'api/v1/credentials/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/credentials/<id:\d+>', 'route' => 'api/v1/credentials/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/credentials', 'route' => 'api/v1/credentials/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/credentials', 'route' => 'api/v1/credentials/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/schedules/<id:\d+>/toggle', 'route' => 'api/v1/schedules/toggle', 'verb' => 'POST'],
                ['pattern' => 'api/v1/schedules/<id:\d+>', 'route' => 'api/v1/schedules/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/schedules/<id:\d+>', 'route' => 'api/v1/schedules/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/schedules/<id:\d+>', 'route' => 'api/v1/schedules/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/schedules', 'route' => 'api/v1/schedules/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/schedules', 'route' => 'api/v1/schedules/create', 'verb' => 'POST'],
                // Notification templates API
                ['pattern' => 'api/v1/notification-templates/<id:\d+>/test', 'route' => 'api/v1/notification-templates/test', 'verb' => 'POST'],
                ['pattern' => 'api/v1/notification-templates/<id:\d+>/deliveries', 'route' => 'api/v1/notification-templates/deliveries', 'verb' => 'GET'],
                ['pattern' => 'api/v1/notification-templates/<id:\d+>', 'route' => 'api/v1/notification-templates/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/notification-templates/<id:\d+>', 'route' => 'api/v1/notification-templates/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/notification-templates/<id:\d+>', 'route' => 'api/v1/notification-templates/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/notification-templates', 'route' => 'api/v1/notification-templates/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/notification-templates', 'route' => 'api/v1/notification-templates/create', 'verb' => 'POST'],
                // Approval rules API
                ['pattern' => 'api/v1/approval-rules/<id:\d+>', 'route' => 'api/v1/approval-rules/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/approval-rules/<id:\d+>', 'route' => 'api/v1/approval-rules/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/approval-rules/<id:\d+>', 'route' => 'api/v1/approval-rules/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/approval-rules', 'route' => 'api/v1/approval-rules/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/approval-rules', 'route' => 'api/v1/approval-rules/create', 'verb' => 'POST'],
                // Approvals API
                ['pattern' => 'api/v1/approvals/<id:\d+>/approve', 'route' => 'api/v1/approvals/approve', 'verb' => 'POST'],
                ['pattern' => 'api/v1/approvals/<id:\d+>/reject', 'route' => 'api/v1/approvals/reject', 'verb' => 'POST'],
                ['pattern' => 'api/v1/approvals/<id:\d+>', 'route' => 'api/v1/approvals/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/approvals', 'route' => 'api/v1/approvals/index', 'verb' => 'GET'],
                // Workflow templates API
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/launch', 'route' => 'api/v1/workflow-templates/launch', 'verb' => 'POST'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>', 'route' => 'api/v1/workflow-templates/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>', 'route' => 'api/v1/workflow-templates/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>', 'route' => 'api/v1/workflow-templates/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/trigger-token', 'route' => 'api/v1/trigger-tokens/generate-for-workflow-template', 'verb' => 'POST'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/trigger-token', 'route' => 'api/v1/trigger-tokens/revoke-for-workflow-template', 'verb' => 'DELETE'],
                // One step of a workflow template at a time (WorkflowStepsController)
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/steps/<stepId:\d+>/move', 'route' => 'api/v1/workflow-steps/move', 'verb' => 'POST'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/steps/<stepId:\d+>', 'route' => 'api/v1/workflow-steps/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/steps/<stepId:\d+>', 'route' => 'api/v1/workflow-steps/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/workflow-templates/<id:\d+>/steps', 'route' => 'api/v1/workflow-steps/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/workflow-templates', 'route' => 'api/v1/workflow-templates/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/workflow-templates', 'route' => 'api/v1/workflow-templates/create', 'verb' => 'POST'],
                // Roles API
                ['pattern' => 'api/v1/roles/<name:[a-z][a-z0-9_-]*>', 'route' => 'api/v1/roles/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/roles/<name:[a-z][a-z0-9_-]*>', 'route' => 'api/v1/roles/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/roles/<name:[a-z][a-z0-9_-]*>', 'route' => 'api/v1/roles/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/roles', 'route' => 'api/v1/roles/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/roles', 'route' => 'api/v1/roles/create', 'verb' => 'POST'],
                ['pattern' => 'api/v1/permissions', 'route' => 'api/v1/roles/permissions', 'verb' => 'GET'],
                ['pattern' => 'api/v1/profile/change-password', 'route' => 'api/v1/profile/change-password', 'verb' => 'POST'],
                // Runner groups API
                ['pattern' => 'api/v1/runner-groups/<id:\d+>', 'route' => 'api/v1/runner-groups/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/runner-groups/<id:\d+>', 'route' => 'api/v1/runner-groups/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/runner-groups/<id:\d+>', 'route' => 'api/v1/runner-groups/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/runner-groups', 'route' => 'api/v1/runner-groups/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/runner-groups', 'route' => 'api/v1/runner-groups/create', 'verb' => 'POST'],
                // Runners API
                ['pattern' => 'api/v1/runners/<id:\d+>/move', 'route' => 'api/v1/runners/move', 'verb' => 'POST'],
                ['pattern' => 'api/v1/runners/<id:\d+>/regenerate-token', 'route' => 'api/v1/runners/regenerate-token', 'verb' => 'POST'],
                ['pattern' => 'api/v1/runners/<id:\d+>', 'route' => 'api/v1/runners/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/runners/<id:\d+>', 'route' => 'api/v1/runners/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/runners', 'route' => 'api/v1/runners/index', 'verb' => 'GET'],
                // Teams API
                ['pattern' => 'api/v1/teams/<id:\d+>/members/<userId:\d+>', 'route' => 'api/v1/teams/remove-member', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/teams/<id:\d+>/members', 'route' => 'api/v1/teams/add-member', 'verb' => 'POST'],
                ['pattern' => 'api/v1/teams/<id:\d+>/projects/<projectId:\d+>', 'route' => 'api/v1/teams/remove-project', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/teams/<id:\d+>/projects', 'route' => 'api/v1/teams/add-project', 'verb' => 'POST'],
                ['pattern' => 'api/v1/teams/<id:\d+>', 'route' => 'api/v1/teams/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/teams/<id:\d+>', 'route' => 'api/v1/teams/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/teams/<id:\d+>', 'route' => 'api/v1/teams/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/teams', 'route' => 'api/v1/teams/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/teams', 'route' => 'api/v1/teams/create', 'verb' => 'POST'],
                // Users API
                ['pattern' => 'api/v1/users/<id:\d+>', 'route' => 'api/v1/users/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/users/<id:\d+>', 'route' => 'api/v1/users/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/users/<id:\d+>', 'route' => 'api/v1/users/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/users', 'route' => 'api/v1/users/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/users', 'route' => 'api/v1/users/create', 'verb' => 'POST'],
                // Webhooks API
                ['pattern' => 'api/v1/webhooks/<id:\d+>', 'route' => 'api/v1/webhooks/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/webhooks/<id:\d+>', 'route' => 'api/v1/webhooks/update', 'verb' => 'PUT'],
                ['pattern' => 'api/v1/webhooks/<id:\d+>', 'route' => 'api/v1/webhooks/delete', 'verb' => 'DELETE'],
                ['pattern' => 'api/v1/webhooks', 'route' => 'api/v1/webhooks/index', 'verb' => 'GET'],
                ['pattern' => 'api/v1/webhooks', 'route' => 'api/v1/webhooks/create', 'verb' => 'POST'],
                // Audit logs API
                ['pattern' => 'api/v1/audit-logs/<id:\d+>', 'route' => 'api/v1/audit-logs/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/audit-logs', 'route' => 'api/v1/audit-logs/index', 'verb' => 'GET'],
                // LDAP admin API. The route names app\controllers\api\v1\LdapController
                // by its namespace: a controllerMap key with a slash never matches
                // (Yii looks the map up by the first segment, `api`), so up to 2.18.0
                // the route api/v1/admin/ldap/test answered 404 (UrlRulesResolveTest).
                ['pattern' => 'api/v1/admin/ldap/test', 'route' => 'api/v1/ldap/test', 'verb' => 'GET'],
                ['pattern' => 'api/v1/admin/ldap/test', 'route' => 'api/v1/ldap/test', 'verb' => 'POST'],
                // System info API
                ['pattern' => 'api/v1/system/artifact-stats', 'route' => 'api/v1/system/artifact-stats', 'verb' => 'GET'],
                // System info (web)
                ['pattern' => 'system/artifact-stats', 'route' => 'system/artifact-stats', 'verb' => 'GET'],
                // Workflow jobs API
                ['pattern' => 'api/v1/workflow-jobs/<id:\d+>/cancel', 'route' => 'api/v1/workflow-jobs/cancel', 'verb' => 'POST'],
                ['pattern' => 'api/v1/workflow-jobs/<id:\d+>/resume', 'route' => 'api/v1/workflow-jobs/resume', 'verb' => 'POST'],
                ['pattern' => 'api/v1/workflow-jobs/<id:\d+>', 'route' => 'api/v1/workflow-jobs/view', 'verb' => 'GET'],
                ['pattern' => 'api/v1/workflow-jobs', 'route' => 'api/v1/workflow-jobs/index', 'verb' => 'GET'],
                // Runner pull API
                ['pattern' => 'api/runner/v1/register', 'route' => 'runner-register/register', 'verb' => 'POST'],
                ['pattern' => 'api/runner/v1/heartbeat', 'route' => 'runner-api/heartbeat', 'verb' => 'POST'],
                ['pattern' => 'api/runner/v1/jobs/claim', 'route' => 'runner-api/claim', 'verb' => 'POST'],
                ['pattern' => 'api/runner/v1/jobs/<id:\d+>/logs', 'route' => 'runner-api/logs'],
                ['pattern' => 'api/runner/v1/jobs/<id:\d+>/complete', 'route' => 'runner-api/complete'],
                ['pattern' => 'api/runner/v1/jobs/<id:\d+>/tasks', 'route' => 'runner-api/tasks'],
                // Runner group UI
                'runner-group/<action>' => 'runner-group/<action>',
                'runner-group/<action>/<id:\d+>' => 'runner-group/<action>',
                'runner/create' => 'runner/create',
                'runner/delete/<id:\d+>' => 'runner/delete',
                'runner/regenerate-token/<id:\d+>' => 'runner/regenerate-token',
                'runner/move/<id:\d+>' => 'runner/move',
                // Dashboard chart data
                'site/chart-data' => 'site/chart-data',
                // Credential helpers
                'credential/generate-ssh-key' => 'credential/generate-ssh-key',
                // Health check and metrics
                'health' => 'health/index',
                'metrics' => 'metrics/index',
                // Inbound triggers. The token belongs in the X-Trigger-Token
                // header; /trigger/<token> is the deprecated path form. These
                // rules take every verb (TriggerController answers 405 to
                // anything but POST), and every other path under trigger/
                // gets a 404 from trigger/not-found: a path that resolves to
                // no route would be written to the error log, token and all.
                // Yii trims slashes from patterns, so a trailing slash needs
                // its own rule with 'suffix' => '/'.
                ['pattern' => 'trigger/<action:fire|fire-workflow>', 'route' => 'trigger/<action>'],
                ['pattern' => 'trigger/<action:fire|fire-workflow>', 'route' => 'trigger/<action>', 'suffix' => '/'],
                ['pattern' => 'trigger/<token:[a-fA-F0-9]{64}>', 'route' => 'trigger/fire'],
                ['pattern' => 'trigger/<token:[a-fA-F0-9]{64}>', 'route' => 'trigger/fire', 'suffix' => '/'],
                ['pattern' => 'trigger/<token:.+>', 'route' => 'trigger/not-found'],
                // Roles (name-keyed, not id-keyed)
                ['pattern' => 'role', 'route' => 'role/index', 'verb' => 'GET'],
                ['pattern' => 'role/create', 'route' => 'role/create'],
                ['pattern' => 'role/view/<name:[a-z][a-z0-9_-]*>', 'route' => 'role/view'],
                ['pattern' => 'role/update/<name:[a-z][a-z0-9_-]*>', 'route' => 'role/update'],
                ['pattern' => 'role/delete/<name:[a-z][a-z0-9_-]*>', 'route' => 'role/delete', 'verb' => 'POST'],
                // Teams
                'team/add-member/<id:\d+>' => 'team/add-member',
                'team/remove-member/<id:\d+>/<userId:\d+>' => 'team/remove-member',
                'team/add-project/<id:\d+>' => 'team/add-project',
                'team/remove-project/<id:\d+>/<projectId:\d+>' => 'team/remove-project',
                'team/<action>' => 'team/<action>',
                'team/<action>/<id:\d+>' => 'team/<action>',
                // Schedules + Webhooks
                'schedule/<action>' => 'schedule/<action>',
                'schedule/<action>/<id:\d+>' => 'schedule/<action>',
                'webhook/<action>' => 'webhook/<action>',
                'webhook/<action>/<id:\d+>' => 'webhook/<action>',
                // Analytics API
                ['pattern' => 'api/v1/analytics/summary', 'route' => 'api/v1/analytics/summary', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/template-reliability', 'route' => 'api/v1/analytics/template-reliability', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/project-activity', 'route' => 'api/v1/analytics/project-activity', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/user-activity', 'route' => 'api/v1/analytics/user-activity', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/host-health', 'route' => 'api/v1/analytics/host-health', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/job-trend', 'route' => 'api/v1/analytics/job-trend', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/workflow-summary', 'route' => 'api/v1/analytics/workflow-summary', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/workflow-activity', 'route' => 'api/v1/analytics/workflow-activity', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/approval-summary', 'route' => 'api/v1/analytics/approval-summary', 'verb' => 'GET'],
                ['pattern' => 'api/v1/analytics/runner-activity', 'route' => 'api/v1/analytics/runner-activity', 'verb' => 'GET'],
                // Notification templates
                'notification-template/<action>' => 'notification-template/<action>',
                'notification-template/<action>/<id:\d+>' => 'notification-template/<action>',
                // Analytics
                'analytics/<action>' => 'analytics/<action>',
                // Approval rules
                'approval-rule/<action>' => 'approval-rule/<action>',
                'approval-rule/<action>/<id:\d+>' => 'approval-rule/<action>',
                // Approvals
                'approval/<action>' => 'approval/<action>',
                'approval/<action>/<id:\d+>' => 'approval/<action>',
                // Workflow templates
                'workflow-template/<action>' => 'workflow-template/<action>',
                'workflow-template/<action>/<id:\d+>' => 'workflow-template/<action>',
                // Workflow jobs
                'workflow-job/<action>' => 'workflow-job/<action>',
                'workflow-job/<action>/<id:\d+>' => 'workflow-job/<action>',
                // Hyphenated controller names
                'job-template/generate-trigger-token/<id:\d+>' => 'job-template/generate-trigger-token',
                'job-template/revoke-trigger-token/<id:\d+>' => 'job-template/revoke-trigger-token',
                'job-template/<action>' => 'job-template/<action>',
                'job-template/<action>/<id:\d+>' => 'job-template/<action>',
                'audit-log' => 'audit-log/index',
                'audit-log/<action>' => 'audit-log/<action>',
                'audit-log/<action>/<id:\d+>' => 'audit-log/<action>',
                'project/lint/<id:\d+>' => 'project/lint',
                // Job artifacts
                ['pattern' => 'job/<id:\d+>/artifacts/download-all', 'route' => 'job/download-all-artifacts'],
                ['pattern' => 'job/<id:\d+>/artifact/<artifact_id:\d+>/content', 'route' => 'job/artifact-content'],
                ['pattern' => 'job/<id:\d+>/artifact/<artifact_id:\d+>', 'route' => 'job/download-artifact'],
                // Inventory
                'inventory/parse-hosts/<id:\d+>' => 'inventory/parse-hosts',
                // Generic
                '<controller>/<action>' => '<controller>/<action>',
                '<controller>/<id:\d+>' => '<controller>/view',
                '<controller>/<action>/<id:\d+>' => '<controller>/<action>',
            ],
        ],
    ],
    'params' => $params,
];

// Configure LinkPager globally for Bootstrap 5 (Yii2 defaults to Bootstrap 3 classes).
\Yii::$container->set(\yii\widgets\LinkPager::class, [
    'options' => ['class' => 'pagination mt-3'],
    'pageCssClass' => 'page-item',
    'linkOptions' => ['class' => 'page-link'],
    'activePageCssClass' => 'active',
    'disabledPageCssClass' => 'disabled',
    'disabledListItemSubTagOptions' => ['tag' => 'a', 'class' => 'page-link'],
    'prevPageLabel' => '‹',
    'nextPageLabel' => '›',
    'firstPageLabel' => false,
    'lastPageLabel' => false,
]);

if (YII_ENV_DEV) {
    $config['bootstrap'][] = 'debug';
    $config['modules']['debug'] = require __DIR__ . '/debug.php';
    // An error page runs two actions; without it the toolbar came twice.
    $config['bootstrap'][] = \app\components\DebugToolbarOnce::class;
    $config['bootstrap'][] = 'gii';
    $config['modules']['gii'] = [
        'class' => 'yii\gii\Module',
        'allowedIPs' => ['*'],
    ];
}

return $config;
