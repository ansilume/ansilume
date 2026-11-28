# Project File Reader, a Job's Commit, Manual Project Directories — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Operators read the files of a git project's server checkout in the web UI and the API (issue #29), a job records the commit it ran, and a manual project's directory can no longer reach another project's checkout.

**Architecture:** One resolver (`ProjectCheckout`) answers "where are this project's files" for every reader and enforces the manual-directory rule. A service (`ProjectFileReader`) turns a project and a requested path into a `ProjectFile` result (content or a refusal with its HTTP status), never decrypting and never running anything; a web controller and an API controller render that result and audit it. Runners report `HEAD` with a job's completion; the server stores it in `job.scm_revision`.

**Tech Stack:** PHP 8.5 (8.3 syntax), Yii2, MariaDB migrations, PHPUnit 10.5, Playwright, CodeMirror 5.65.18 (vendored, runmode addon), OpenAPI 3.1.

**Spec:** `docs/superpowers/specs/2026-11-27-project-file-reader-design.md`

## Global Constraints

- Every rule of `CLAUDE.md` applies; these are the ones every task meets:
- `declare(strict_types=1)`, PSR-12, no alignment spacing, PHP 8.3 syntax, PHPMD limits (cyclomatic 9, NPath 199, 99 lines/method, 599 lines/class, 15 public methods).
- User-facing and logged messages are class constants (sprintf patterns), quoted by tests and docs.
- A request that reads a checkout opens files with the SPL classes (`SplFileObject`, `FilesystemIterator`) or a scoped `set_error_handler()`, never follows a checkout symlink into a directory, calls `clearstatcache(true)` before resolving, and catches `\ValueError` as well as `\RuntimeException`.
- Output is `Html::encode()` (ENT_SUBSTITUTE) or JSON; repository content is never served as HTML, never inline, never through `innerHTML`.
- Every parameter that carries file content or a repository URL is `#[\SensitiveParameter]`; extend `tests/unit/SensitiveParametersTest.php` (`MARKED`, `MUST_BE_MARKED`).
- Every endpoint goes into `web/openapi.yaml` in the same commit, with named `components.schemas` entries and examples.
- 100% coverage of new code; a regression test for every bug, named `regression: …` / `testRegression…`, failing before the fix.
- Every UI change has Playwright specs per role (admin, operator, viewer) and RBAC; seed fixtures idempotently in `commands/E2eController.php` with the `e2e-` prefix.
- Permission names: `project.read-files` ("Read project files": operator, admin) and `project.local-path` ("Set the server directory of manual projects": admin).
- Size cap 524288 bytes; binary = a NUL byte in the first 8192 bytes; paths at most 512 bytes.
- Migrations: `m000096_000000_add_project_file_permissions`, `m000097_000000_add_job_scm_revision` (forward-only, idempotent seeds, FK-free).
- No commits by implementers; the lead commits at PUSH IT.

## Review Focus

- A sync rewrites the checkout while a file is read: the commit read before and after the file differs → answer "syncing" (409), never a mix of two commits. Test in Task 3.
- A requested path carrying an encoded segment (`%2e%2e/x`, `roles%2F..%2Fsite.yml`) is taken literally after Yii's single decoding, so it is "not found", never a traversal. Test in Task 3 (service) and Task 5 (API).
- A file with CRLF line ends and a UTF-8 BOM keeps its line numbers, and an inline `!vault` block in it is still masked. Test in Task 3.
- A 500 KiB single-line file (minified JSON) must not freeze the browser: highlighting is skipped above 200000 bytes or 5000 lines, the text still shows. Test in Task 4 (view) and Task 7 (E2E).
- A job template whose playbook is `../x.yml` or `.hidden.yml` links to the reader, which shows the refusal, not an error page. Test in Task 4.

---

### Task 1: Prove the manual-project directory gap

**Files:**
- Create: `tests/integration/controllers/ManualProjectDirectoryTest.php`

**Interfaces:**
- Produces: the failing regression tests that Task 2 turns green.

- [ ] **Step 1: Write the failing tests**

Fixture: a git project `P` in team A with a checkout directory at `ProjectService::localPath(P)` holding `group_vars/all.yml` with `secret: E2E-OTHER-TEAM-MARKER`, `hosts.yml` with one host (`web1.example.com`) and the whole-file vault `team-a-vault.yml` (a copy of `tests/fixtures/vault/file-1.1.yml`), and an operator `O` who is no member of team A.

```php
public function testRegressionAnOperatorCannotPointAManualProjectAtAnotherProjectsCheckout(): void
// O posts project/create with scm_type=manual, local_path=<checkout of P>
// assert: no project row created; the form error is ProjectCheckout::OTHER_CHECKOUT or LocalPathPolicy::REFUSED
//         (the form error is asserted by Task 2, which defines the constants: Task 1 asserts the observable gap only)

public function testRegressionAnExistingManualProjectInsideAnotherCheckoutReadsNothing(): void
// a manual project M (no team) stored directly with local_path=<checkout of P>
// assert: GET project/view?id=M shows no tree entry from P (group_vars, all.yml, hosts.yml, team-a-vault.yml);
//         Parse Inventory of a file inventory of M with source_path hosts.yml does not contain E2E-OTHER-TEAM-MARKER
//         Keep source_path hosts.yml, never group_vars/all.yml: ansible-inventory gives the host of hosts.yml the
//         variables of the group_vars/all.yml next to it, while a parse of group_vars/all.yml itself skips the
//         top-level scalar ("Skipping 'secret' as this is not a valid group definition") and would pass on the
//         unfixed code too.

public function testRegressionAVaultRescanOfAManualProjectInsideAnotherCheckoutScansNothing(): void
// O rescans M (POST project-vault/scan?id=M)
// assert: M's stored scan read no file of P (files_scanned 0, or no scan) and keeps no vault entry of P

public function testRegressionRunLintOfAManualProjectInsideAnotherCheckoutLintsNothing(): void
// O runs Run Lint on M (POST project/lint?id=M); the queued LintProjectJob runs, with the real ansible-lint
// assert: no ansible-lint result is stored on M (lint_exit_code null), and nothing is written into P's checkout (.ansible)
```

- [ ] **Step 2: Run them and record that they fail on the current code**

Run: `docker compose exec -T app php -d memory_limit=1G vendor/bin/phpunit --no-coverage tests/integration/controllers/ManualProjectDirectoryTest.php`
Expected: FAIL — the project is created, the tree lists `group_vars`, the parse result contains the marker, the rescan scans P's files, ansible-lint runs in P's checkout. Save the output under the scratchpad as the evidence of the gap.

### Task 2: One checkout resolver, the manual-directory rule, the permissions

**Files:**
- Create: `components/ProjectCheckout.php`, `services/LocalPathPolicy.php`, `migrations/m000096_000000_add_project_file_permissions.php`
- Modify: `config/services.php` (component `projectCheckout`), `models/Project.php` (rule on `local_path`), `controllers/ProjectController.php` (create/update call the policy; `resolveEffectivePath`/`resolveLocalPath` replaced), `controllers/api/v1/ProjectsController.php` (a `scm_type` change to manual calls the policy), `views/project/form.php` (directory field disabled without the permission), `services/VaultScanService.php`, `services/LintService.php`, `services/InventoryService.php` (their path resolvers replaced), `helpers/PermissionCatalog.php`
- Test: `tests/unit/components/ProjectCheckoutTest.php`, `tests/integration/services/LocalPathPolicyTest.php`, `tests/integration/migrations/AddProjectFilePermissionsMigrationTest.php`, Task 1's test

**Interfaces:**
- Produces:
  - `ProjectCheckout::root(Project $project): ?string` — the absolute directory of the project's files, or null: git → `ProjectService::localPath()` when it is a directory; manual → `local_path` resolved as today (Yii alias, then relative to the app's base path) when it is a directory and not inside another project's checkout.
  - `ProjectCheckout::isInsideAnotherCheckout(?int $projectId, string $directory): bool` — true when the real path of `$directory` is `<workspace>/<n>` or below it for any `<n>` other than `$projectId` (workspace = `ProjectService`'s `@runtime/projects`).
  - `ProjectCheckout::commit(string $root): ?string` — `GitHeadReader::sha()` (hardened in Task 3).
  - `ProjectCheckout::OTHER_CHECKOUT = 'The directory lies inside the checkout of another project.'`
  - `LocalPathPolicy::refusal(Project $project, bool $maySetDirectory): ?string` — `LocalPathPolicy::REFUSED = 'Only administrators set the server directory of a manual project.'` when the save makes the project manual or changes the directory of a manual project and `$maySetDirectory` is false; otherwise null.
  - Permissions `project.read-files` (granted to operator and admin) and `project.local-path` (granted to admin), with `PermissionCatalog` entries in the `project` group.

- [ ] **Step 1: Write failing tests** — `ProjectCheckoutTest`: git root; manual root via alias and via relative path; a manual root inside `runtime/projects/<other id>` → null, inside its own id → the path; a symlink in `local_path` that resolves into another checkout → null; `isInsideAnotherCheckout(null, …)` for a new project. `LocalPathPolicyTest`: operator making a git project manual → REFUSED; operator changing a manual project's directory → REFUSED; operator saving a manual project's name only → null; admin → null; API `PUT scm_type=manual` by operator → 403 with REFUSED. Migration test: up grants as named, idempotent, down removes.
- [ ] **Step 2: Run them** — Expected: FAIL (classes missing).
- [ ] **Step 3: Implement** the component, the policy, the model rule (error `ProjectCheckout::OTHER_CHECKOUT`), the controller and API calls (403 with the message; the web form shows it as the field's error), the disabled form field with a hint for users without `project.local-path`, the migration (pattern of `m000049`), and replace the four resolvers with `ProjectCheckout::root()`.
- [ ] **Step 4: Run** the new tests, Task 1's tests, and the existing tests of the four touched services and `ProjectControllerActionTest` — Expected: PASS (adapt existing tests that let an operator set `local_path`: they now need `project.local-path`).

### Task 3: The reader service

**Files:**
- Create: `services/ProjectFileReader.php`, `components/ProjectFile.php`, `components/ProjectFileLanguage.php`
- Modify: `components/vault/GitHeadReader.php` (SPL reads, no `is_readable()`/`file_get_contents()`), `components/vault/VaultFindings.php` (public `passwordSourcePaths()`), `models/AuditLog.php` + `services/AuditService.php` (`ACTION_PROJECT_FILE_READ = 'project.file-read'`)
- Test: `tests/unit/services/ProjectFileReaderTest.php`, `tests/unit/components/ProjectFileLanguageTest.php`, `tests/unit/components/vault/GitHeadReaderTest.php` (extend), `tests/unit/ProjectFileReaderNeverDecryptsTest.php`

**Interfaces:**
- Consumes: `ProjectCheckout::root()`, `ProjectCheckout::commit()`, `RepoPath::normalize()`, `RepoPath::realRelative()`, `AnsibleCfgVaultReader::read()`, `InlineVaultExtractor::extract()`, `VaultFileInspector::inspect()`, `VaultValueMasker::MARKER`, `GitSyncDiagnostics::redactUrl()`.
- Produces:
  - `ProjectFileReader::read(Project $project, string $path): ProjectFile`
  - `ProjectFileReader::readAndAudit(Project $project, string $path, int $userId, string $via): ProjectFile` — `$via` is `ProjectFileReader::VIA_WEB` (`'web'`) or `VIA_API` (`'api'`); writes one `project.file-read` entry, object `project`/id, context `{path, commit, bytes, outcome, via}`, never content.
  - `VaultFindings::passwordSourcePaths(string $root, AnsibleCfgVaultSettings $cfg): list<string>` — relative paths of the cfg's password files and scripts that resolve inside the checkout, plus the `PASSWORD_FILE_NAMES` present in the root.
  - `ProjectFile` (readonly): `string $path`, `string $outcome`, `int $httpStatus`, `?string $reason` (a message constant), `?string $content`, `int $bytes`, `?string $commit`, `bool $wholeFileVault`, `int $maskedValues`, `string $language`; `isAnswered(): bool` (200; content is null for `vault_file`) and `hasContent(): bool`.
  - Outcomes (`ProjectFile::*` constants), status and reason:

    | Outcome | Status | When |
    |---|---|---|
    | `shown` | 200 | text shown (masked) |
    | `vault_file` | 200 | whole-file vault: no content |
    | `invalid_path` | 400 | not a string, empty, > 512 bytes, NUL/control char, `..` |
    | `hidden_path` | 403 | a segment (requested or resolved) starts with `.` |
    | `outside` | 403 | resolves outside the checkout or through a symlinked directory |
    | `password_source` | 403 | a vault password source |
    | `not_found` | 404 | no such entry |
    | `not_a_file` | 422 | directory, FIFO, socket, device |
    | `unreadable` | 404 | exists but cannot be opened (named as such) |
    | `too_large` | 413 | > 524288 bytes (size named) |
    | `binary` | 415 | NUL in the first 8192 bytes |
    | `not_synced` | 409 | git project without checkout, or manual project |
    | `syncing` | 409 | status syncing, or commit before ≠ commit after the read, or a path swapped during the open |
    | `cfg_unreadable` | 409 | the root `ansible.cfg` exists but cannot be read: no file is shown (fail closed) |
  - `ProjectFileLanguage::of(string $path): string` — `yaml` (.yml .yaml), `jinja2` (.j2 .jinja .jinja2), `python` (.py), `shell` (.sh .bash), `properties` (.ini .cfg .conf, and `ansible.cfg`), `toml` (.toml), `markdown` (.md), `application/json` (.json), else `''`.

- [ ] **Step 1: Write failing tests** for every outcome of the table, each with the exact reason constant and status, plus: a symlinked file inside → shown with the target's content; link to `/etc/passwd`, to `../other`, dangling, loop → `outside`/`not_found`; a symlinked directory on the path → `outside`; `.git/config` → `hidden_path`; `vault_pass.txt` and the cfg's `vault_password_file` (also when reached through a symlink) → `password_source`; inline `!vault` replaced by `[vault-encrypted]` and counted; whole-file vault → `vault_file`; `https://user:tok@host/x` in content → redacted; Latin-1 → scrubbed; CRLF + BOM keep line count; commit changes during the read → `syncing`; `%2e%2e/x` literal → `not_found`; unreadable file under `RunsUnprivileged` → `unreadable`; FIFO → `not_a_file` without blocking; file removed between check and open → `not_found`. `readAndAudit` writes exactly one entry without the content. Guard test: no file of `services/ProjectFileReader.php`, `components/ProjectFile*.php`, `controllers/ProjectFileController.php`, `controllers/api/v1/ProjectFilesController.php` references `SecretCipher`, `Credential`, `VaultEnvelope::opens`, `ProcessStarter`, `proc_open`, `exec`, `ansible`.
- [ ] **Step 2: Run them** — Expected: FAIL.
- [ ] **Step 3: Implement** the service in the order of the spec's checks (validate text → normalize → `clearstatcache(true)` → resolve → dot and symlinked-directory checks → password sources → open once with `SplFileObject` → size, binary, read, scrub → mask → redact → commit check), keeping each method under the PHPMD limits.
- [ ] **Step 4: Run** the tests and `vendor/bin/phpstan analyse` on the new files — Expected: PASS, no errors.

### Task 4: The reader page

**Files:**
- Create: `controllers/ProjectFileController.php`, `views/project-file/view.php`, `web/js/project-file-view.js`, `web/css/project-file.css`, vendored `web/js/vendor/codemirror/addon/runmode/runmode.js` and modes `jinja2`, `python`, `shell`, `properties`, `toml`, `markdown`, `xml` (markdown's dependency) from `codemirror@5.65.18` (verify the version string of each file)
- Modify: `views/project/view.php` (playbook rows and file entries of the tree link to the reader when the user may read files; the docblock "root-level" corrected), `helpers/ProjectTreeHelper.php` (entries with name, relative path and type, so file entries can be linked), `views/job-template/view.php` (the playbook links to the reader), `config/web.php` (nothing if the default route `project-file/view` works; otherwise its rule)
- Test: `tests/integration/controllers/ProjectFileControllerTest.php`, `tests/unit/helpers/ProjectTreeHelperTest.php` (extend), `tests/unit/views/*` guards that apply (`DarkThemeColoursTest`, `FetchAsksForJsonTest` stays out: no fetch)

**Interfaces:**
- Consumes: `ProjectFileReader::readAndAudit(..., ProjectFileReader::VIA_WEB)`, `ProjectFile`, `ProjectCheckout`.
- Produces: route `project-file/view?id=<project id>&path=<relative path>`; access rule `project.read-files`, then 404 for an unknown project, then 403 without `canView()` (as `ProjectVaultController`).

- [ ] **Step 1: Write failing tests** — admin and operator 200 with the escaped content and line numbers; viewer 403; another team's operator 403; unknown project 404 before 403; each refusal renders its reason with its status; the header names branch, short commit (full in `title`), last synced, status and the fixed sentence "Jobs fetch the head of <branch> when they start; this is the server's copy from the last sync."; Sync button only with `project.update`; `<script>alert(1)</script>` in a file renders as text; the page carries `data-language` and skips highlighting (`data-highlight="0"`) above 200000 bytes or 5000 lines; project page links playbooks and file entries only for users with the permission; job template page links its playbook; a playbook `../x.yml` → the reader answers `invalid_path` with its page.
- [ ] **Step 2: Run them** — Expected: FAIL.
- [ ] **Step 3: Implement** the controller (thin: find, check, `readAndAudit`, render with the status code), the view (header card, content `<pre>` with a line-number column, every line `Html::encode`d), `project-file-view.js` (calls `CodeMirror.runMode(text, mode, element)` on the `<code>` element's `textContent` when `data-highlight="1"`), the CSS for the `cm-*` token classes on the dark layout, the links.
- [ ] **Step 4: Run** the tests, `bin/tests-lint.sh`'s offline and XSS checks on the touched views — Expected: PASS.

### Task 5: The API

**Files:**
- Create: `controllers/api/v1/ProjectFilesController.php`
- Modify: `config/web.php` (controllerMap `api/v1/project-files`; rules `api/v1/projects/<id:\d+>/files` → `api/v1/project-files/index` GET, `api/v1/projects/<id:\d+>/files/content` → `api/v1/project-files/content` GET), `web/openapi.yaml` (two paths; schemas `ProjectFiles`, `ProjectFileContent`, `ProjectFileRefusal`; examples without secrets)
- Test: `tests/integration/controllers/api/v1/ProjectFilesControllerTest.php`, the OpenAPI contract tests that enumerate paths

**Interfaces:**
- Consumes: `ProjectCheckout`, `ProjectFilesystemScanner` (`detectPlaybooks`, `buildTree`, `unreadable`), `ProjectFileReader::readAndAudit(..., VIA_API)`.
- Produces:
  - `GET /api/v1/projects/{id}/files` (permission `project.view` + `canView`, as the project page): `{data: {branch, commit, last_synced_at, status, playbooks: string[], tree: [...], unreadable: string[]}}`; manual projects answer the listing as the project page does today.
  - `GET /api/v1/projects/{id}/files/content?path=` (permission `project.read-files` + `canView`): 200 `{data: {path, commit, bytes, language, whole_file_vault, masked_values, content}}`; a refusal with the table's status and `{error: {message: <reason>, outcome: <outcome>}}`.

- [ ] **Step 1: Write failing tests** — 401 without token; 403 by permission (viewer) and by team; 404 unknown project; each outcome's status and message; 200 shape; `path[]=x` → 400; `%2e%2e` literal → 404; one audit entry per content call, none per listing; route resolution of both URLs.
- [ ] **Step 2: Run them** — Expected: FAIL.
- [ ] **Step 3: Implement** the controller (`apiAccessRules`, `ApiTeamScopingTrait`) and the spec.
- [ ] **Step 4: Run** the tests and the lint suite's OpenAPI check — Expected: PASS.

### Task 6: A job's commit

**Files:**
- Create: `migrations/m000097_000000_add_job_scm_revision.php`, `services/JobRevision.php`
- Modify: `commands/RunnerController.php` (after a git sync read `GitHeadReader::sha($payload['project_path'])`; send `scm_revision` with both `complete` posts that follow the sync), `controllers/api/runner/JobsController.php` (`actionComplete` calls `JobRevision::record()` before completing), `models/Job.php` (attribute doc), `controllers/api/v1/JobsController.php` (`serializeJob` adds `scm_revision`), `views/job/view.php` (row "Commit", the server copy's commit with "same" or "differs", link "View playbook" for users with `project.read-files` on git projects), `web/openapi.yaml` (Job schema field)
- Test: `tests/integration/migrations/AddJobScmRevisionMigrationTest.php`, `tests/integration/services/JobRevisionTest.php`, `tests/integration/controllers/api/runner/*` (extend complete), `tests/unit/commands/RunnerController*` (extend), `tests/integration/controllers/JobControllerTest*` and `tests/integration/controllers/api/v1/JobsController*` (extend)

**Interfaces:**
- Produces:
  - Column `job.scm_revision` `VARCHAR(64) NULL`.
  - `JobRevision::record(Job $job, mixed $reported): void` — stores a string matching `/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/` when the job has none yet (conditional update); anything else (absent, null, other shape, a list, a number) stores nothing and never fails the completion.
  - Runner body field `scm_revision` (optional) on `POST /api/runner/v1/jobs/{id}/complete`.

- [ ] **Step 1: Write failing tests** — a complete with a 40-hex value stores it; with 64-hex stores it; uppercase, 39 chars, `1e30`, `[]`, absent → null and the job still completes (`regression:` an old runner without the field); a second report does not overwrite; the runner sends the value it read after a git sync, and none for a manual project or a failed sync; the job page and the API show it; "same"/"differs" against the server copy; viewer sees the commit but no reader link.
- [ ] **Step 2: Run them** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests, `SubmittedNumbersApiTest` (runner reports) and `IdleDatabaseConnectionTest` — Expected: PASS.

### Task 7: End-to-end

**Files:**
- Create: `commands/E2eProjectFilesSeeder.php`, `tests/e2e/tests/projects/file-reader.spec.ts`
- Modify: `commands/E2eController.php` (seed and teardown call the seeder), `tests/e2e/tests/projects/rbac.spec.ts`, `tests/e2e/tests/team-scoping/resource-isolation.spec.ts`, `tests/e2e/tests/jobs/*` (the commit row), specs where an operator creates or edits a manual project's directory (now admin-only), `tests/e2e/tests/roles/*` (permission lists)

**Interfaces:**
- Produces: git project `e2e-files-project` (no team) and `e2e-files-team-project` (team alpha of `E2eTeamScopingSeeder`), each with a checkout at `ProjectService::localPath()`: `site.yml`, `roles/web/tasks/main.yml`, `templates/app.conf.j2`, `group_vars/all.yml` (an inline `!vault` value and the plaintext `E2E-FILES-PLAIN-MARKER`), `secrets.yml` (whole-file vault), `ansible.cfg` naming `vault_password_file = vault_pass.txt`, `vault_pass.txt`, `.hidden.yml`, `logo.png` (binary), `big.txt` (> 524288 bytes), `minified.json` (one line of 300000 bytes), `link-out` → `/etc/passwd`, `link-in` → `site.yml`, `.git/HEAD` + `refs/heads/main` naming a fixed SHA; a job of `e2e-files-project` with `scm_revision` set to that SHA.

- [ ] **Step 1: Write the specs** — admin: open `site.yml` from the playbook list and `roles/web/tasks/main.yml` from the tree, highlighting present (`.cm-` spans), header with branch and short commit; `group_vars/all.yml` shows `[vault-encrypted]` and never the vault ciphertext; `secrets.yml` shows the badge; `vault_pass.txt`, `.hidden.yml`, `link-out`, `logo.png`, `big.txt` each show their refusal; `minified.json` shows text without highlighting; job page shows the commit, "same", and "View playbook". Operator: can read; cannot set a manual project's directory (field disabled, POST refused). Viewer: no links, direct URL 403. Team scoping: team-beta operator 403 on `e2e-files-team-project`.
- [ ] **Step 2: Run** the specs with `php yii e2e/seed`, then `docker compose --profile e2e run --build --rm playwright npx playwright test <specs>`, then `php yii e2e/teardown` — Expected: all pass.

### Task 8: Docs

**Files:**
- Modify: `docs/updating.md` (new section `## After updating from 2.15.3 or older: project files, a job's commit, manual project directories` before the 2.15.1 section; a Rollback paragraph: `migrate/down 2` reverts `m000097` and `m000096`), `README.md` (feature line), `docs/runners.md` (the runner reports the commit; runners of older releases report none), `CLAUDE.md` (Current State; Domain Language: Project File, a job's Commit; Data Model `job.scm_revision`; security rules: `project.read-files`, `project.local-path`, the manual directory rule, the reader's refusals and that it never decrypts)
- Test: `tests/unit/docs/ProjectFilesUpdateDocsContractTest.php`

- [ ] **Step 1: Write the contract test** — the section exists under its heading and anchor, names both permissions and their roles, every refusal reason by its constant, the known limit (plaintext secrets are shown as committed), the version sentence, `LocalPathPolicy::REFUSED` and `ProjectCheckout::OTHER_CHECKOUT`, what operators lose (setting manual directories), the Rollback paragraph.
- [ ] **Step 2: Write the docs** until it passes; run `tests/unit/docs`, `YiiExecUserTest`, `NamedConsoleRoutesExistTest` — Expected: PASS.
