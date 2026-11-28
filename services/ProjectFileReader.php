<?php

declare(strict_types=1);

namespace app\services;

use app\components\GitSyncDiagnostics;
use app\components\ProjectCheckout;
use app\components\ProjectFile;
use app\components\ProjectFilePath;
use app\components\ProjectFileRefusal;
use app\components\ProjectFileText;
use app\components\vault\AnsibleCfgVaultReader;
use app\components\vault\AnsibleCfgVaultSettings;
use app\components\vault\VaultFindings;
use app\models\AuditLog;
use app\models\Project;
use yii\base\Component;

/**
 * Reads one file of a git project's checkout on the server for the reader
 * page and the API (component projectFileReader): the file as text, a
 * whole-file vault without its content, or the refusal with its HTTP status
 * and reason (ProjectFile). It never decrypts and never runs anything
 * (ProjectFileReaderNeverDecryptsTest), and it does not depend on the web
 * request: the page and the API check access first, then call
 * readAndAudit().
 *
 * The checks come in this order: the path's text; the project (a git
 * project, not syncing, with a checkout); where the path leads in the
 * checkout (ProjectFilePath::resolve(): nothing hidden, no symlinked
 * directory, not out of the checkout); the vault password sources, which
 * the root ansible.cfg names: while the root has one whose settings cannot
 * be read, no file is shown (cfg_unreadable); then the file, opened once:
 * a regular file, readable, the one at the path checked
 * (ProjectFilePath::refuseSwapped()), at most ProjectFile::MAX_BYTES, no
 * NUL byte in its first ProjectFile::BINARY_PROBE_BYTES. Its text is
 * scrubbed, its vault ciphertext masked and the credentials of its URLs
 * redacted (GitSyncDiagnostics::redactUrl()). A sync that moved the
 * checkout to another commit while the file was read, or swapped a
 * directory of the path for a symlink before the open, refuses it as
 * syncing.
 */
class ProjectFileReader extends Component
{
    /** readAndAudit(): a read of the reader page. */
    public const VIA_WEB = 'web';

    /** readAndAudit(): a read of the API (GET /api/v1/projects/{id}/files/content). */
    public const VIA_API = 'api';

    /** readAndAudit() was told another channel than VIA_WEB or VIA_API; sprintf(): the channel. */
    public const UNKNOWN_VIA = 'A project file is read through the web or the API, not through "%s".';

    /**
     * Where the files of a project are; null: the application's
     * projectCheckout, as it is at each call.
     */
    public ?ProjectCheckout $checkout = null;

    /**
     * The file at $path (the requested value, which may be no text) of the
     * project's checkout, or why it is not shown.
     */
    public function read(Project $project, mixed $path): ProjectFile
    {
        $named = self::named($path);
        $commit = null;
        try {
            $relative = ProjectFilePath::requested($path);
            $named = self::named($relative);
            $root = $this->rootOf($project);
            $commit = $this->checkout()->commit($root);
            $file = $this->fileAt($root, $relative, $named, $commit);
            $this->refuseChangedCommit($root, $commit);

            return $file;
        } catch (ProjectFileRefusal $refusal) {
            return ProjectFile::refused($named, $refusal->outcome, $refusal->getMessage(), $commit, $refusal->bytes);
        }
    }

    /**
     * read(), audited: one project.file-read entry for the project, as user
     * $userId, with the path, the commit, the size, the outcome and $via;
     * never the content. Refusals are audited too.
     *
     * @param string $via VIA_WEB or VIA_API
     * @throws \InvalidArgumentException for another $via (UNKNOWN_VIA), before anything is read
     */
    public function readAndAudit(Project $project, mixed $path, int $userId, string $via): ProjectFile
    {
        if (!in_array($via, [self::VIA_WEB, self::VIA_API], true)) {
            throw new \InvalidArgumentException(sprintf(self::UNKNOWN_VIA, $via));
        }
        $file = $this->read($project, $path);
        \Yii::$app->get('auditService')->log(AuditLog::ACTION_PROJECT_FILE_READ, 'project', (int)$project->id, $userId, [
            'path' => $file->path,
            'commit' => $file->commit,
            'bytes' => $file->bytes,
            'outcome' => $file->outcome,
            'via' => $via,
        ]);

        return $file;
    }

    /**
     * Opens the file at the absolute $path for reading, once. SplFileObject
     * throws where fopen() warns: a RuntimeException for a file it cannot
     * open, a LogicException for a directory.
     */
    protected function open(string $path): \SplFileObject
    {
        return new \SplFileObject($path, 'rb');
    }

    /**
     * The settings of the root ansible.cfg (AnsibleCfgVaultReader), opened
     * once; null when there is none it can read.
     */
    protected function readVaultSettings(string $root): ?AnsibleCfgVaultSettings
    {
        return AnsibleCfgVaultReader::readIfReadable($root);
    }

    /**
     * The real path of the project's checkout.
     *
     * @throws ProjectFileRefusal not_synced: a manual project, a git project
     *         that never synced (no last_synced_at: whatever directory is at
     *         its path is not its checkout, such as one of a deleted project
     *         with the same ID after a restore), or one without its
     *         checkout; syncing: the project syncs
     */
    private function rootOf(Project $project): string
    {
        if ($project->scm_type === Project::SCM_TYPE_MANUAL) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_SYNCED, ProjectFile::MANUAL_PROJECT);
        }
        if ($project->status === Project::STATUS_SYNCING) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_SYNCING, ProjectFile::SYNC_RUNNING);
        }
        if ($project->last_synced_at === null) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_SYNCED, ProjectFile::NO_CHECKOUT);
        }
        $root = $this->checkout()->root($project);
        $real = $root === null ? false : realpath($root);
        if ($real === false) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_SYNCED, ProjectFile::NO_CHECKOUT);
        }

        return $real;
    }

    /**
     * The file the normalised $relative leads to in the checkout at $root,
     * shown as $named.
     *
     * @throws ProjectFileRefusal
     */
    private function fileAt(string $root, string $relative, string $named, ?string $commit): ProjectFile
    {
        clearstatcache(true);
        $resolved = ProjectFilePath::resolve($root, $relative);
        $this->refusePasswordSource($root, $resolved);
        $raw = $this->content($resolved === '' ? $root : $root . '/' . $resolved);
        $text = ProjectFileText::of($raw);
        if (ProjectFileText::isWholeFileVault($resolved, $text)) {
            return ProjectFile::vaultFile($named, strlen($raw), $commit);
        }
        $masked = ProjectFileText::masked($text);

        return ProjectFile::shown($named, GitSyncDiagnostics::redactUrl($masked['text']), strlen($raw), $commit, $masked['masked']);
    }

    /**
     * @param string $resolved where the path leads, relative to the real root
     * @throws ProjectFileRefusal password_source: a password file or script
     *         of the root ansible.cfg, or a well-known password file name in
     *         the root (VaultFindings::passwordSourcePaths()); cfg_unreadable:
     *         the root ansible.cfg cannot be read (vaultSettings())
     */
    private function refusePasswordSource(string $root, string $resolved): void
    {
        if (in_array($resolved, VaultFindings::passwordSourcePaths($root, $this->vaultSettings($root)), true)) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_PASSWORD_SOURCE, ProjectFile::PASSWORD_SOURCE);
        }
    }

    /**
     * The vault settings of the root ansible.cfg; none when the root has no
     * entry of that name, neither when the read began nor after it.
     *
     * @throws ProjectFileRefusal cfg_unreadable: the root has an entry named
     *         ansible.cfg (a file, a symlink, anything lstat() sees) whose
     *         settings cannot be read, or had one when the read began (a
     *         sync removed or swapped it meanwhile): which files are vault
     *         password sources is not known
     */
    private function vaultSettings(string $root): AnsibleCfgVaultSettings
    {
        $path = $root . '/' . AnsibleCfgVaultReader::FILE;
        $was = self::typeOf($path) !== null;
        $settings = $this->readVaultSettings($root);
        if ($settings !== null) {
            return $settings;
        }
        // What lstat() found a moment ago may have changed since.
        clearstatcache();
        if ($was || self::typeOf($path) !== null) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_CFG_UNREADABLE, ProjectFile::CFG_UNREADABLE);
        }

        return AnsibleCfgVaultSettings::none();
    }

    /**
     * The bytes of the regular file at $path, opened once, checked to be
     * the file at $path (ProjectFilePath::refuseSwapped()) and read no
     * further than one byte past ProjectFile::MAX_BYTES.
     *
     * @throws ProjectFileRefusal not_found, not_a_file, unreadable, syncing, too_large, binary
     */
    private function content(string $path): string
    {
        self::refuseIrregular($path);
        $file = $this->opened($path);
        ProjectFilePath::refuseSwapped($path, $file);
        // fread() gives false only for a read error, which PHP reports as a
        // notice that the error handler turns into an exception first.
        $raw = (string)$file->fread(ProjectFile::MAX_BYTES + 1);
        if (strlen($raw) > ProjectFile::MAX_BYTES) {
            $stat = $file->fstat();
            $size = max(is_int($stat['size'] ?? null) ? $stat['size'] : 0, strlen($raw));
            throw new ProjectFileRefusal(
                ProjectFile::OUTCOME_TOO_LARGE,
                sprintf(ProjectFile::FILE_TOO_LARGE, $size, ProjectFile::MAX_BYTES),
                $size
            );
        }
        if (str_contains(substr($raw, 0, ProjectFile::BINARY_PROBE_BYTES), "\0")) {
            throw new ProjectFileRefusal(
                ProjectFile::OUTCOME_BINARY,
                sprintf(ProjectFile::BINARY_FILE, ProjectFile::BINARY_PROBE_BYTES)
            );
        }

        return $raw;
    }

    /**
     * Refuses anything but a regular file by its type, before it is opened:
     * opening a FIFO waits for a writer.
     *
     * @throws ProjectFileRefusal not_found, unreadable (missingOrUnreadable()), not_a_file
     */
    private static function refuseIrregular(string $path): void
    {
        $type = self::typeOf($path);
        if ($type === null) {
            throw self::missingOrUnreadable($path);
        }
        if ($type !== 'file') {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_A_FILE, ProjectFile::NOT_REGULAR_FILE);
        }
    }

    /**
     * Why the entry at $path, whose type cannot be read, is not shown:
     * unreadable when its directory may be listed but not entered and
     * lists it, as the listing marks it (ProjectFilesystemScanner::examined():
     * lstat() fails in such a directory); not_found otherwise.
     */
    private static function missingOrUnreadable(string $path): ProjectFileRefusal
    {
        $directory = dirname($path);
        if (is_dir($directory) && !is_dir($directory . '/.') && self::lists($directory, basename($path))) {
            return new ProjectFileRefusal(ProjectFile::OUTCOME_UNREADABLE, ProjectFile::FILE_UNREADABLE);
        }

        return new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_FOUND, ProjectFile::FILE_NOT_FOUND);
    }

    /**
     * Whether the directory $directory lists an entry named $name; false
     * when it cannot be listed. FilesystemIterator throws where scandir()
     * warns, and reads names only, which needs no entering.
     */
    private static function lists(string $directory, string $name): bool
    {
        try {
            $entries = new \FilesystemIterator($directory, \FilesystemIterator::KEY_AS_FILENAME | \FilesystemIterator::CURRENT_AS_PATHNAME);

            return array_key_exists($name, iterator_to_array($entries));
        } catch (\UnexpectedValueException $e) {
            return false;
        }
    }

    /**
     * The file at $path, opened: one that cannot be opened is unreadable
     * while it is there and not found once it is gone (a sync removed it
     * since its type was checked); one that became a directory is no file.
     * SplFileObject throws a ValueError for a path with a NUL byte, which no
     * path the reader takes has.
     *
     * @throws ProjectFileRefusal not_found, not_a_file, unreadable
     */
    private function opened(string $path): \SplFileObject
    {
        try {
            return $this->open($path);
        } catch (\LogicException $e) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_A_FILE, ProjectFile::NOT_REGULAR_FILE);
        } catch (\RuntimeException | \ValueError $e) {
            // What lstat() found a moment ago may be gone since.
            clearstatcache();
            throw self::typeOf($path) === null
                ? new ProjectFileRefusal(ProjectFile::OUTCOME_NOT_FOUND, ProjectFile::FILE_NOT_FOUND)
                : new ProjectFileRefusal(ProjectFile::OUTCOME_UNREADABLE, ProjectFile::FILE_UNREADABLE);
        }
    }

    /**
     * The type of the entry at $path itself (lstat(): 'file', 'dir', 'link',
     * 'fifo', ...), or null when there is none. SplFileInfo::getType()
     * throws where filetype() warns, and a ValueError for a NUL byte.
     */
    private static function typeOf(string $path): ?string
    {
        try {
            $type = (new \SplFileInfo($path))->getType();
        } catch (\RuntimeException | \ValueError $e) {
            return null;
        }

        return $type === false ? null : $type;
    }

    /**
     * @throws ProjectFileRefusal syncing: the checkout is at another commit
     *         than when the read began
     */
    private function refuseChangedCommit(string $root, ?string $commit): void
    {
        if ($this->checkout()->commit($root) !== $commit) {
            throw new ProjectFileRefusal(ProjectFile::OUTCOME_SYNCING, ProjectFile::CHECKOUT_CHANGED);
        }
    }

    /**
     * How a result names the requested path: as valid UTF-8, at most
     * ProjectFile::MAX_PATH_BYTES, every control character a ?, as
     * mb_scrub() names an invalid byte, for the page, the JSON of the API
     * and the immutable audit entry; '' for a value that is no text. Only a
     * refused path can hold a control character (PATH_CONTROL_CHARACTER).
     */
    private static function named(mixed $path): string
    {
        if (!is_string($path)) {
            return '';
        }
        $text = mb_scrub(mb_strcut($path, 0, ProjectFile::MAX_PATH_BYTES, 'UTF-8'), 'UTF-8');

        return (string)preg_replace('/[\x00-\x1F\x7F]/', '?', $text);
    }

    private function checkout(): ProjectCheckout
    {
        if ($this->checkout !== null) {
            return $this->checkout;
        }
        /** @var ProjectCheckout $checkout */
        $checkout = \Yii::$app->get('projectCheckout');

        return $checkout;
    }
}
