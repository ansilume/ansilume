<?php

declare(strict_types=1);

// The credential and vault services that the tests define as the web and the
// console application do: config/services.php and config/test.php spread this
// array into their components at the same place, so each is defined once.

return [
    'jobTemplateCredentialService' => [
        'class' => 'app\services\JobTemplateCredentialService',
    ],
    'jobCredentialResolver' => [
        'class' => 'app\services\JobCredentialResolver',
    ],
    'credentialUsageService' => [
        'class' => 'app\services\CredentialUsageService',
    ],
    'credentialWriteService' => [
        'class' => 'app\services\CredentialWriteService',
    ],
    'vaultCredentialAssignmentService' => [
        'class' => 'app\services\VaultCredentialAssignmentService',
    ],
    'vaultScanService' => [
        'class' => 'app\services\VaultScanService',
    ],
    'vaultCheckService' => [
        'class' => 'app\services\VaultCheckService',
    ],
    'vaultOverviewService' => [
        'class' => 'app\services\VaultOverviewService',
    ],
];
