<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\ProjectFileLink;
use app\models\Project;
use app\models\User;
use app\services\ProjectAccessChecker;
use app\services\ProjectFileReader;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * The reader page (GET /project-file/view?id=<project>&path=<file>): one
 * file of a git project's checkout on the server, as text with line
 * numbers, under a header that names the version the server has; Git stays
 * the only way to change it.
 *
 * Access: project.read-files in the access filter, then 404 for an unknown
 * project, then 403 without view access to the project
 * (ProjectAccessChecker::canView()), before anything is read. The reader
 * (ProjectFileReader::readAndAudit()) decides what it shows and audits the
 * read; the page answers with its HTTP status and shows its reason for a
 * refusal.
 */
class ProjectFileController extends BaseController
{
    /** The 403 of a user who may read files but not see the project. */
    public const NO_ACCESS = 'You do not have access to this project.';

    /**
     * The 404 of a project that does not exist, on the page and in the API
     * (api\v1\ProjectFilesController); sprintf(): its ID.
     */
    public const PROJECT_NOT_FOUND = 'Project #%d not found.';

    /** Under the version header of a git project; sprintf(): its branch. */
    public const VERSION_NOTE = 'Jobs fetch the head of %s when they start; this is the server\'s copy from the last sync.';

    /** Instead of the text of an empty file. */
    public const EMPTY_FILE = 'The file is empty.';

    /** Above a text with masked inline vault values; sprintf(): their number, VaultValueMasker::MARKER. */
    public const MASKED_VALUES = 'Inline vault values shown as %2$s: %1$d.';

    /**
     * Above a text of a language that is too large to highlight
     * (ProjectFileDisplay::highlights()); sprintf():
     * ProjectFileDisplay::HIGHLIGHT_MAX_BYTES, HIGHLIGHT_MAX_LINES.
     */
    public const HIGHLIGHT_SKIPPED = 'Shown without highlighting: the reader highlights files of up to %1$d bytes and %2$d lines.';

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function accessRules(): array
    {
        return [
            ['actions' => ['view'], 'allow' => true, 'roles' => [ProjectFileLink::PERMISSION]],
        ];
    }

    /**
     * The file named by the query parameter path, which the reader takes as
     * it comes: missing is empty, a list is no text.
     */
    public function actionView(int $id): string
    {
        $project = Project::findOne($id);
        if ($project === null) {
            throw new NotFoundHttpException(sprintf(self::PROJECT_NOT_FOUND, $id));
        }
        $userId = (int)\Yii::$app->user->id;
        /** @var ProjectAccessChecker $checker */
        $checker = \Yii::$app->get('projectAccessChecker');
        if (!$checker->canView($userId, (int)$project->id)) {
            throw new ForbiddenHttpException(self::NO_ACCESS);
        }
        /** @var ProjectFileReader $reader */
        $reader = \Yii::$app->get('projectFileReader');
        $file = $reader->readAndAudit($project, \Yii::$app->request->get('path', ''), $userId, ProjectFileReader::VIA_WEB);
        \Yii::$app->response->statusCode = $file->httpStatus;

        return $this->render('view', [
            'project' => $project,
            'file' => $file,
            'canSync' => $project->scm_type === Project::SCM_TYPE_GIT
                && $this->userCan('project.update')
                && $checker->canOperate($userId, (int)$project->id),
        ]);
    }

    /**
     * Whether the signed-in user holds $permission; superadmins hold every
     * permission, as in the access rules.
     */
    private function userCan(string $permission): bool
    {
        $identity = \Yii::$app->user->identity;

        return ($identity instanceof User && (bool)$identity->is_superadmin) || \Yii::$app->user->can($permission);
    }
}
