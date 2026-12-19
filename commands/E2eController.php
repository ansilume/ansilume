<?php

declare(strict_types=1);

namespace app\commands;

use app\components\E2eConsoleGuard;
use app\models\Credential;
use app\models\Inventory;
use app\models\JobTemplate;
use app\models\NotificationTemplate;
use app\models\Project;
use app\models\RunnerGroup;
use app\models\Schedule;
use app\models\Team;
use app\models\TeamMember;
use app\models\TeamProject;
use app\models\User;
use app\models\Webhook;
use app\models\WorkflowStep;
use app\models\WorkflowTemplate;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * E2E test data seeding and teardown.
 *
 * All entities are prefixed with "e2e-" for safe identification and cleanup.
 * Every action refuses to run unless YII_ENV is dev or test (E2eConsoleGuard).
 */
class E2eController extends Controller
{
    use E2eConsoleGuard;

    private const PREFIX = 'e2e-';

    /**
     * Seed E2E test users and data. Idempotent — safe to run multiple times.
     */
    public function actionSeed(): int
    {
        $this->stdout("Seeding E2E test data...\n");

        $adminId = $this->seedUsers();
        if ($adminId === null) {
            $this->stderr("Failed to seed users.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->seedData($adminId);

        $this->stdout("E2E seed complete.\n");
        return ExitCode::OK;
    }

    /**
     * Remove all E2E test data: entities prefixed with "e2e-", the e2e users
     * and everything they created. Exits non-zero when anything is left behind.
     */
    public function actionTeardown(): int
    {
        $this->stdout("Tearing down E2E test data...\n");

        $problems = $this->createTeardownHelper()->teardownAll();
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->stderr("  {$problem}\n");
            }
            $this->stderr('E2E teardown incomplete: ' . count($problems) . " problem(s), see above.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("E2E teardown complete.\n");
        return ExitCode::OK;
    }

    /**
     * @return int|null Admin user ID, or null on failure.
     */
    private function seedUsers(): ?int
    {
        $users = [
            [
                'username' => 'e2e-admin',
                'email' => 'e2e-admin@example.com',
                'password' => 'E2eAdminPass1!',
                'role' => 'admin',
                'superadmin' => true,
            ],
            [
                'username' => 'e2e-operator',
                'email' => 'e2e-operator@example.com',
                'password' => 'E2eOperatorPass1!',
                'role' => 'operator',
                'superadmin' => false,
            ],
            [
                'username' => 'e2e-viewer',
                'email' => 'e2e-viewer@example.com',
                'password' => 'E2eViewerPass1!',
                'role' => 'viewer',
                'superadmin' => false,
            ],
            // Deactivated by users/disabled-login.spec.ts. Deactivating an
            // account ends its sessions (DeactivationRevokesAccessBehavior),
            // so the spec must not deactivate e2e-viewer, whose session the
            // viewer project signed in once at its start and uses after it.
            [
                'username' => 'e2e-disabled-login',
                'email' => 'e2e-disabled-login@example.com',
                'password' => 'E2eDisabledLoginPass1!',
                'role' => 'viewer',
                'superadmin' => false,
            ],
        ];

        /** @var \yii\rbac\ManagerInterface $auth */
        $auth = \Yii::$app->authManager;
        $adminId = null;

        foreach ($users as $data) {
            $existing = User::find()->where(['username' => $data['username']])->one();
            if ($existing !== null) {
                // Re-assert role AND active status. Prior partial seeds
                // OR a prior disabled-login.spec.ts test that bailed in
                // its `finally` block can leave the user without a role
                // (→ Launch button hidden, RBAC-denied) or with status=0
                // (→ login refused, RBAC specs then interpret the viewer
                // session as unauthenticated and test assumptions break).
                // Make the seed truly idempotent by normalising both.
                $this->ensureRoleAssigned($auth, $existing->id, $data['role']);
                if ((int)$existing->status !== User::STATUS_ACTIVE) {
                    $existing->status = User::STATUS_ACTIVE;
                    $existing->save(false, ['status']);
                    $this->stdout("  Reset user '{$data['username']}' to STATUS_ACTIVE.\n");
                }
                $this->stdout("  User '{$data['username']}' already exists (ID {$existing->id}, role: {$data['role']}).\n");
                if ($data['role'] === 'admin') {
                    $adminId = $existing->id;
                }
                continue;
            }

            $user = new User();
            $user->username = $data['username'];
            $user->email = $data['email'];
            $user->status = User::STATUS_ACTIVE;
            $user->is_superadmin = $data['superadmin'];
            $user->setPassword($data['password']);
            $user->generateAuthKey();

            if (!$user->save()) {
                $this->stderr("  Failed to create '{$data['username']}': "
                    . json_encode($user->errors) . "\n");
                return null;
            }

            $this->ensureRoleAssigned($auth, $user->id, $data['role']);

            $this->stdout("  Created user '{$data['username']}' (ID {$user->id}, role: {$data['role']}).\n");

            if ($data['role'] === 'admin') {
                $adminId = $user->id;
            }
        }

        return $adminId;
    }

    /**
     * Ensure a named role is assigned to the given user. Safe to call on
     * every seed run — no-op when the assignment already exists.
     */
    private function ensureRoleAssigned(\yii\rbac\ManagerInterface $auth, int $userId, string $roleName): void
    {
        $role = $auth->getRole($roleName);
        if ($role === null) {
            return;
        }
        $assigned = $auth->getAssignment($roleName, $userId);
        if ($assigned === null) {
            $auth->assign($role, $userId);
        }
    }

    private function seedData(int $userId): void
    {
        // Wipe e2e-ui-* runners from prior Playwright runs (runners/create-token.spec.ts).
        \Yii::$app->db->createCommand('DELETE FROM runner WHERE name LIKE :p', [':p' => 'e2e-ui-%'])->execute();
        $logger = function (string $msg): void {
            $this->stdout($msg);
        };
        // First, so their templates, schedules and jobs are older than the other
        // fixtures, which specs look up on the first page of lists sorted newest first.
        (new E2eUnusablePasswordNameSeeder($logger))->seed($userId);
        $secretParents = (new E2eSurveySecretSeeder($logger))->seed($userId);
        (new E2eSurveyEditorSeeder($logger))->seed($userId, $secretParents);
        (new E2eExtraVarsEditorSeeder($logger))->seed($userId, $secretParents);
        (new E2eCancelOnlyUserSeeder($logger))->seed();
        (new E2eLdapStatusSeeder($logger))->seed();
        (new E2eInventoryGateSeeder($logger))->seed($userId);

        $runnerGroupId = $this->seedRunnerGroup($userId);
        $this->seedSecondRunnerGroup($userId);
        // Before e2e-project, which specs look for on the first page of the
        // project list, newest first; the checkouts come at the end.
        $projectFiles = new E2eProjectFilesSeeder($logger);
        $projectFiles->seedProjects($userId);
        $runPlaybooks = new E2eRunPlaybooksSeeder($logger);
        $runPlaybooks->seedRecords($userId);
        $projectId = $this->seedProject($userId);
        $inventoryId = $this->seedInventory($userId);
        $credentialId = $this->seedCredential($userId);
        $templateId = $this->seedJobTemplate($userId, $projectId, $inventoryId, $credentialId, $runnerGroupId);
        $this->seedNotificationTemplate($userId);
        $this->seedWebhook($userId);
        $this->seedSchedule($userId, $templateId);
        $approvalRuleId = $this->seedApprovalRule($userId);
        $workflowTemplateId = $this->seedWorkflowTemplate($userId);
        $this->seedWorkflowStep($workflowTemplateId, $templateId, $approvalRuleId);
        $this->seedApprovalWorkflow($userId, $templateId, $approvalRuleId);
        $this->seedTeam($userId, $projectId);
        // After the team: its launcher joins the teams of e2e-template's project.
        (new E2eApprovalSeeder($logger))->seed($userId, $templateId, $approvalRuleId);
        (new E2eScheduleRunAsSeeder($logger))->seed($userId, $templateId, $approvalRuleId);
        (new E2eRefusedCronSeeder($logger))->seed($userId, $templateId);
        (new E2eLockedTemplateSeeder($logger))->seed($userId, $templateId, $approvalRuleId);
        (new E2eDeletedTemplateApprovalSeeder($logger))->seed($userId, $templateId, $approvalRuleId);
        (new E2eFailingNotificationSeeder($logger))->seed($userId);
        (new E2eSilentNotificationSeeder($logger))->seed($userId);
        (new E2eRunnerGroupGuardSeeder($logger))->seed($userId, $templateId);
        (new E2eApproverConfigSeeder($logger))->seed($userId);
        $this->seedJobWithArtifacts($userId, $templateId);
        (new E2eUnreadableArtifactSeeder($logger))->seed($userId, $templateId);
        (new E2eLogStreamSeeder($logger))->seed($userId, $templateId);
        (new E2eRefusedLimitJobSeeder($logger))->seed($userId, $templateId);
        (new E2eRecoveredFailureSeeder($logger))->seed($userId, $inventoryId, $runnerGroupId);
        (new E2eWorkflowPausedSeeder($logger))->seed($userId, $templateId);
        (new E2eSurveyTemplateSeeder($logger))->seed($userId, $projectId, $inventoryId, $credentialId, $runnerGroupId);
        (new E2eTeamScopingSeeder($logger))->seed($userId, $runnerGroupId);
        (new E2eWorkflowScopingSeeder($logger))->seed($userId);
        (new E2eNotificationDeliveriesSeeder($logger))->seed($userId);
        (new E2eWorkflowGateSeeder($logger))->seed($userId, $templateId);
        (new E2eWorkflowUxSeeder($logger))->seed($userId, $templateId);
        (new E2eWorkflowWaitSeeder($logger))->seed($userId, $templateId);
        (new E2eCustomRoleSeeder($logger))->seed(self::PREFIX);
        (new E2eUserManagerSeeder($logger))->seed();
        (new E2eRoleManagerSeeder($logger))->seed();
        (new E2eAdminRoleSeeder($logger))->seed();
        (new E2eLdapUserSeeder($logger))->seed(self::PREFIX);
        (new E2eTotpUserSeeder($logger))->seed(self::PREFIX);
        (new E2eReferencedUserSeeder($logger))->seed();
        (new E2ePaginationSeeder($logger))->seed($userId);
        (new E2eSoftDeletedTemplateSeeder($logger))->seed($userId, $inventoryId, $runnerGroupId);
        (new E2eRunnerRegistrationSeeder($logger))->seed($userId);
        (new E2eVaultFixtureSeeder($logger))->seed($userId, $runnerGroupId);
        (new E2eCredentialUsageSeeder($logger))->seed($userId, $projectId, $inventoryId, $runnerGroupId);
        (new E2eVaultAssignmentSeeder($logger))->seed($userId, $runnerGroupId);
        (new E2eInventoryProjectSeeder($logger))->seed($userId, $runnerGroupId);
        (new E2eVaultScanSeeder($logger))->seed($userId, $runnerGroupId);
        (new E2eVaultEdgeSeeder($logger))->seed($userId, $runnerGroupId);
        (new E2eLintLockedProjectSeeder($logger))->seed($userId);
        (new E2eUnreadableProjectSeeder($logger))->seed($userId);
        // After E2eTeamScopingSeeder: e2e-files-team-project is e2e-team-alpha's.
        $projectFiles->seed($userId, $inventoryId, $runnerGroupId);
        $runPlaybooks->writeFiles();
    }

    private function seedRunnerGroup(int $userId): int
    {
        $existing = RunnerGroup::find()->where(['name' => self::PREFIX . 'runner-group'])->one();
        if ($existing !== null) {
            $this->stdout("  Runner group already exists (ID {$existing->id}).\n");
            return $existing->id;
        }

        // Try to use the default runner group first
        $defaultGroup = RunnerGroup::find()->where(['name' => 'default'])->one();
        if ($defaultGroup !== null) {
            return $defaultGroup->id;
        }

        $group = new RunnerGroup();
        $group->name = self::PREFIX . 'runner-group';
        $group->description = 'E2E test runner group';
        $group->created_by = $userId;
        $group->save(false);

        $this->stdout("  Created runner group (ID {$group->id}).\n");
        return $group->id;
    }

    private function seedSecondRunnerGroup(int $userId): void
    {
        $name = self::PREFIX . 'runner-group-2';
        $existing = RunnerGroup::find()->where(['name' => $name])->one();
        if ($existing !== null) {
            $this->stdout("  Second runner group already exists (ID {$existing->id}).\n");
            return;
        }

        $group = new RunnerGroup();
        $group->name = $name;
        $group->description = 'E2E second runner group (for move tests)';
        $group->created_by = $userId;
        $group->save(false);

        $this->stdout("  Created second runner group (ID {$group->id}).\n");
    }

    private function seedProject(int $userId): int
    {
        $path = $this->seedProjectPath();

        $existing = Project::find()->where(['name' => self::PREFIX . 'project'])->one();
        if ($existing !== null) {
            // Back-fill local_path on pre-existing seeds so old snapshots
            // pick up the playbook-bearing directory too. Keeps "Run Lint"
            // regression coverage in place across re-seeds.
            if ($existing->local_path !== $path) {
                $existing->local_path = $path;
                $existing->save(false);
            }
            $this->stdout("  Project already exists (ID {$existing->id}).\n");
            return $existing->id;
        }

        $project = new Project();
        $project->name = self::PREFIX . 'project';
        $project->description = 'E2E test project (manual)';
        $project->scm_type = 'manual';
        $project->local_path = $path;
        $project->status = 'new';
        $project->created_by = $userId;
        $project->save(false);

        $this->stdout("  Created project (ID {$project->id}) at {$path}.\n");
        return $project->id;
    }

    /**
     * Materialise a minimal Ansible project on disk so lint, sync, and
     * template runs have something real to point at: in the runtime
     * directory, where the queue-worker, which runs lint, sees it too
     * (E2eProjectDirectory).
     */
    private function seedProjectPath(): string
    {
        return (new E2eProjectDirectory(function (string $msg): void {
            $this->stdout($msg);
        }))->create();
    }

    private function seedInventory(int $userId): int
    {
        $existing = Inventory::find()->where(['name' => self::PREFIX . 'inventory'])->one();
        if ($existing !== null) {
            $this->stdout("  Inventory already exists (ID {$existing->id}).\n");
            return $existing->id;
        }

        $inventory = new Inventory();
        $inventory->name = self::PREFIX . 'inventory';
        $inventory->description = 'E2E test static inventory';
        $inventory->inventory_type = 'static';
        $inventory->content = "all:\n  hosts:\n    localhost:\n      ansible_connection: local\n";
        $inventory->created_by = $userId;
        $inventory->save(false);

        $this->stdout("  Created inventory (ID {$inventory->id}).\n");
        return $inventory->id;
    }

    private function seedCredential(int $userId): int
    {
        $existing = Credential::find()->where(['name' => self::PREFIX . 'credential'])->one();
        if ($existing !== null) {
            $this->stdout("  Credential already exists (ID {$existing->id}).\n");
            return $existing->id;
        }

        $credential = new Credential();
        $credential->name = self::PREFIX . 'credential';
        $credential->description = 'E2E test token credential';
        $credential->credential_type = 'token';
        $credential->created_by = $userId;
        $credential->save(false);

        /** @var \app\services\CredentialService $credentialService */
        $credentialService = \Yii::$app->get('credentialService');
        $credentialService->storeSecrets($credential, [
            'token' => 'e2e-dummy-token-value',
        ]);

        $this->stdout("  Created credential (ID {$credential->id}).\n");
        return $credential->id;
    }

    private function seedJobTemplate(
        int $userId,
        int $projectId,
        int $inventoryId,
        int $credentialId,
        int $runnerGroupId
    ): int {
        $existing = JobTemplate::find()->where(['name' => self::PREFIX . 'template'])->one();
        if ($existing !== null) {
            $this->stdout("  Job template already exists (ID {$existing->id}).\n");
            return $existing->id;
        }

        $template = new JobTemplate();
        $template->name = self::PREFIX . 'template';
        $template->description = 'E2E test job template';
        $template->project_id = $projectId;
        $template->inventory_id = $inventoryId;
        $template->credential_id = $credentialId;
        $template->runner_group_id = $runnerGroupId;
        $template->playbook = 'site.yml';
        $template->verbosity = 0;
        $template->forks = 5;
        $template->become = false;
        $template->timeout_minutes = 30;
        $template->created_by = $userId;
        $template->save(false);

        $this->stdout("  Created job template (ID {$template->id}).\n");
        return $template->id;
    }

    private function seedNotificationTemplate(int $userId): void
    {
        $existing = NotificationTemplate::find()
            ->where(['name' => self::PREFIX . 'notification'])->one();
        if ($existing !== null) {
            $this->stdout("  Notification template already exists.\n");
            return;
        }

        $nt = new NotificationTemplate();
        $nt->name = self::PREFIX . 'notification';
        $nt->description = 'E2E test email notification';
        $nt->channel = 'email';
        $nt->events = 'job.succeeded,job.failed';
        $nt->config = (string)json_encode(['emails' => ['e2e@example.com']]);
        $nt->subject_template = 'Job {{job.status}}: {{job.name}}';
        $nt->body_template = 'Job {{job.name}} finished with status {{job.status}}.';
        $nt->created_by = $userId;
        $nt->delivers_as = $userId;
        $nt->save(false);

        $this->stdout("  Created notification template (ID {$nt->id}).\n");
    }

    private function seedWebhook(int $userId): void
    {
        $existing = Webhook::find()->where(['name' => self::PREFIX . 'webhook'])->one();
        if ($existing !== null) {
            $this->stdout("  Webhook already exists.\n");
            return;
        }

        $wh = new Webhook();
        $wh->name = self::PREFIX . 'webhook';
        $wh->url = 'https://example.com/e2e-webhook';
        $wh->events = 'job.success,job.failure';
        $wh->enabled = false;
        $wh->created_by = $userId;
        $wh->save(false);

        $this->stdout("  Created webhook (ID {$wh->id}).\n");
    }

    private function seedSchedule(int $userId, int $templateId): void
    {
        $existing = Schedule::find()->where(['name' => self::PREFIX . 'schedule'])->one();
        if ($existing !== null) {
            $this->stdout("  Schedule already exists.\n");
            return;
        }

        $schedule = new Schedule();
        $schedule->name = self::PREFIX . 'schedule';
        $schedule->job_template_id = $templateId;
        $schedule->cron_expression = '0 0 1 1 *';
        $schedule->timezone = 'UTC';
        $schedule->enabled = false;
        $schedule->created_by = $userId;
        $schedule->save(false);
        $schedule->computeNextRunAt();

        $this->stdout("  Created schedule (ID {$schedule->id}).\n");
    }

    /**
     * e2e-approval-rule, restored also when an earlier seed created it: the
     * launcher never approves their own job, so e2e-admin needs a second
     * approver (E2eApprovalSeeder::seedRule()).
     */
    private function seedApprovalRule(int $userId): int
    {
        return (new E2eApprovalSeeder(function (string $msg): void {
            $this->stdout($msg);
        }))->seedRule($userId);
    }

    private function seedWorkflowTemplate(int $userId): int
    {
        $existing = WorkflowTemplate::find()
            ->where(['name' => self::PREFIX . 'workflow'])->one();
        if ($existing !== null) {
            $this->stdout("  Workflow template already exists (ID {$existing->id}).\n");
            return $existing->id;
        }

        $wt = new WorkflowTemplate();
        $wt->name = self::PREFIX . 'workflow';
        $wt->description = 'E2E test workflow template';
        $wt->created_by = $userId;
        $wt->save(false);

        $this->stdout("  Created workflow template (ID {$wt->id}).\n");
        return $wt->id;
    }

    private function seedWorkflowStep(
        int $workflowTemplateId,
        int $jobTemplateId,
        int $approvalRuleId
    ): void {
        $existing = WorkflowStep::find()
            ->where(['workflow_template_id' => $workflowTemplateId])
            ->exists();
        if ($existing) {
            $this->stdout("  Workflow steps already exist.\n");
            return;
        }

        $step = new WorkflowStep();
        $step->workflow_template_id = $workflowTemplateId;
        $step->name = self::PREFIX . 'step-run';
        $step->step_order = 1;
        $step->step_type = 'job';
        $step->job_template_id = $jobTemplateId;
        $step->save(false);

        $this->stdout("  Created workflow step (ID {$step->id}).\n");
    }

    private function seedApprovalWorkflow(int $userId, int $jobTemplateId, int $approvalRuleId): void
    {
        $name = self::PREFIX . 'approval-workflow';
        $existing = WorkflowTemplate::find()->where(['name' => $name])->one();
        if ($existing !== null) {
            $this->stdout("  Approval workflow already exists (ID {$existing->id}).\n");
            return;
        }

        $wt = new WorkflowTemplate();
        $wt->name = $name;
        $wt->description = 'E2E workflow with approval gate';
        $wt->created_by = $userId;
        $wt->save(false);

        $approval = new WorkflowStep();
        $approval->workflow_template_id = $wt->id;
        $approval->name = self::PREFIX . 'step-approve';
        $approval->step_order = 0;
        $approval->step_type = 'approval';
        $approval->approval_rule_id = $approvalRuleId;
        $approval->on_failure_step_id = WorkflowStep::END_WORKFLOW;
        $approval->save(false);

        $job = new WorkflowStep();
        $job->workflow_template_id = $wt->id;
        $job->name = self::PREFIX . 'step-job-after-approval';
        $job->step_order = 1;
        $job->step_type = 'job';
        $job->job_template_id = $jobTemplateId;
        $job->save(false);
        $this->stdout("  Created approval workflow (ID {$wt->id}) with 2 steps.\n");
    }
    private function seedTeam(int $userId, int $projectId): void
    {
        $existing = Team::find()->where(['name' => self::PREFIX . 'team'])->one();
        if ($existing !== null) {
            $this->stdout("  Team already exists.\n");
            return;
        }

        $team = new Team();
        $team->name = self::PREFIX . 'team';
        $team->description = 'E2E test team';
        $team->created_by = $userId;
        $team->save(false);

        // Add operator user as team member
        $operator = User::find()->where(['username' => 'e2e-operator'])->one();
        if ($operator !== null) {
            $member = new TeamMember();
            $member->team_id = $team->id;
            $member->user_id = $operator->id;
            $member->created_at = time();
            $member->save(false);
        }

        // Grant team access to the e2e project
        $tp = new TeamProject();
        $tp->team_id = $team->id;
        $tp->project_id = $projectId;
        $tp->role = 'operator';
        $tp->created_at = time();
        $tp->save(false);

        $this->stdout("  Created team (ID {$team->id}) with member and project.\n");
    }

    private function seedJobWithArtifacts(int $userId, int $templateId): void
    {
        $seeder = new E2eArtifactSeeder(function (string $msg): void {
            $this->stdout($msg);
        });
        $seeder->seed($userId, $templateId);
    }

    /**
     * The helper actionTeardown() runs. Protected so a test can run the
     * action without deleting anything.
     */
    protected function createTeardownHelper(): E2eTeardownHelper
    {
        return new E2eTeardownHelper(self::PREFIX, function (string $msg): void {
            $this->stdout($msg);
        });
    }
}
