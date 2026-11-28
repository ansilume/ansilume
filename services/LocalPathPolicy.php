<?php

declare(strict_types=1);

namespace app\services;

use app\models\Project;

/**
 * Who sets the server directory of a manual project: only users with
 * project.local-path (PERMISSION, the admin role; superadmins hold every
 * permission). A save that makes a project manual, a new manual project
 * included, or that changes the directory (local_path) of any project
 * needs it; everyone who may change the project keeps changing the rest of
 * it. The files of a git project are its checkout
 * (ProjectService::localPath()), whatever its local_path holds, which its
 * sync sets; but a git project made manual keeps its local_path as its
 * directory, so nobody without the permission writes one there either
 * (the form does not send the disabled field; a crafted request did).
 *
 * Why: a manual project's directory is read on the server (the project
 * page, Parse Inventory, lint, the vault scan) and runners run its jobs
 * there, and a new project has no team, so every signed-in user may see
 * it. Whoever chooses the directory chooses what they read and run there.
 * Wherever it is chosen, it never lies inside the checkout of another
 * project nor holds the checkouts (ProjectCheckout::refusal()).
 *
 * The web form disables the directory field for users without the
 * permission and shows REFUSED as the field's error; the API answers 403.
 */
final class LocalPathPolicy
{
    /** The permission that sets the server directory of manual projects. */
    public const PERMISSION = 'project.local-path';

    /**
     * Why a save was refused: the error of the form's directory field, and
     * the API's 403. Also the hint of the disabled field.
     */
    public const REFUSED = 'Only administrators set the server directory of a manual project.';

    /**
     * REFUSED when the save of $project (its attributes as they are to be
     * saved) makes it manual or changes its directory, whatever its type,
     * and $maySetDirectory is false; otherwise null. A directory sent as
     * stored is no change; null and '' are both none, and a value that is
     * no text (a list of a crafted form) always differs.
     */
    public function refusal(Project $project, bool $maySetDirectory): ?string
    {
        if ($maySetDirectory) {
            return null;
        }
        $becomesManual = $project->scm_type === Project::SCM_TYPE_MANUAL
            && $project->getOldAttribute('scm_type') !== Project::SCM_TYPE_MANUAL;
        $directoryChanges = self::directory($project->getOldAttribute('local_path')) !== self::directory($project->getAttribute('local_path'));

        return $becomesManual || $directoryChanges ? self::REFUSED : null;
    }

    /**
     * A directory as text, '' for none; null for a value that is no text.
     */
    private static function directory(mixed $value): ?string
    {
        if ($value === null) {
            return '';
        }

        return is_string($value) ? $value : null;
    }
}
