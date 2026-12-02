# Paths and limits that lead out of the project: implementation plan

> **For agentic workers:** each task is implemented by one agent, reviewed by another, fixed in place. Steps use checkbox (`- [ ]`) syntax.

**Goal:** A user chooses three values that Ansible reads as paths. None of them may lead out of the project any more: the playbook of a job template, the source path of a file or dynamic inventory, and the limit of a template or a launch. They are refused on save, at launch, at the claim, by lint and by Parse Inventory.

**Release:** 2.16.1, a PATCH security release with notes.

## Root cause (verified 2026-12-02)

- `JobTemplate::rules()` checks `playbook` only for `string, max 512`.
  - `JobClaimService::buildExecutionPayload()` builds `rtrim($projectPath, '/') . '/' . ltrim($raw['playbook'], '/')`. So `../2/site.yml` runs the playbook of project 2's checkout with this job's inventory and credentials, on every runner that has that checkout.
  - `../../../../var/www/.env` makes ansible-playbook print the offending line of a file on the runner into the job log, as its parse error.
  - `LintService::lintTemplate()` passes `$template->playbook` raw to `ansible-lint` in the queue-worker, with cwd = checkout. A `..` playbook lints any file there. A playbook starting with `-` is read as an option of ansible-lint (`-r <dir>` loads rule code, `--write` rewrites files). A leading `/` makes ansible-lint read from the filesystem root, while the `file_exists()` check before it read from the checkout.
- `Inventory::validateSourcePath()` refuses a `..` segment on save only, since 2026-04-12. Gaps:
  - The claim hands `source_path` to the runner as it is stored (`-i <source_path>`, cwd = the job's directory).
  - An absolute source path (`/var/www/.env`) is read from the runner's own filesystem.
  - Ansible's `-i` runs every path through `unfrackpath()`, which does `expanduser(expandvars(path))`: `~/x` and `$HOME/x` lead out too.
  - Parse Inventory on the server strips the leading `/` (`InventoryService::validateInventoryPath()`), so it reads another file than the runner.
- `limit` is free text (`JobTemplate`: string max 255; launch input checked by `Job`'s rules through `JobLaunchInput`) and goes to `--limit`. In Ansible's `InventoryManager.subset()`, a pattern that starts with `@` is read as a file of host patterns, one per line. Every line that matches no host is printed as `[WARNING]: Could not match supplied host pattern, ignoring: <line>`, so the file's lines land in the job log. Example: `--limit @/var/www/.env` on a runner without Docker, whose `.env` holds `RUNNER_TOKEN`.
- Who can do this: whoever may create or change a job template or an inventory (operators, team-scoped), and whoever may launch (the limit).

## Decisions (binding)

1. One class holds the rules and their messages: `app\components\AnsiblePathRules` (final, static).
   - Segments are separated by `/` only, as on the Linux hosts that run Ansible. A backslash is a plain character.
   - Messages (public constants, verbatim):
     - `CONTROL_CHARACTER = 'The path must not contain a control character.'`
     - `PARENT_SEGMENT = 'The path must stay inside the project: a ".." segment is not allowed.'`
     - `ABSOLUTE = 'The path must be relative to the project: Ansible reads a path that starts with "/" on the runner, outside the project.'`
     - `VARIABLE = 'The path must not contain "$": Ansible reads $NAME in an inventory path as an environment variable of the runner.'`
     - `HOME = 'The path must not start with "~": Ansible reads it as the home directory of a user on the runner.'` (fix wave, finding 3)
     - `HOST_LIST = 'The path must not contain ",": Ansible reads it as a list of hosts, not as a file.'` (fix wave, finding 3)
     - `LIMIT_FILE = 'The limit must not contain "@": Ansible reads a pattern that starts with "@" as a file on the runner.'`
   - Methods:
     - `public static function playbookRefusal(string $playbook): ?string`: CONTROL_CHARACTER (`/[\x00-\x1F\x7F]/`), then PARENT_SEGMENT (`in_array('..', explode('/', $p), true)`), else null. A leading `/` stays allowed: the claim takes it from the project root, as before.
     - `public static function sourcePathRefusal(string $sourcePath): ?string`: CONTROL_CHARACTER, then ABSOLUTE (`str_starts_with($p, '/')`), then HOME (`str_starts_with($p, '~')`), then PARENT_SEGMENT, then VARIABLE (`str_contains($p, '$')`), then HOST_LIST (`str_contains($p, ',')`), else null.
       - Fix wave (finding 3 of the final review): a leading `~` was accepted at first, as the claim joins the source path onto the job's directory and Ansible never expands it there. But up to 2.16.0 `~/inventories/prod.yml` named a file of the runner user's home directory, and `web1,web2,` a list of hosts: joined, the first names no file (the job succeeds with "no hosts matched") and the second stays a host list whose first host is a path (the job runs on every host but the first), and `ansible-path/check` listed neither. Refusing both makes the save, the claim, Parse Inventory and the check say so. A `~` further on (`inventories/~prod.yml`) stays allowed; a `,` is refused anywhere. The playbook rule is unchanged.
     - `public static function limitRefusal(string $limit): ?string`: LIMIT_FILE when `str_contains($limit, '@')`, else null. Any `@` is refused: Ansible splits patterns on `,` and `:` with heuristics, and no host or group pattern needs `@`.
     - `public static function hasParentSegment(string $path): bool`: the `..` test the other methods use.
2. `app\components\AnsiblePathValidator extends yii\validators\Validator`.
   - `public string $kind`, with constants `KIND_PLAYBOOK = 'playbook'`, `KIND_SOURCE_PATH = 'source_path'`, `KIND_LIMIT = 'limit'`.
   - `validateAttribute()` reads the value. If it is not a string, it returns (the `string` rule reports it). Otherwise it adds the refusal of the kind's method as the attribute's error. An unknown kind throws `InvalidConfigException` in `init()`.
   - Rules:
     - `JobTemplate`: `[['playbook'], AnsiblePathValidator::class, 'kind' => KIND_PLAYBOOK]` and `[['limit'], …, 'kind' => KIND_LIMIT]`, on every validated save.
     - `Inventory`: `[['source_path'], …, 'kind' => KIND_SOURCE_PATH, 'when' => isProjectBound()]` replaces `validateSourcePath()` and its message `Source path must not contain path traversal sequences (..).`; remove that method and update its tests.
       - The rule applies to file and dynamic inventories only (accepted in the review of Task 1). Nothing reads a static inventory's source path: the claim, Parse Inventory and `TemplateVaultFiles` check the type first, and the inventory form hides the field, so an error there would sit under a hidden input.
       - So a static inventory may store a source path the rules refuse, also a `..` one, which the old rule refused for every type. A change of its type to file or dynamic runs the rule again (`InventoryTest::testAStaticInventorySwitchedToAProjectBoundTypeHasItsStoredSourcePathChecked`).
       - The claim (Task 2), the console check (Task 4) and the docs (Task 6) describe the same scope: the source path of a file or dynamic inventory; a static inventory's is neither read nor checked.
     - `Job`: `[['limit'], …, 'kind' => KIND_LIMIT, 'when' => new record or limit changed]`, so that internal saves of old job records never fail. `JobLaunchInput` builds a new `Job`, so every launch path refuses it: API 422, web launch form error, trigger 422.
     - JobTemplate and Inventory validate on every save, unlike the survey rules: their edit form then shows the error and the value must be fixed. Check every validated save (`->save()` without `false`, `->validate(`) of JobTemplate and Inventory outside the create and update form and API, for example clone or approval-rule assignment. Report each such save in the task report with what its user sees.
3. The claim, `JobClaimService::buildExecutionPayload()`, refuses before any credential is decrypted. It throws `JobClaimRefusedException`, and job.finished records `claim_refusal`.
   - In `resolveInventory()`, for a file or dynamic inventory with a source path: `sourcePathRefusal()` → `JobClaimRefusedException::inventorySourceRefused(Inventory $inventory, string $why)`.
     - Reason `REASON_INVENTORY_SOURCE_REFUSED = 'inventory_source_refused'`, context `inventory_id`.
     - Message `INVENTORY_SOURCE_REFUSED = 'Job aborted before execution: the source path of inventory #%1$d %2$s is refused: %3$s Set another source path, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.'`. %2$s is `SurveyDefinition::quote(name)`.
     - Then the runner gets the source path joined onto the job's directory, like the playbook: `inventory_path` and the command's `-i` become `rtrim($projectPath, '/') . '/' . $sourcePath`. This happens in `buildExecutionPayload()`, after `resolveProjectPath()`; `resolveInventory()` keeps returning the stored path. A leading `~` and a `,` never get there: the rules refuse them (decision 1).
   - After `resolveProjectPath()` and before `resolveTemplateCredentials()`:
     - The playbook (`$raw['playbook'] ?? 'site.yml'`) goes through `playbookRefusal()` → `JobClaimRefusedException::playbookRefused(string $playbook, string $why, ?int $jobTemplateId)`.
       - Reason `REASON_PLAYBOOK_REFUSED = 'playbook_refused'`, context `job_template_id` when not null.
       - Message `PLAYBOOK_REFUSED = 'Job aborted before execution: the playbook it was launched with, %1$s, is refused: %2$s Set another playbook in its job template, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.'`. %1$s is `SurveyDefinition::quote(playbook)`.
     - Then the limit (`$raw['limit']`, when a non-empty string) goes through `limitRefusal()` → `JobClaimRefusedException::limitRefused(string $limit, string $why)`.
       - Reason `REASON_LIMIT_REFUSED = 'limit_refused'`, no other context.
       - Message `LIMIT_REFUSED = 'Job aborted before execution: the limit it was launched with, %1$s, is refused: %2$s Launch the job template again with another limit. The job did not run: no credentials were decrypted or sent to the runner.'`. %1$s is `SurveyDefinition::quote(limit)`, as for the playbook (decided in Task 2, accepted in its review): the limit is free text, and quoting keeps a line break or a control character on one terminal-safe log line.
       - Fix wave (finding 5 of the final review): when the job record's limit is null or `''`, the limit in the launch record is the job template's (a schedule, a workflow job step, a launch that left it empty: `JobLaunchService` stores `$job->limit ?? $template->limit`), and launching again brings the same limit. Then the claim throws `JobClaimRefusedException::templateLimitRefused(string $limit, string $why, ?int $jobTemplateId)` instead: reason still `limit_refused`, context `job_template_id` when the job has one, message `TEMPLATE_LIMIT_REFUSED = 'Job aborted before execution: the limit of its job template, %1$s, is refused: %2$s Change the Limit of the job template, then launch it again. The job did not run: no credentials were decrypted or sent to the runner.'`. A limit given at launch keeps `LIMIT_REFUSED`.
   - `resolveProjectPath()` refuses, before any credential is decrypted (fix wave, finding 2 of the final review; it replaces Task 2's choice of `JobClaimService::NO_PROJECT_PATH`, `/tmp/ansilume/projects`, which nothing on a runner creates, so that on a runner host without Docker another local user could create it and put an `ansible.cfg`, a playbook or an inventory file there; the constant is gone):
     - a job whose project no longer exists, or whose launch record names none (its `project_id`, read with `SubmittedId::of()`, is no whole number above 0): `JobClaimRefusedException::projectMissing(int $projectId)`, reason `REASON_PROJECT_MISSING = 'project_missing'`, context `project_id` (the recorded ID, 0 when none), message `PROJECT_MISSING = 'Job aborted before execution: project #%d, which the job was launched with, no longer exists, so it has no directory to run in. Give the job template another project, then launch it again. The job did not run: no credentials were decrypted or sent to the runner.'`;
     - a job whose manual project has no directory (`ProjectCheckout::jobDirectory()` gives null, `''` or blanks): `projectDirectoryMissing(Project $project)`, reason `REASON_PROJECT_DIRECTORY_MISSING = 'project_directory_missing'`, context `project_id`, message `PROJECT_DIRECTORY_MISSING = 'Job aborted before execution: manual project #%1$d %2$s has no directory. Ask an administrator to set its directory in the project settings, then launch the job template again. The job did not run: no credentials were decrypted or sent to the runner.'` (%2$s `SurveyDefinition::quote(name)`);
     - then, as before, a directory that `ProjectCheckout::refusalOf()` refuses (`project_directory_refused`).

     Up to 2.16.0 a directory `''` made the join build paths from the runner's filesystem root (a playbook `var/www/.env` ran `/var/www/.env`), and a null one ran in `/tmp/ansilume/projects`. Root-relative playbooks of a project stored with `''` (`opt/x/site.yml`) stop working, as Task 2 already decided: an admin (`project.local-path`) sets the project's directory.
   - Update the class docblocks (JobClaimRefusedException, buildExecutionPayload's `@throws`) to name the new reasons.
4. Lint, `LintService::lintTemplate()` (`playbookProblem()`). The order:
   1. no project → `NO_PROJECT`;
   2. no directory → as now;
   3. `playbookRefusal()` → `PLAYBOOK_REFUSED = "The playbook %1\$s is refused: %2\$s"` (%1$s quoted);
   4. `!is_file(<checkout>/<ltrim(playbook,'/')>)` → `PLAYBOOK_NOT_FOUND`;
   5. `RepoPath::realRelative(<checkout>, <that path>) === null` → `PLAYBOOK_OUTSIDE = "The playbook %s leads out of the project through a symlink: lint does not follow it."`;
   6. that real path in the checkout starts with `~` → `PLAYBOOK_HOME = 'The playbook %1$s leads out of the project for ansible-lint, which reads %2$s from the home directory of a user, as it starts with "~": lint does not run it.'` (both quoted): ansible-lint resolves the playbook relative to its working directory and then expands a leading `~`;
   7. execute with `ltrim($playbook, '/')`.

   `execute()` puts `--` and then the playbook as `./<playbook>`: `['ansible-lint', '--profile', 'production', '--force-color', '--', './' . $playbook]`. `--` alone is not enough: before it parses its arguments, ansible-lint rewrites each one that starts with `--write` to `--fix…` and `-p` or `--parseable` to `--format=pep8`, after `--` too (seen with ansible-lint 26.11.1), so `--write.yml` linted `--fix.yml`, which can be a symlink out of the checkout. No argument that starts with `./` is rewritten, and ansible-lint still prints the path without it. Verified 2026-12-02 in the queue-worker: `ansible-lint -- site.yml` lints site.yml, and paths print relative, as before.
5. Parse Inventory, `InventoryService::resolveFile()`: `sourcePathRefusal()` before `validateInventoryPath()`. The refusal text is the `error`, so the server never reads what the runner would refuse.
6. Runners get no new code. A symlink in the repository is followed on the runner. That is a documented limit, not a boundary: a repository's playbooks run code on the runner (`hosts: localhost`), and lint loads repository code in the queue-worker (docs/updating.md, 2.4.x notes). So a symlink reaches nothing its author's code could not. The reader (2.16.0) does not follow such symlinks.
7. Console: `app\commands\AnsiblePathController`, route `ansible-path/check`. It lists every job template that is not soft-deleted and whose playbook or limit the rules refuse, and every file or dynamic inventory whose source path they refuse.
   - Constants:
     - `CHECK_TEMPLATE = 'Job template #%d %s: %s %s is refused: %s'` (ID, quoted name, `playbook` or `limit`, quoted value, why);
     - `CHECK_INVENTORY = 'Inventory #%d %s: source path %s is refused: %s'`;
     - `CHECK_PASSED = 'The claim takes the playbooks and limits of all %d job template(s) and the source paths of all %d file and dynamic inventory(ies).'`;
     - `CHECK_FAILED = 'The claim refuses %d of them: their jobs fail before they run until the value is changed as the message says.'`
   - Quote with `SurveyDefinition::quote()`, which is terminal-safe. Exit 0 when nothing is refused, 65 (`ExitCode::DATAERR`) otherwise.
8. API (`web/openapi.yaml`):
   - Describe the rules on `playbook` and `limit` of the job template schemas, `limit` of the job launch body, and `source_path` of the inventory schemas. Each is refused with `422`.
   - The Jobs tag description lists the new `claim_refusal` values `playbook_refused`, `inventory_source_refused` and `limit_refused`.
   - Note that the job's `execution_command` names the inventory source with the job's directory.
9. Docs:
   - `docs/updating.md`: a new first section `## After updating from 2.16.0 or older: playbooks, inventory paths and limits stay inside the project`. It says:
     - what each rule refuses and where (save, launch, claim with its log line built from the constants, lint, Parse Inventory);
     - why;
     - the check `docker compose exec -u www-data app php yii ansible-path/check`, plus the prebuilt-compose form the other sections use;
     - what to do: move the playbook or the inventory into the repository; a runner-local inventory becomes a static inventory or a file in the repository;
     - the known limits (decision 6);
     - that the claim refuses a job whose project is gone (`project_missing`) and one of a manual project without a directory, none, `''` or blanks (`project_directory_missing`), so root-relative playbooks (`opt/x/site.yml`) of a project stored with `''` stop working: an admin sets the project's directory (decision 3; fix wave, finding 2: no job runs in `/tmp/ansilume/projects` any more);
     - that a source path with a leading `~` or a `,` is refused (`HOME`, `HOST_LIST`) and listed by the check, and that a refused limit of the job template says to change its Limit (`TEMPLATE_LIMIT_REFUSED`) (fix wave, findings 3 and 5);
     - what to do for a manual project whose playbook or inventory lies in a sibling directory or at an absolute path: copy the file into the project's directory, or have an admin set the directory to a common parent that holds no checkouts (fix wave, finding 4);
     - the known limit that the rules do not keep launchers, trigger-token holders or inventory editors away from the runner's files: Ansible evaluates extra vars and the variables of a static inventory there (fix wave, finding 1);
     - going back: no migration; 2.16.0 runs such values again.
   - `docs/troubleshooting.md`: entries for each claim refusal, the form or API errors, and the lint messages.
   - `CLAUDE.md`:
     - security rule 19: paths and patterns a user chooses that Ansible reads go through `AnsiblePathRules` on save (`AnsiblePathValidator`), at the claim, in lint and in Parse Inventory; new code that hands such a value to Ansible checks it there;
     - the Ansible Execution Rules claim bullet names the three refusals.
   - A docs contract test, `tests/unit/docs/AnsiblePathsUpdateDocsContractTest.php`, in the style of `ProjectFilesUpdateDocsContractTest`. It builds the quoted messages from their constants, each value quoted with `SurveyDefinition::quote()` as the claim quotes it: the playbook (`PLAYBOOK_REFUSED`), the inventory's name (`INVENTORY_SOURCE_REFUSED`) and the limit (`LIMIT_REFUSED`), so an example log line of a refused limit carries the limit in quotes, such as `"@/etc/passwd"`.

## Global constraints

- CLAUDE.md applies in full. PHP 8.3 syntax, `declare(strict_types=1)`, no alignment spacing, `(string)$x` casts, PHPDoc array shapes with keys, PHPMD limits.
- Every message lives in a class constant. Tests build expected text from the constants, never copy it.
- Every bug gets a regression test that fails on the old code. Name it `regression: …` or `testRegression…`, and state in the report that you saw it fail first.
- Tests do not run at the end of a task, only the ones you touch. How:
  - unit: `docker compose exec -T app php vendor/bin/phpunit --testsuite=Unit --filter <Name>`;
  - integration: `docker compose exec -T app php vendor/bin/phpunit --filter <Name> tests/integration/...`;
  - E2E: see `bin/tests-e2e.sh` (Playwright image built with the specs; only in Task 5).
- Do not commit. Leave changes in the working tree; the controller commits at PUSH IT.
- Do not run the full suites (`bin/tests-*.sh`).

## Review focus

1. Every launch path refuses an `@` limit before writing anything: API `POST /api/v1/jobs`, the web launch form, a job trigger, a relaunch of an old job. A schedule or workflow step passes no limit; the template's stored limit is caught at the claim.
2. A refused value never reaches a decrypt: the claim checks before `resolveTemplateCredentials()` and the SCM credential.
3. Old job records with an `@` limit still save on every status change. The `Job` rule is `when`-gated.
4. The command of a file inventory now names the joined path; tests that pinned the relative `-i` are updated, not deleted.
5. ansible-lint gets `--` and a path without a leading `/`; a symlink to outside is not linted.

---

### Task 1: Rules, validator, model rules, API errors

**Files:** create `components/AnsiblePathRules.php`, `components/AnsiblePathValidator.php`; modify `models/JobTemplate.php`, `models/Inventory.php`, `models/Job.php`, `web/openapi.yaml` (field descriptions only); tests `tests/unit/components/AnsiblePathRulesTest.php`, `tests/unit/components/AnsiblePathValidatorTest.php`, the model tests that assert the old inventory message, and API integration tests for 422s.

- [ ] Unit-test `AnsiblePathRules` with providers covering the class of edge cases:
  - playbook accepted: `site.yml`, `/site.yml`, `playbooks/site.yml`, `a..b/x.yml`, `...`, `..x`, `x..`, `..\x` (a backslash is no separator);
  - playbook refused: `..`, `../x`, `a/../b`, `a/..`, `a//../b`, `x\0`, `x\ny`, `x\x7F`;
  - source path refused: `/etc/hosts` → ABSOLUTE, `inv/../x` → PARENT_SEGMENT, `$HOME/x` and `inv/${X}` → VARIABLE, a control character → CONTROL_CHARACTER;
  - source path accepted: `inventories/prod.yml`, `inv~/hosts` (fix wave: `~inv/hosts`, `~/x`, `~root/x` → HOME and `a,b`, `web1,web2,` → HOST_LIST moved to the refused cases);
  - limit refused: `@/etc/passwd`, `web,@/x`, `web:@x`, ` @x`;
  - limit accepted: `web`, `web:!db`, `~web[0-9]`, `all`;
  - the precedence order of the messages.
- [ ] Validator test: each kind adds the right error; a non-string adds nothing of its own; an unknown kind throws.
- [ ] Model and API tests, each a regression for the old acceptance:
  - `POST /api/v1/job-templates` and `PUT` with playbook `../other/site.yml` → 422 with `playbook` error PARENT_SEGMENT, nothing written;
  - the same with limit `@/etc/passwd`;
  - `POST`/`PUT /api/v1/inventories` (type file) with source path `/etc/hosts` → 422 ABSOLUTE;
  - `POST /api/v1/jobs` (launch) with limit `@/etc/passwd` → 422, no job written;
  - a `Job` record loaded with an `@` limit saves a status change with validation, as the `when` gate allows.
  Find the existing API test classes and fixtures for these endpoints and extend them.
- [ ] Implement decisions 1 and 2, and the OpenAPI field descriptions of decision 8. Run the touched tests; report the validated saves found (decision 2).

### Task 2: The claim

**Files:** `services/JobClaimService.php`, `services/JobClaimRefusedException.php`; tests: a new `tests/integration/services/JobClaimAnsiblePathTest.php` (use the `JobClaimFixtures` trait like `JobClaimProjectDirectoryTest`), `tests/unit/services/JobClaimRefusedExceptionTest.php`, and every existing test that pins the relative `-i` of a file inventory (for example `JobClaimInventoryTest::testAnInventoryThatNamesItsHostsRuns`).

- [ ] Regression tests (each fails on the old code). For a job launched with:
  - playbook `../other/site.yml`;
  - limit `@/etc/passwd`;
  - a file inventory with source path `/etc/hosts`, `inv/../../x` or `$HOME/x` (stored with `save(false)`, as the save now refuses them);

  the claim gives the runner no payload. The job is `failed` with `execution_command` null, its log line is exactly the message built from the constants, job.finished records `claim_refusal` and its context, and no credential was resolved (spy resolver).
- [ ] A file inventory with `inventories/prod.yml` gets `inventory_path` and `-i` `<job directory>/inventories/prod.yml`, and a dynamic one the same.
- [ ] A playbook with a leading `/` still runs from the project root.
- [ ] Implement decision 3.

### Task 3: Lint and Parse Inventory

**Files:** `services/LintService.php`, `services/InventoryService.php`; tests `tests/unit/services/LintServiceTest.php` (stubbed `execute()`), `tests/integration/services/LintServiceIntegrationTest.php` where a real run is needed, `tests/unit/services/InventoryServiceTest.php`.

- [ ] Regression tests:
  - a template with playbook `../other/site.yml` stores PLAYBOOK_REFUSED and never calls `execute()`;
  - a playbook that is a symlink to a file outside the checkout stores PLAYBOOK_OUTSIDE and never calls `execute()`;
  - a playbook `/site.yml` lints `site.yml`;
  - `execute()` builds `['ansible-lint', '--profile', 'production', '--force-color', '--', '-r']` for the playbook `-r`: assert the command handed to `ProcessStarter`/`runProcess` (find the existing seam the tests use for the env check);
  - a directory named like the playbook → PLAYBOOK_NOT_FOUND;
  - Parse Inventory of an inventory stored with source path `/etc/hosts` returns `error` ABSOLUTE and never runs ansible-inventory.
- [ ] Implement decisions 4 and 5.

### Task 4: Console check

**Files:** `commands/AnsiblePathController.php`; test `tests/integration/commands/AnsiblePathControllerTest.php` (see `ScheduleControllerTest` for how console output is captured).

- [ ] Tests:
  - nothing refused → CHECK_PASSED with the counts, exit 0;
  - a template with a `..` playbook, one with an `@` limit, a soft-deleted one with a `..` playbook (not listed), a file inventory with `/etc/hosts`, and a static inventory (not counted) → the lines in ID order, then CHECK_FAILED, exit 65;
  - a name with a control character is printed escaped.
- [ ] Implement decision 7.

### Task 5: E2E

**Files:** `tests/e2e/tests/job-templates/crud.spec.ts`, `tests/e2e/tests/inventories/crud.spec.ts`, a launch spec under `tests/e2e/tests/job-templates/launch.spec.ts`; helpers in `tests/e2e/lib/`.

- [ ] Regression specs (admin project, existing e2e entities):
  - the template form with playbook `../other/site.yml` shows PARENT_SEGMENT under the Playbook field and creates nothing;
  - the inventory form (type file, e2e-project) with source path `/etc/hosts` shows ABSOLUTE and creates nothing;
  - the launch form with limit `@/etc/passwd` shows LIMIT_FILE and launches no job (the job count of the template is unchanged).

  Write the messages in the spec as the constants say, verbatim, in a shared const of `tests/e2e/lib/`.
- [ ] Run these specs through the E2E harness. Read `bin/tests-e2e.sh` for how to run a single spec; specs are baked into the Playwright image, so build it. Report the result.

### Task 6: Docs

**Files:** `docs/updating.md`, `docs/troubleshooting.md`, `CLAUDE.md`, `web/openapi.yaml` (the Jobs tag description), `tests/unit/docs/AnsiblePathsUpdateDocsContractTest.php`.

- [ ] Implement decision 9. Update sections only where they name the claim's refusals or these fields. The update notes also say that the claim refuses jobs of a gone project and of a manual project without a directory (decision 3, fix wave), and the contract test builds the limit's example line with `SurveyDefinition::quote()`. Every `php yii` command in docs runs as www-data (`YiiExecUserTest`). Run the new contract test and `YiiExecUserTest`, `NamedConsoleRoutesExistTest`.
