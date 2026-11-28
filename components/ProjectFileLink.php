<?php

declare(strict_types=1);

namespace app\components;

use app\models\Project;
use app\models\User;
use yii\web\User as WebUser;

/**
 * The links of the pages to the reader page (project-file/view): the
 * detected playbooks and the file entries of the tree on the project page,
 * the playbook of a job template and of a job (JobCommit). A page links a
 * file only for a user who may read project files (project.read-files; a
 * superadmin holds every permission, as in the access filter) and only of a
 * git project, whose checkout the reader shows. The pages that link have
 * checked view access to the project, and the reader checks it again.
 */
final class ProjectFileLink
{
    /** The route of the reader page. */
    public const ROUTE = '/project-file/view';

    /** The permission the reader page needs, besides view access to the project. */
    public const PERMISSION = 'project.read-files';

    /**
     * Whether a page links the files of $project (null: none) to the reader
     * for $user.
     */
    public static function allowed(?Project $project, WebUser $user): bool
    {
        if ($project === null || $project->scm_type !== Project::SCM_TYPE_GIT) {
            return false;
        }
        $identity = $user->identity;

        return ($identity instanceof User && (bool)$identity->is_superadmin) || $user->can(self::PERMISSION);
    }

    /**
     * The route of the reader page for the file at $path of $project, as
     * given: the reader decides whether it shows it.
     *
     * @return array{0: string, id: int, path: string}
     */
    public static function route(Project $project, string $path): array
    {
        return [self::ROUTE, 'id' => (int)$project->id, 'path' => $path];
    }
}
