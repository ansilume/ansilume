<?php

declare(strict_types=1);

namespace app\controllers\api\v1;

use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFileLink;
use app\components\ProjectFilesListing;
use app\controllers\api\v1\traits\ApiTeamScopingTrait;
use app\controllers\ProjectFileController;
use app\models\Project;
use app\services\ProjectFileReader;
use yii\web\NotFoundHttpException;

/**
 * API v1: the files of a project, as the project page and the reader page
 * show them.
 *
 * GET /api/v1/projects/{id}/files           the version of the server's copy, the detected playbooks,
 *                                           the tree, the paths the web server cannot read and the
 *                                           project page's note on them (ProjectFilesListing)
 * GET /api/v1/projects/{id}/files/content   one file (?path=), or why the reader does not show it
 *
 * The listing needs project.view and view access to the project, as the
 * project page; the content project.read-files and view access, as the
 * reader page. The gate comes first, then 404 for an unknown project, then
 * 403 without view access, before anything is read. The reader
 * (ProjectFileReader::readAndAudit()) decides what it shows and audits
 * every read; a refusal answers with the reader's status, its reason as the
 * message and its outcome. The listing is what the project page lists,
 * computed by the same ProjectFilesListing, its names as valid UTF-8, as
 * JSON cannot carry other bytes; it shows no file's content, as the
 * project page, and is not audited.
 */
class ProjectFilesController extends BaseApiController
{
    use ApiTeamScopingTrait;

    protected function apiAccessRules(): array
    {
        return [
            'index' => 'project.view',
            'content' => ProjectFileLink::PERMISSION,
        ];
    }

    /**
     * What the project page lists of the project's files: its checkout for
     * a git project, its directory for a manual one
     * (ProjectCheckout::root()); none without one.
     *
     * @return array{data: mixed}|array{error: array{message: string}}
     */
    public function actionIndex(int $id): array
    {
        $project = $this->findProject($id);
        if ($this->viewerOf($project) === null) {
            return $this->error('Forbidden.', 403);
        }

        return $this->success($this->listingOf($project));
    }

    /**
     * The file named by the query parameter path, which the reader takes as
     * it comes, as the reader page does: missing is empty, a list
     * (path[]=x) is no text.
     *
     * @return array{data: mixed}|array{error: array<string, mixed>}
     */
    public function actionContent(int $id): array
    {
        $project = $this->findProject($id);
        $userId = $this->viewerOf($project);
        if ($userId === null) {
            return $this->error('Forbidden.', 403);
        }
        /** @var ProjectFileReader $reader */
        $reader = \Yii::$app->get('projectFileReader');
        $file = $reader->readAndAudit($project, \Yii::$app->request->get('path', ''), $userId, ProjectFileReader::VIA_API);
        if (!$file->isAnswered()) {
            return $this->errorWithDetails((string)$file->reason, $file->httpStatus, ['outcome' => $file->outcome]);
        }

        return $this->success($this->contentOf($file));
    }

    /**
     * The branch (a git project's; null for a manual project), the commit
     * the files are at when the request reads them, when the project last
     * synced and its status; then what the project page lists
     * (ProjectFilesListing): the detected playbooks, the tree, the paths the
     * web server could not read (none while the project syncs) and the
     * page's note, every name as valid UTF-8 (ProjectFilesListing::scrubbed()).
     *
     * @return array{branch: string|null, commit: string|null, last_synced_at: int|null, status: string, playbooks: array<int, string>, tree: array<int, array{name: string, rel: string, type: string, children: array<int, mixed>}>, unreadable: list<string>, note: string|null}
     */
    private function listingOf(Project $project): array
    {
        /** @var ProjectCheckout $checkout */
        $checkout = \Yii::$app->get('projectCheckout');
        $files = ProjectFilesListing::of($project, $checkout)->scrubbed();

        return [
            'branch' => $project->scm_type === Project::SCM_TYPE_GIT ? (string)$project->scm_branch : null,
            'commit' => $files->root === null ? null : $checkout->commit($files->root),
            'last_synced_at' => $project->last_synced_at === null ? null : (int)$project->last_synced_at,
            'status' => (string)$project->status,
            'playbooks' => $files->playbooks,
            'tree' => $files->tree,
            'unreadable' => $files->unreadable,
            'note' => $files->note,
        ];
    }

    /**
     * A file the reader answers: its text (null for a whole-file vault) and
     * what the reader page shows with it.
     *
     * @return array{path: string, commit: string|null, bytes: int, language: string, whole_file_vault: bool, masked_values: int, content: string|null}
     */
    private function contentOf(ProjectFile $file): array
    {
        return [
            'path' => $file->path,
            'commit' => $file->commit,
            'bytes' => $file->bytes,
            'language' => $file->language,
            'whole_file_vault' => $file->wholeFileVault,
            'masked_values' => $file->maskedValues,
            'content' => $file->content,
        ];
    }

    /**
     * The ID of the signed-in user when they have view access to $project
     * (ProjectAccessChecker::canView()); null when they have not.
     */
    private function viewerOf(Project $project): ?int
    {
        $userId = $this->currentUserId();

        return $userId !== null && $this->checker()->canView($userId, (int)$project->id) ? $userId : null;
    }

    private function findProject(int $id): Project
    {
        /** @var Project|null $project */
        $project = Project::findOne($id);
        if ($project === null) {
            throw new NotFoundHttpException(sprintf(ProjectFileController::PROJECT_NOT_FOUND, $id));
        }

        return $project;
    }
}
