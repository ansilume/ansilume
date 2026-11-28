import { Locator, Page, Response, expect } from '@playwright/test';
import { templateId } from './helpers';
import { newestJobOf } from './jobs';

/**
 * Helpers for the project file reader (views/project-file/view.php), a job's
 * commit (views/job/view.php) and the directories of manual projects.
 * Fixtures: commands/E2eProjectFilesSeeder.php.
 */

/** A synced git project without a team, whose checkout holds every file the specs open. */
export const FILES_PROJECT = 'e2e-files-project';

/** A git project of e2e-team-alpha, whose checkout holds site.yml. */
export const FILES_TEAM_PROJECT = 'e2e-files-team-project';

/** A manual project stored with the checkout of FILES_PROJECT as its directory. */
export const FILES_REFUSED_PROJECT = 'e2e-files-refused-project';

/** The job template of FILES_PROJECT, whose one job ran FILES_COMMIT. */
export const FILES_TEMPLATE = 'e2e-files-template';

/** The commit both checkouts are at, and the one the job ran; the page shows its first 7 characters. */
export const FILES_COMMIT = '0e2ef11e5c0ffee0d15ea5e0f00dfacade000001';
export const FILES_SHORT_COMMIT = FILES_COMMIT.slice(0, 7);
export const FILES_BRANCH = 'main';

/** The first line of site.yml's play, which only its text holds. */
export const SITE_PLAY = '- name: E2E files site';

/** A plaintext value of group_vars/all.yml, which the reader shows as it is. */
export const PLAIN_MARKER = 'E2E-FILES-PLAIN-MARKER';

/** The content of vault_pass.txt and .hidden.yml, which the reader never shows. */
export const PASSWORD_MARKER = 'E2E-FILES-VAULT-PASSWORD-MARKER';
export const HIDDEN_MARKER = 'E2E-FILES-HIDDEN-MARKER';

/** A file whose name and content hold markup: both must stay text. */
export const MARKUP_NAME = '<img src=x onerror=window.__xss=1>.yml';

/** controllers/ProjectFileController.php VERSION_NOTE for `branch`. */
export function versionNote(branch: string): string {
  return `Jobs fetch the head of ${branch} when they start; this is the server's copy from the last sync.`;
}

/** controllers/ProjectFileController.php NO_ACCESS. */
export const NO_ACCESS = 'You do not have access to this project.';

/** controllers/ProjectFileController.php MASKED_VALUES with `count` values and VaultValueMasker::MARKER. */
export function maskedValues(count: number): string {
  return `Inline vault values shown as [vault-encrypted]: ${count}.`;
}

/** controllers/ProjectFileController.php HIGHLIGHT_SKIPPED with ProjectFileDisplay::HIGHLIGHT_MAX_BYTES and _LINES. */
export const HIGHLIGHT_SKIPPED = 'Shown without highlighting: the reader highlights files of up to 200000 bytes and 5000 lines.';

/** app\components\VaultValueMasker::MARKER. */
export const VAULT_MARKER = '[vault-encrypted]';

/** The reasons of app\components\ProjectFile, with the HTTP status and outcome they come with. */
export const WHOLE_FILE_VAULT = 'The whole file is encrypted with Ansible Vault; its content is not shown.';

export interface Refusal {
  outcome: string;
  status: number;
  reason: string;
}

export const PASSWORD_SOURCE: Refusal = {
  outcome: 'password_source',
  status: 403,
  reason: 'The file is a vault password source of the project and is not shown.',
};

export const HIDDEN_NAME: Refusal = {
  outcome: 'hidden_path',
  status: 403,
  reason: 'Files and directories whose name starts with "." are not shown.',
};

export const LEAVES_CHECKOUT: Refusal = {
  outcome: 'outside',
  status: 403,
  reason: 'The path leads outside the checkout or through a symlinked directory.',
};

export const BINARY_FILE: Refusal = {
  outcome: 'binary',
  status: 415,
  reason: 'The file is binary: it has a NUL byte in its first 8192 bytes.',
};

/** big.txt: E2eProjectFilesSeeder::BIG_BYTES, above ProjectFile::MAX_BYTES. */
export const FILE_TOO_LARGE: Refusal = {
  outcome: 'too_large',
  status: 413,
  reason: 'The file has 600000 bytes; the reader shows files of up to 524288 bytes.',
};

/** app\components\JobCommit::SERVER_SAME and VIEW_PLAYBOOK. */
export const SERVER_SAME = "The server's copy of the project is at the same commit.";
export const VIEW_PLAYBOOK = 'View playbook';

/** app\components\ProjectCheckout::OTHER_CHECKOUT and HOLDS_CHECKOUTS. */
export const OTHER_CHECKOUT = 'The directory lies inside the checkout of another project.';
export const HOLDS_CHECKOUTS = 'The directory holds the checkouts of all projects.';

/** app\services\LocalPathPolicy::REFUSED: the field's hint for those without project.local-path, and the error of a save. */
export const LOCAL_PATH_REFUSED = 'Only administrators set the server directory of a manual project.';

/** The checkouts of git projects in the app container (ProjectService::workspace()). */
export const WORKSPACE = '/var/www/runtime/projects';

/** The address of the reader page for `path` of the project #`id`. */
export function readerUrl(id: string, path: string): string {
  return `/project-file/view?id=${id}&path=${encodeURIComponent(path)}`;
}

/** Opens the reader page for `path` of the project #`id`; its answer. */
export async function openReader(page: Page, id: string, path: string): Promise<Response> {
  const answer = await page.goto(readerUrl(id, path));
  expect(answer, `the reader page for ${path}`).not.toBeNull();
  return answer as Response;
}

/** The text box of the reader page: one line per line of the file, encoded. */
export function readerCode(page: Page): Locator {
  return page.getByTestId('project-file-code');
}

/**
 * Asserts the open reader page shows the text `expected` holds: its path,
 * the content box with `language`, and the text itself.
 */
export async function expectShown(page: Page, path: string, language: string, expected: string): Promise<void> {
  await expect(page.getByTestId('project-file-path')).toHaveText(path);
  await expect(page.getByTestId('project-file-refusal')).toHaveCount(0);
  await expect(page.getByTestId('project-file-content')).toHaveAttribute('data-language', language);
  await expect(readerCode(page)).toContainText(expected);
}

/**
 * Asserts the open reader page, answered with `answer`, refuses its file as
 * `refusal` says, and shows none of its text: no content box, and `secret`
 * nowhere on the page.
 */
export async function expectRefused(page: Page, answer: Response, refusal: Refusal, secret?: string): Promise<void> {
  expect(answer.status(), refusal.outcome).toBe(refusal.status);
  const alert = page.getByTestId('project-file-refusal');
  await expect(alert).toHaveText(refusal.reason);
  await expect(alert).toHaveAttribute('data-outcome', refusal.outcome);
  await expect(page.getByTestId('project-file-content')).toHaveCount(0);
  if (secret !== undefined) {
    expect(await page.content(), `${refusal.outcome}: the file's text is not on the page`).not.toContain(secret);
  }
}

/** The links of the open project page into the reader, in the playbook list and the tree. */
export function readerLinks(page: Page, testId: 'project-playbooks' | 'project-tree'): Locator {
  return page.getByTestId(testId).locator('a[href^="/project-file/view"]');
}

/** Opens the page of the one job of FILES_TEMPLATE, which ran FILES_COMMIT; its ID. */
export async function openFilesJob(page: Page): Promise<string> {
  const job = await newestJobOf(page, await templateId(page, FILES_TEMPLATE));
  expect(job, `the job of ${FILES_TEMPLATE}`).not.toBe('');
  await page.goto(`/job/view?id=${job}`);
  return job;
}

/** Asserts the open job page names FILES_COMMIT, shortened, and that the server's copy is at it. */
export async function expectFilesCommit(page: Page): Promise<void> {
  await expect(page.locator('#job-commit')).toHaveText(FILES_SHORT_COMMIT);
  await expect(page.locator('#job-commit')).toHaveAttribute('title', FILES_COMMIT);
  await expect(page.locator('#job-commit-server')).toHaveText(SERVER_SAME);
  await expect(page.locator('#detail-playbook code')).toHaveText('site.yml');
}
