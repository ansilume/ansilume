<?php

declare(strict_types=1);

// Application services shared by the web and the console application. Both
// configs spread this array into their 'components', so every service is
// defined exactly once.

return [
    'auditService' => [
        'class' => 'app\services\AuditService',
        'targets' => call_user_func(static function (): array {
            $targets = [new \app\services\audit\DatabaseAuditTarget()];
            if (filter_var(getenv('AUDIT_SYSLOG_ENABLED'), FILTER_VALIDATE_BOOLEAN)) {
                $targets[] = new \app\services\audit\SyslogAuditTarget(
                    getenv('AUDIT_SYSLOG_IDENT') ?: 'ansilume',
                    getenv('AUDIT_SYSLOG_FACILITY') ?: 'LOG_LOCAL0',
                );
            }
            return $targets;
        }),
    ],
    'projectService' => [
        'class' => 'app\services\ProjectService',
        'workspacePath' => '@runtime/projects',
    ],
    // Where the files of a project are, for every reader of them (the project
    // page, Parse Inventory, lint, the vault scan): never a directory inside the
    // checkout of another project. Reads the workspace of projectService.
    'projectCheckout' => [
        'class' => 'app\components\ProjectCheckout',
    ],
    // One file of a git project's checkout for the reader page and the API,
    // masked and redacted, or why it is not shown; audited. Reads through
    // projectCheckout.
    'projectFileReader' => [
        'class' => 'app\services\ProjectFileReader',
    ],
    'credentialService' => [
        'class' => 'app\services\CredentialService',
    ],
    // The channels of notification templates: the built-in ones, and the
    // installation's own that config/notification-channels.php returns when
    // it exists, name => definition (docs/notifications.md, "Channels of your
    // own"). The web and the console application build the dispatcher when
    // they start (their bootstrap), which reads the file then, under their
    // error handler: a definition that is wrong stops the application at its
    // start, with a message that names the channel and what is wrong.
    'notificationDispatcher' => [
        'class' => 'app\services\NotificationDispatcher',
        'channelsFile' => __DIR__ . '/notification-channels.php',
    ],
    // Delivers the notification outbox: the notification-worker runs its
    // deliver() for each message of the notification queue, the maintenance
    // run its sweep() every minute. backoffSeconds and maxAttempts set the
    // retries of a delivery.
    'notificationDeliveryService' => [
        'class' => 'app\services\notification\NotificationDeliveryService',
    ],
    // The HTTP client of the notification channels and the outbound webhooks:
    // http and https only, no redirect, TLS always verified. OUTBOUND_CA_BUNDLE
    // names a PEM file of CAs to trust on top of the system's.
    'outboundHttp' => [
        'class' => 'app\components\OutboundHttpClient',
        'caBundle' => getenv('OUTBOUND_CA_BUNDLE') ?: null,
    ],
    'analyticsService' => [
        'class' => 'app\services\AnalyticsService',
    ],
    'approvalService' => [
        'class' => 'app\services\ApprovalService',
    ],
    'workflowExecutionService' => [
        'class' => 'app\services\WorkflowExecutionService',
    ],
    'workflowStepReorderService' => [
        'class' => 'app\services\WorkflowStepReorderService',
    ],
    'workflowStepWriteService' => [
        'class' => 'app\services\WorkflowStepWriteService',
    ],
    'lintService' => [
        'class' => 'app\services\LintService',
    ],
    'projectDeletionService' => [
        'class' => 'app\services\ProjectDeletionService',
    ],
    'userDeletionService' => [
        'class' => 'app\services\UserDeletionService',
    ],
    'jobLaunchService' => [
        'class' => 'app\services\JobLaunchService',
    ],
    'scheduleService' => [
        'class' => 'app\services\ScheduleService',
    ],
    'roleService' => [
        'class' => 'app\services\RoleService',
    ],
    'projectAccessChecker' => [
        'class' => 'app\services\ProjectAccessChecker',
    ],
    'workflowAccessChecker' => [
        'class' => 'app\services\WorkflowAccessChecker',
    ],
    'webhookService' => [
        'class' => 'app\services\WebhookService',
    ],
    'jobCompletionService' => [
        'class' => 'app\services\JobCompletionService',
    ],
    'jobClaimService' => [
        'class' => 'app\services\JobClaimService',
    ],
    'jobReclaimService' => [
        'class' => 'app\services\JobReclaimService',
        'progressTimeoutSeconds' => (int)(getenv('JOB_PROGRESS_TIMEOUT') ?: 600),
        'mode' => getenv('JOB_RECLAIM_MODE') ?: 'fail',
        'queueTimeoutSeconds' => (int)(getenv('JOB_QUEUE_TIMEOUT') ?: 1800),
    ],
    // Throttles password sign-ins per username and per client IP address
    // (LoginRateLimiter). An empty or unset variable keeps the default, 0
    // turns that limit off.
    'loginRateLimiter' => [
        'class' => 'app\services\LoginRateLimiter',
        'maxFailuresPerUsername' => \app\services\LoginRateLimiter::setting('LOGIN_MAX_FAILURES', 5),
        'maxFailuresPerIp' => \app\services\LoginRateLimiter::setting('LOGIN_MAX_FAILURES_PER_IP', 100),
        'windowSeconds' => max(1, \app\services\LoginRateLimiter::setting('LOGIN_FAILURE_WINDOW', 900)),
    ],
    'totpService' => [
        'class' => 'app\services\TotpService',
        'rateLimiter' => [
            'class' => 'app\services\TotpRateLimiter',
        ],
    ],
    'inventoryService' => [
        'class' => 'app\services\InventoryService',
        'timeout' => 30,
    ],
    'inventoryUsageService' => [
        'class' => 'app\services\InventoryUsageService',
    ],
    'inventoryWriteService' => [
        'class' => 'app\services\InventoryWriteService',
    ],
    'artifactService' => [
        'class' => 'app\services\ArtifactService',
        'storagePath' => '@runtime/artifacts',
        'maxFileSize' => (int)(getenv('ARTIFACT_MAX_FILE_SIZE') ?: 10485760),
        'maxBytesPerJob' => (int)(getenv('ARTIFACT_MAX_BYTES_PER_JOB') ?: 52428800),
        'maxTotalBytes' => (int)(getenv('ARTIFACT_MAX_TOTAL_BYTES') ?: 0),
        'retentionDays' => (int)(getenv('ARTIFACT_RETENTION_DAYS') ?: 0),
        'maxJobsWithArtifacts' => (int)(getenv('ARTIFACT_MAX_JOBS_WITH_ARTIFACTS') ?: 0),
    ],
    'maintenanceService' => [
        'class' => 'app\services\MaintenanceService',
        'artifactCleanupIntervalSeconds' => (int)(getenv('MAINTENANCE_ARTIFACT_CLEANUP_INTERVAL') ?: 86400),
    ],
    'ldapService' => [
        'class' => 'app\services\ldap\LdapService',
    ],
    'ldapUserProvisioner' => [
        'class' => 'app\services\ldap\LdapUserProvisioner',
    ],
    // As config/test.php: one definition of each for both.
    ...require __DIR__ . '/credential-services.php',
    // As config/test.php: one definition of each for both.
    ...require __DIR__ . '/approval-workflow-services.php',
    'workflowRunStates' => [
        'class' => 'app\services\runstate\WorkflowRunStates',
    ],
    'approvalWaits' => [
        'class' => 'app\services\runstate\ApprovalWaits',
    ],
    'approvalRequestContexts' => [
        'class' => 'app\services\runstate\ApprovalRequestContexts',
    ],
];
