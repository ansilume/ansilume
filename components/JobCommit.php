<?php

declare(strict_types=1);

namespace app\components;

use app\models\Job;
use app\models\Project;
use app\services\ProjectAccessChecker;

/**
 * What the job page (views/job/view.php) and the job's detail in the API
 * (JobDetail of GET /api/v1/jobs/{id}, apiFields()) say about the version a
 * job ran: the playbook it was launched with, the commit its runner
 * reported (job.scm_revision, JobRevision), whether the server's copy of the
 * job's project is at that commit, and the project whose playbook the page
 * links to the reader (ProjectFileLink decides for whom).
 *
 * The job's project and playbook are those its launch recorded
 * (runner_payload: project_id, playbook), where the claim runs the job, also
 * once its job template has moved to another project. Access to the job page
 * follows the template's project, so the project is named only to a user who
 * may view it (ProjectAccessChecker::canView()); to anyone else the page
 * shows the playbook and the commit, but neither the server's copy nor a
 * link into the project.
 */
final class JobCommit
{
    /** Under the commit, when the server's copy of the project is at the same one. */
    public const SERVER_SAME = "The server's copy of the project is at the same commit.";

    /**
     * Under the commit, when the server's copy of the project is at another
     * one; sprintf(): that commit, shortened (ProjectFileDisplay::shortCommit()).
     */
    public const SERVER_DIFFERS = "The server's copy of the project differs: it is at %s.";

    /** The link to the job's playbook in the reader. */
    public const VIEW_PLAYBOOK = 'View playbook';

    /**
     * @param string|null $revision the commit the job ran; null: none reported
     * @param string|null $playbook the playbook the job was launched with; null: its launch named none
     * @param Project|null $project the project the job was launched in, when the user may view it
     * @param string|null $serverCommit the commit of the server's checkout of that project, a git project's,
     *     read only when the job's commit is known; null: none, or none that can be read
     */
    public function __construct(
        public readonly ?string $revision,
        public readonly ?string $playbook,
        public readonly ?Project $project,
        public readonly ?string $serverCommit,
    ) {
    }

    /**
     * What the job page shows of $job to the user $userId (null: nobody
     * signed in, who may view no project).
     */
    public static function ofJob(Job $job, ?int $userId): self
    {
        $payload = $job->decodedRunnerPayload();
        $playbook = $payload['playbook'] ?? null;
        $revision = $job->scm_revision === null ? null : (string)$job->scm_revision;
        $project = self::visibleProject($payload['project_id'] ?? null, $userId);

        return new self(
            $revision,
            is_string($playbook) && $playbook !== '' ? $playbook : null,
            $project,
            $revision === null ? null : self::serverCommitOf($project)
        );
    }

    /**
     * The fields of the job's detail in the API (JobDetail) beside
     * scm_revision, which every job of the API has: the playbook, the
     * project as the user may see it, and the commit of its server's copy,
     * so that a client can compare it with scm_revision as the job page
     * does.
     *
     * @return array{playbook: string|null, project_id: int|null, server_commit: string|null}
     */
    public function apiFields(): array
    {
        return [
            'playbook' => $this->playbook,
            'project_id' => $this->project === null ? null : (int)$this->project->id,
            'server_commit' => $this->serverCommit,
        ];
    }

    /**
     * Whether the server's copy of the project is at the commit the job ran;
     * null when there is nothing to compare.
     */
    public function sameAsServer(): ?bool
    {
        if ($this->revision === null || $this->serverCommit === null) {
            return null;
        }

        return $this->revision === $this->serverCommit;
    }

    /**
     * The project with ID $projectId, as the launch record holds it, when it
     * exists and the user may view it; null otherwise.
     */
    private static function visibleProject(mixed $projectId, ?int $userId): ?Project
    {
        $id = SubmittedId::of($projectId);
        if ($id === null || $userId === null) {
            return null;
        }
        $project = Project::findOne($id);
        /** @var ProjectAccessChecker $checker */
        $checker = \Yii::$app->get('projectAccessChecker');

        return $project !== null && $checker->canView($userId, $id) ? $project : null;
    }

    /**
     * The commit of the server's checkout of $project (ProjectCheckout); null
     * for no project, for a manual one, whose directory the reader does not
     * show, and when the checkout has no commit that can be read.
     */
    private static function serverCommitOf(?Project $project): ?string
    {
        if ($project === null || $project->scm_type !== Project::SCM_TYPE_GIT) {
            return null;
        }
        /** @var ProjectCheckout $checkout */
        $checkout = \Yii::$app->get('projectCheckout');
        $root = $checkout->root($project);

        return $root === null ? null : $checkout->commit($root);
    }
}
