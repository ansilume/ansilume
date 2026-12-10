<?php

declare(strict_types=1);

namespace app\components;

use app\components\vault\GitHeadReader;
use app\models\Project;
use app\services\ProjectService;
use yii\base\Component;

/**
 * Where the files of a project are, for every reader of them: the project
 * page (playbooks and tree), Parse Inventory of its file inventories, lint
 * and the vault scan; and where a runner runs its jobs (jobDirectory()).
 *
 * A git project's files are its checkout on the server
 * (ProjectService::localPath(), <workspace>/<project ID>). A manual
 * project's files are its directory (local_path), which may be a Yii alias
 * (@runtime/...) or a path relative to the application's base path, as older
 * records hold; never a directory inside the checkout of another project
 * (<workspace>/<ID> of another project), which belongs to that project's
 * teams (OTHER_CHECKOUT), nor the workspace or a directory above it, which
 * holds the checkouts of all projects (HOLDS_CHECKOUTS); a directory under
 * the workspace whose name is no number, such as <workspace>/shared, is
 * nobody's checkout. The rule reads the directory as it is named, with "."
 * and ".." resolved, and where it really is, after symlinks: a runner has a
 * filesystem of its own, where the server cannot follow a symlink. It is
 * checked on every save of a manual project (Project's rule of local_path),
 * again whenever the directory is read (root()) and when a runner claims a
 * job of the project (JobClaimService), so a manual project stored before
 * the rule reads and runs nothing of another checkout.
 */
class ProjectCheckout extends Component
{
    /**
     * Why a manual project's directory is refused: the error of the form's
     * directory field and the API's 422 on a save, what the readers say
     * instead of reading it, and why the claim fails a job of the project.
     */
    public const OTHER_CHECKOUT = 'The directory lies inside the checkout of another project.';

    /**
     * Why a manual project's directory is refused when it is the workspace
     * (ProjectService::workspace()) or a directory above it, such as
     * @runtime or /var/www: it holds the checkout of every project. Shown
     * and answered wherever OTHER_CHECKOUT is.
     */
    public const HOLDS_CHECKOUTS = 'The directory holds the checkouts of all projects.';

    /**
     * The service whose workspace holds the checkouts; null: the
     * application's projectService, as it is at each call.
     */
    public ?ProjectService $projectService = null;

    /**
     * The absolute directory of the project's files, or null: none, or none
     * that may be read. Git: its checkout, when it is a directory (none for
     * a project that has no ID yet). Manual: its directory, when it is one
     * and refusal() does not refuse it.
     */
    public function root(Project $project): ?string
    {
        clearstatcache(true);
        $projectId = self::idOf($project);
        if ($project->scm_type !== Project::SCM_TYPE_MANUAL) {
            $checkout = $projectId === null ? null : $this->projects()->localPath($project);

            return $checkout !== null && is_dir($checkout) ? $checkout : null;
        }
        $stored = (string)$project->local_path;
        $directory = self::manualDirectory($stored);
        if ($directory === null || $this->refusal($projectId, $stored) !== null) {
            return null;
        }

        return $directory;
    }

    /**
     * Why $directory, named as a manual project's local_path names it, may
     * not be the directory of project $projectId (null: a new project), or
     * null when it may: OTHER_CHECKOUT when it is the checkout of another
     * project or a directory in one (<workspace>/<n> or below, for any
     * number <n> but $projectId; for a new project every checkout is another
     * project's), HOLDS_CHECKOUTS when it is the workspace or a directory
     * above it. Both as it is named, "." and ".." resolved without asking
     * the filesystem (a Yii alias resolved, a relative path under the
     * application's base path), and where it really is, after symlinks,
     * when it exists. A directory that exists nowhere is refused by its name
     * alone.
     */
    public function refusal(?int $projectId, string $directory): ?string
    {
        return $this->refusals($projectId, $directory)[0] ?? null;
    }

    /**
     * Whether refusal() refuses $directory as the checkout of another
     * project, or a directory in one (OTHER_CHECKOUT).
     */
    public function isInsideAnotherCheckout(?int $projectId, string $directory): bool
    {
        return in_array(self::OTHER_CHECKOUT, $this->refusals($projectId, $directory), true);
    }

    /**
     * Why root() refuses the project's directory, so readers say that
     * instead of reading it and the claim fails its jobs: refusal() of a
     * manual project's directory; null for a git project, and for a manual
     * one whose directory is not refused.
     */
    public function refusalOf(Project $project): ?string
    {
        if ($project->scm_type !== Project::SCM_TYPE_MANUAL) {
            return null;
        }

        return $this->refusal(self::idOf($project), (string)$project->local_path);
    }

    /**
     * The directory a runner runs the jobs of $project in, as the claim
     * sends it (project_path): a git project's checkout
     * (ProjectService::localPath()), where a runner clones it whether or not
     * the server has it, whatever its stored local_path says; a manual
     * project's directory as stored (null for none), which may exist on the
     * runners only. It asks no filesystem: a runner's is its own. The claim
     * fails a job of a manual project whose directory refusalOf() refuses
     * before it asks.
     */
    public function jobDirectory(Project $project): ?string
    {
        if ($project->scm_type !== Project::SCM_TYPE_MANUAL) {
            return $this->projects()->localPath($project);
        }

        return $project->local_path;
    }

    /**
     * The commit the checkout at $root is at, read from its .git directory
     * without running git; null when it has none that can be read.
     */
    public function commit(string $root): ?string
    {
        return GitHeadReader::sha($root);
    }

    /**
     * Every reason refusal() has to refuse $directory for project
     * $projectId: one for each path of it (pathsOf()) and of the workspace
     * that it is refused against.
     *
     * @return list<string>
     */
    private function refusals(?int $projectId, string $directory): array
    {
        clearstatcache(true);
        $workspace = $this->projects()->workspace();
        $workspaces = array_unique(array_filter(
            [self::normalized($workspace), realpath($workspace)],
            static fn (string|false|null $path): bool => is_string($path)
        ));
        $refusals = [];
        foreach (self::pathsOf($directory) as $path) {
            foreach ($workspaces as $checkouts) {
                $refusals[] = self::refusalWithin($projectId, $path, $checkouts);
            }
        }

        return array_values(array_filter($refusals, static fn (?string $refusal): bool => $refusal !== null));
    }

    /**
     * Why the absolute $path may not be the directory of project
     * $projectId, against the workspace $workspace; null when it may. A
     * checkout is always <workspace>/<ID> (ProjectService::localPath()), so
     * only a first name under the workspace that is all digits is one, and
     * another project's unless it is $projectId as text (07 is not 7); a
     * directory such as <workspace>/shared is nobody's checkout, and one
     * that is a symlink into a checkout is refused where it really is.
     */
    private static function refusalWithin(?int $projectId, string $path, string $workspace): ?string
    {
        if (str_starts_with($workspace . '/', rtrim($path, '/') . '/')) {
            return self::HOLDS_CHECKOUTS;
        }
        if (!str_starts_with($path, $workspace . '/')) {
            return null;
        }
        $checkout = explode('/', substr($path, strlen($workspace) + 1), 2)[0];
        if (!ctype_digit($checkout)) {
            return null;
        }

        return $projectId === null || $checkout !== (string)$projectId ? self::OTHER_CHECKOUT : null;
    }

    private function projects(): ProjectService
    {
        if ($this->projectService !== null) {
            return $this->projectService;
        }
        /** @var ProjectService $service */
        $service = \Yii::$app->get('projectService');

        return $service;
    }

    private static function idOf(Project $project): ?int
    {
        // Read as stored: an unsaved project has no ID, which Project's @property int $id does not say.
        $id = $project->getAttribute('id');

        return $id === null ? null : (int)$id;
    }

    /**
     * The absolute paths that $stored names: as a Yii alias (a plain path
     * stays as it is) and, unless it is absolute, under the application's
     * base path, each with "." and ".." resolved by name; and where the
     * directory that root() reads really is, after symlinks. None for no
     * directory ('').
     *
     * @return list<string>
     */
    private static function pathsOf(string $stored): array
    {
        if ($stored === '') {
            return [];
        }
        $named = [\Yii::getAlias($stored, false)];
        if (!str_starts_with($stored, '/')) {
            $named[] = \Yii::$app->basePath . '/' . $stored;
        }
        $paths = [];
        foreach ($named as $path) {
            $paths[] = is_string($path) ? self::normalized($path) : null;
        }
        $paths[] = self::realDirectory($stored);

        return array_values(array_unique(array_filter($paths, static fn (?string $path): bool => $path !== null)));
    }

    /**
     * The absolute $path with "." and ".." resolved by name, as a runner
     * would reach it; null for a relative path. It ends at a NUL byte, as
     * it does for the system.
     */
    private static function normalized(string $path): ?string
    {
        if (!str_starts_with($path, '/')) {
            return null;
        }
        $segments = [];
        foreach (explode('/', explode("\0", $path, 2)[0]) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return '/' . implode('/', $segments);
    }

    /**
     * A manual project's local_path as a directory: a Yii alias resolved,
     * then a path relative to the application's base path; null when
     * neither is a directory.
     */
    private static function manualDirectory(string $stored): ?string
    {
        if ($stored === '') {
            return null;
        }
        $resolved = \Yii::getAlias($stored, false);
        if (is_string($resolved) && is_dir($resolved)) {
            return $resolved;
        }
        $relative = \Yii::$app->basePath . '/' . $stored;

        return is_dir($relative) ? $relative : null;
    }

    /**
     * Where the directory $stored names really is, after symlinks; null when
     * it names none. is_dir() takes a path with a NUL byte for none, so
     * realpath(), which throws on one, never sees it.
     */
    private static function realDirectory(string $stored): ?string
    {
        $directory = self::manualDirectory($stored);
        $real = $directory === null ? false : realpath($directory);

        return $real === false ? null : $real;
    }
}
