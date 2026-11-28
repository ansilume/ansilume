<?php

declare(strict_types=1);

namespace app\components;

/**
 * What the project file reader (ProjectFileReader) answers for one
 * requested file of a git project's checkout: the file as text (shown), a
 * whole-file vault without its content (vault_file), or a refusal, each with
 * the HTTP status the reader page and the API answer it with (STATUSES) and
 * the reason they name (a constant of this class, sprintf() where it names a
 * number).
 *
 * The text is what the checkout holds, never decrypted: invalid UTF-8
 * scrubbed, line ends made LF and a byte order mark left out, inline vault
 * values masked (VaultValueMasker::MARKER) and the credentials of URLs
 * redacted. Plaintext secrets committed to the repository are shown as they
 * are: they belong in Ansible Vault.
 */
final class ProjectFile
{
    public const OUTCOME_SHOWN = 'shown';
    public const OUTCOME_VAULT_FILE = 'vault_file';
    public const OUTCOME_INVALID_PATH = 'invalid_path';
    public const OUTCOME_HIDDEN_PATH = 'hidden_path';
    public const OUTCOME_OUTSIDE = 'outside';
    public const OUTCOME_PASSWORD_SOURCE = 'password_source';
    public const OUTCOME_NOT_FOUND = 'not_found';
    public const OUTCOME_NOT_A_FILE = 'not_a_file';
    public const OUTCOME_UNREADABLE = 'unreadable';
    public const OUTCOME_TOO_LARGE = 'too_large';
    public const OUTCOME_BINARY = 'binary';
    public const OUTCOME_NOT_SYNCED = 'not_synced';
    public const OUTCOME_SYNCING = 'syncing';
    public const OUTCOME_CFG_UNREADABLE = 'cfg_unreadable';

    /**
     * The HTTP status of each outcome: 200 for the two the page and the API
     * show, the status of the refusal for every other.
     */
    public const STATUSES = [
        self::OUTCOME_SHOWN => 200,
        self::OUTCOME_VAULT_FILE => 200,
        self::OUTCOME_INVALID_PATH => 400,
        self::OUTCOME_HIDDEN_PATH => 403,
        self::OUTCOME_OUTSIDE => 403,
        self::OUTCOME_PASSWORD_SOURCE => 403,
        self::OUTCOME_NOT_FOUND => 404,
        self::OUTCOME_NOT_A_FILE => 422,
        self::OUTCOME_UNREADABLE => 404,
        self::OUTCOME_TOO_LARGE => 413,
        self::OUTCOME_BINARY => 415,
        self::OUTCOME_NOT_SYNCED => 409,
        self::OUTCOME_SYNCING => 409,
        self::OUTCOME_CFG_UNREADABLE => 409,
    ];

    /** The outcomes that refuse the file: every one but shown and vault_file. */
    private const REFUSALS = [
        self::OUTCOME_INVALID_PATH => true,
        self::OUTCOME_HIDDEN_PATH => true,
        self::OUTCOME_OUTSIDE => true,
        self::OUTCOME_PASSWORD_SOURCE => true,
        self::OUTCOME_NOT_FOUND => true,
        self::OUTCOME_NOT_A_FILE => true,
        self::OUTCOME_UNREADABLE => true,
        self::OUTCOME_TOO_LARGE => true,
        self::OUTCOME_BINARY => true,
        self::OUTCOME_NOT_SYNCED => true,
        self::OUTCOME_SYNCING => true,
        self::OUTCOME_CFG_UNREADABLE => true,
    ];

    /** The longest path the reader takes, in bytes. */
    public const MAX_PATH_BYTES = 512;

    /** The largest file the reader shows, in bytes. */
    public const MAX_BYTES = 524288;

    /** How many bytes from its start a file may not hold a NUL byte in to count as text. */
    public const BINARY_PROBE_BYTES = 8192;

    /** invalid_path: the path is no text (none, a list, a number). */
    public const PATH_NOT_TEXT = 'The path must be text.';

    /** invalid_path: the path is empty. */
    public const PATH_EMPTY = 'Name the file to show: the path is empty.';

    /** invalid_path; sprintf(): MAX_PATH_BYTES. */
    public const PATH_TOO_LONG = 'The path is longer than %d bytes.';

    /** invalid_path: a NUL byte, a line break or another control character. */
    public const PATH_CONTROL_CHARACTER = 'The path contains a control character.';

    /** invalid_path: a ".." segment, between slashes or backslashes. */
    public const PATH_PARENT_SEGMENT = 'The path contains a ".." segment.';

    /**
     * hidden_path: a segment of the path, as requested or where a symlink
     * leads, starts with "." (.git/config holds the remote URL with its
     * credentials).
     */
    public const HIDDEN_NAME = 'Files and directories whose name starts with "." are not shown.';

    /** outside: a symlink leads out of the checkout, or the path passes through a symlinked directory. */
    public const LEAVES_CHECKOUT = 'The path leads outside the checkout or through a symlinked directory.';

    /**
     * password_source: a vault password file or script of the root
     * ansible.cfg, or a well-known password file name in the root
     * (VaultFindings::passwordSourcePaths()).
     */
    public const PASSWORD_SOURCE = 'The file is a vault password source of the project and is not shown.';

    /** not_found: no such file, or a symlink that leads nowhere. */
    public const FILE_NOT_FOUND = 'The checkout has no file at this path.';

    /** not_a_file: a directory, a FIFO, a socket or a device. */
    public const NOT_REGULAR_FILE = 'The path names a directory or another entry that is not a regular file.';

    /** unreadable: the file is there, but the web server's user may not open it. */
    public const FILE_UNREADABLE = 'The file exists, but the web server may not read it.';

    /** too_large; sprintf(): the file's size, MAX_BYTES. */
    public const FILE_TOO_LARGE = 'The file has %1$d bytes; the reader shows files of up to %2$d bytes.';

    /** binary: a NUL byte in its first bytes; sprintf(): BINARY_PROBE_BYTES. */
    public const BINARY_FILE = 'The file is binary: it has a NUL byte in its first %d bytes.';

    /** not_synced: the reader shows the files of git projects only. */
    public const MANUAL_PROJECT = 'Ansilume shows the files of git projects only.';

    /** not_synced: a git project before its first sync, or one whose checkout is gone. */
    public const NO_CHECKOUT = 'The project has no checkout on the server yet: sync it first.';

    /** syncing: the project's status is syncing. */
    public const SYNC_RUNNING = 'The project is syncing: open the file again once the sync has finished.';

    /**
     * syncing: the checkout's commit changed while the file was read, or
     * the file the reader opened is no longer the one at its path (a sync
     * swapped a directory of the path, or the file, for a symlink).
     */
    public const CHECKOUT_CHANGED = 'The checkout changed while the file was read: open it again.';

    /**
     * cfg_unreadable: the root of the checkout has an ansible.cfg (a file,
     * a symlink, any entry) whose settings cannot be read, or had one when
     * the read began: which files are vault password sources is not known,
     * so no file of the project is shown until it can be read.
     */
    public const CFG_UNREADABLE = 'The repository\'s ansible.cfg cannot be read, so Ansilume cannot tell which files hold '
        . 'vault passwords: no file of the project is shown until it can be read.';

    /** vault_file: why the page and the API show the file without its content. */
    public const WHOLE_FILE_VAULT = 'The whole file is encrypted with Ansible Vault; its content is not shown.';

    /** refused() was given an outcome that is no refusal; sprintf(): the outcome. */
    public const NOT_A_REFUSAL = 'No refusal outcome: %s';

    /** The HTTP status of the outcome (STATUSES). */
    public readonly int $httpStatus;

    /** Whether the file is a whole-file vault (vault_file), shown without its content. */
    public readonly bool $wholeFileVault;

    /** The language the page highlights the text in (ProjectFileLanguage), '' for a refusal. */
    public readonly string $language;

    /**
     * @param string $path the path read, relative to the checkout as requested, or the requested text of an
     *                     invalid one (at most MAX_PATH_BYTES, valid UTF-8, control characters as ?)
     * @param string|null $reason a message constant of this class; null for a shown file
     * @param string|null $content the text, only for a shown file
     * @param int $bytes the file's size, as it is on disk; 0 when the reader did not get that far
     * @param string|null $commit the checkout's commit when the reader looked at it; null before, or without one
     * @param int $maskedValues how many inline vault values the text has masked
     */
    private function __construct(
        public readonly string $path,
        public readonly string $outcome,
        public readonly ?string $reason,
        #[\SensitiveParameter] public readonly ?string $content,
        public readonly int $bytes,
        public readonly ?string $commit,
        public readonly int $maskedValues,
    ) {
        $this->httpStatus = self::STATUSES[$outcome];
        $this->wholeFileVault = $outcome === self::OUTCOME_VAULT_FILE;
        $this->language = isset(self::REFUSALS[$outcome]) ? '' : ProjectFileLanguage::of($path);
    }

    /**
     * The file as text, masked and redacted.
     */
    public static function shown(
        string $path,
        #[\SensitiveParameter] string $content,
        int $bytes,
        ?string $commit,
        int $maskedValues
    ): self {
        return new self($path, self::OUTCOME_SHOWN, null, $content, $bytes, $commit, $maskedValues);
    }

    /**
     * A whole-file vault: shown as such, without its content.
     */
    public static function vaultFile(string $path, int $bytes, ?string $commit): self
    {
        return new self($path, self::OUTCOME_VAULT_FILE, self::WHOLE_FILE_VAULT, null, $bytes, $commit, 0);
    }

    /**
     * A refusal with its reason.
     *
     * @throws \InvalidArgumentException for an outcome that is no refusal (NOT_A_REFUSAL)
     */
    public static function refused(string $path, string $outcome, string $reason, ?string $commit = null, int $bytes = 0): self
    {
        if (!isset(self::REFUSALS[$outcome])) {
            throw new \InvalidArgumentException(sprintf(self::NOT_A_REFUSAL, $outcome));
        }

        return new self($path, $outcome, $reason, null, $bytes, $commit, 0);
    }

    /**
     * Whether the page and the API answer the request with the file, with
     * HTTP status 200: as text (shown), or as a whole-file vault
     * (vault_file), whose $content is null. False for every refusal. Ask
     * hasContent() before using $content.
     */
    public function isAnswered(): bool
    {
        return !isset(self::REFUSALS[$this->outcome]);
    }

    /**
     * Whether $content holds the file's text (shown; '' for an empty file):
     * false for a whole-file vault and for every refusal.
     *
     * @phpstan-assert-if-true string $this->content
     */
    public function hasContent(): bool
    {
        return $this->content !== null;
    }
}
