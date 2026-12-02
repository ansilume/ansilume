<?php

declare(strict_types=1);

namespace app\components;

/**
 * The rules for the values a user chooses that Ansible reads as paths or as
 * files, so that none of them leads out of the project:
 * - the playbook of a job template ({@see playbookRefusal()}), which the
 *   claim joins onto the job's directory (a leading "/" from the project
 *   root);
 * - the source path of a file or dynamic inventory
 *   ({@see sourcePathRefusal()}), which Ansible reads with -i: it reads an
 *   absolute path from the runner's own filesystem, expands ~ and $NAME
 *   (unfrackpath(): expanduser(expandvars(path))) and reads a value with a
 *   "," as a list of hosts;
 * - the limit of a job template or a launch ({@see limitRefusal()}), whose
 *   patterns Ansible reads as a file of host patterns when they start with
 *   "@" and prints every line of it that matches no host into the job log.
 *
 * Segments are separated by "/" only, as on the Linux hosts that run
 * Ansible: a backslash is a plain character.
 *
 * The model rule is AnsiblePathValidator; the claim, lint and Parse
 * Inventory ask these methods themselves.
 *
 * Regression: a playbook "../2/site.yml" ran the playbook of project 2's
 * checkout with the job's inventory and credentials; a source path
 * "/var/www/.env", "~/x" or "$HOME/x" and a limit "@/var/www/.env" read a
 * file of the runner, whose lines Ansible printed into the job log.
 * Regression (review of 2.16.1): a source path with a leading "~" or a ","
 * was taken and joined onto the job's directory, so a job that 2.16.0 ran
 * against the hosts of a file in a home directory, or of a list of hosts,
 * succeeded without reaching them, or ran on every host but the first.
 */
final class AnsiblePathRules
{
    public const CONTROL_CHARACTER = 'The path must not contain a control character.';

    public const PARENT_SEGMENT = 'The path must stay inside the project: a ".." segment is not allowed.';

    public const ABSOLUTE = 'The path must be relative to the project: Ansible reads a path that starts with "/" on the runner, outside the project.';

    public const VARIABLE = 'The path must not contain "$": Ansible reads $NAME in an inventory path as an environment variable of the runner.';

    public const HOME = 'The path must not start with "~": Ansible reads it as the home directory of a user on the runner.';

    public const HOST_LIST = 'The path must not contain ",": Ansible reads it as a list of hosts, not as a file.';

    public const LIMIT_FILE = 'The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.';

    /** A byte that is a control character: C0 and DEL. */
    private const CONTROL_CHARACTER_PATTERN = '/[\x00-\x1F\x7F]/';

    /**
     * Why $playbook is refused, or null: a control character, then a ".."
     * segment. A leading "/" stays allowed: the claim takes it from the
     * project root, as before.
     */
    public static function playbookRefusal(string $playbook): ?string
    {
        if (self::hasControlCharacter($playbook)) {
            return self::CONTROL_CHARACTER;
        }

        return self::hasParentSegment($playbook) ? self::PARENT_SEGMENT : null;
    }

    /**
     * Why the inventory source path $sourcePath is refused, or null: a
     * control character, then a leading "/", then a leading "~", then a ".."
     * segment, then a "$", then a ",". Up to 2.16.0 a leading "~" named a
     * home directory on the runner, and a "," made the value a list of
     * hosts. The claim joins the path onto the job's directory: a "~" path
     * then names no file of the project, and the job succeeded without
     * reaching a host; a "," path stays a list of hosts whose first is a
     * path, and the job ran on every host but the first. So both are
     * refused, and the operator changes them.
     */
    public static function sourcePathRefusal(string $sourcePath): ?string
    {
        if (self::hasControlCharacter($sourcePath)) {
            return self::CONTROL_CHARACTER;
        }
        if (str_starts_with($sourcePath, '/')) {
            return self::ABSOLUTE;
        }
        if (str_starts_with($sourcePath, '~')) {
            return self::HOME;
        }
        if (self::hasParentSegment($sourcePath)) {
            return self::PARENT_SEGMENT;
        }
        if (str_contains($sourcePath, '$')) {
            return self::VARIABLE;
        }

        return str_contains($sourcePath, ',') ? self::HOST_LIST : null;
    }

    /**
     * Why $limit is refused, or null: any "@". Ansible splits the patterns
     * of a limit on "," and ":" with heuristics, so a pattern that starts
     * with "@" cannot be told apart reliably, and no host or group pattern
     * needs one.
     */
    public static function limitRefusal(string $limit): ?string
    {
        return str_contains($limit, '@') ? self::LIMIT_FILE : null;
    }

    /**
     * Whether $path has a segment of exactly "..", with "/" as the only
     * separator.
     */
    public static function hasParentSegment(string $path): bool
    {
        return in_array('..', explode('/', $path), true);
    }

    private static function hasControlCharacter(string $value): bool
    {
        return preg_match(self::CONTROL_CHARACTER_PATTERN, $value) === 1;
    }
}
