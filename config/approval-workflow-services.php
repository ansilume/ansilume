<?php

declare(strict_types=1);

// The approval and workflow services that the tests define as the web and the
// console application do: config/services.php and config/test.php spread this
// array into their components at the same place, so each is defined once.

return [
    'approverEligibility' => [
        'class' => 'app\services\ApproverEligibility',
    ],
    'approvalSettlement' => [
        'class' => 'app\services\ApprovalSettlement',
    ],
    'approvalRuleAssignmentPolicy' => [
        'class' => 'app\services\ApprovalRuleAssignmentPolicy',
    ],
    'approvalRuleUsageService' => [
        'class' => 'app\services\ApprovalRuleUsageService',
    ],
    'approvalRuleWriteService' => [
        'class' => 'app\services\ApprovalRuleWriteService',
    ],
    'jobCancellationService' => [
        'class' => 'app\services\JobCancellationService',
    ],
    'jobTemplateDeletionService' => [
        'class' => 'app\services\JobTemplateDeletionService',
    ],
    'workflowCancellationService' => [
        'class' => 'app\services\WorkflowCancellationService',
    ],
    'workflowRunVars' => [
        'class' => 'app\services\WorkflowRunVars',
    ],
    'workflowStepChangeGuard' => [
        'class' => 'app\services\WorkflowStepChangeGuard',
    ],
    'workflowStepRouter' => [
        'class' => 'app\services\WorkflowStepRouter',
    ],
    'workflowTemplateDeletionService' => [
        'class' => 'app\services\WorkflowTemplateDeletionService',
    ],
    'strandedJobSweep' => [
        'class' => 'app\services\StrandedJobSweep',
    ],
];
