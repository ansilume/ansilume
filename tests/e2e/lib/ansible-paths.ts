/**
 * The messages of components/AnsiblePathRules.php, word for word: why a
 * playbook, an inventory source path or a limit that leads out of the project
 * is refused. The job template and inventory forms show them under the field
 * (app\components\AnsiblePathValidator); the launch form shows the limit's in
 * its danger flash, as launchFailed() of lib/job-templates.ts builds it
 * (services/JobLaunchInput.php hands the job record's error on).
 *
 * Regression (2.16.0 and older): the forms saved a playbook "../other/site.yml",
 * which the claim joined onto the job's directory, so it ran another project's
 * playbook with this job's inventory and credentials; a file or dynamic
 * inventory with the source path "/etc/hosts" or "$HOME/x", which Ansible read
 * from the runner's own filesystem; and a template or a launch took the limit
 * "@/etc/passwd", whose file Ansible read on the runner and printed into the
 * job log, line by line.
 */

/** AnsiblePathRules::CONTROL_CHARACTER */
export const CONTROL_CHARACTER = 'The path must not contain a control character.';

/** AnsiblePathRules::PARENT_SEGMENT: a playbook or a source path with a ".." segment. */
export const PARENT_SEGMENT = 'The path must stay inside the project: a ".." segment is not allowed.';

/** AnsiblePathRules::ABSOLUTE: a source path that starts with "/". */
export const ABSOLUTE = 'The path must be relative to the project: Ansible reads a path that starts with "/" on the runner, outside the project.';

/** AnsiblePathRules::VARIABLE: a source path with a "$". */
export const VARIABLE = 'The path must not contain "$": Ansible reads $NAME in an inventory path as an environment variable of the runner.';

/** AnsiblePathRules::HOME: a source path that starts with "~". */
export const HOME = 'The path must not start with "~": Ansible reads it as the home directory of a user on the runner.';

/** AnsiblePathRules::HOST_LIST: a source path with a ",". */
export const HOST_LIST = 'The path must not contain ",": Ansible reads it as a list of hosts, not as a file.';

/** AnsiblePathRules::LIMIT_FILE: a limit with an "@", of a job template or a launch. */
export const LIMIT_FILE = 'The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.';
